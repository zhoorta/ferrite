<?php

namespace App\Support;

use App\Jobs\MakeThumbnail;
use App\Models\Node;
use App\Support\Encryption\BlobCipher;
use App\Support\Encryption\DecryptionFailed;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Makes small JPEG thumbnails of images with GD and caches them next to the blob.
 * Images up to INLINE_PIXELS are made while the request waits. Bigger ones (a 600 dpi A3 scan is about 70
 * megapixels) are made by a queue job, which may use more memory than a web request. Corrupt images, images
 * over MAX_PIXELS and images that do not fit in memory get none, so an upload cannot exhaust memory here.
 */
class Thumbnailer
{
    public const SIZE = 256;

    private const MAX_SOURCE_BYTES = 30 * 1024 * 1024;

    /** Made inside the request: GD needs about 5 bytes per pixel, so this stays near 60 MB. */
    private const INLINE_PIXELS = 12_000_000;

    /** Made by the queue job, which raises its memory limit to MEMORY_LIMIT. */
    private const MAX_PIXELS = 150_000_000;

    private const MEMORY_LIMIT = '1G';

    public function __construct(private StorageManager $storage) {}

    public function supports(Node $node): bool
    {
        return $node->isFile()
            && $node->disk_id !== null
            && $node->path !== null
            && $node->size <= self::MAX_SOURCE_BYTES
            && FileKind::isThumbnailable($node->mime);
    }

    /**
     * JPEG bytes of the thumbnail, true when a queue job is making it (ask again shortly), or null when
     * there is none. $background is for that job: it makes any size instead of queueing.
     */
    public function get(Node $node, bool $background = false): string|true|null
    {
        if (! $this->supports($node) || $node->disk === null || $node->path === null) {
            return null;
        }

        if (($cached = $this->cached($node)) !== null) {
            return $cached;
        }

        if (! $background && Cache::has($this->failedKey($node))) {
            return null;
        }

        try {
            $stream = $this->storage->openNodeStream($node);

            try {
                $source = stream_get_contents($stream);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            return null;
        }

        if (! is_string($source)) {
            return null;
        }

        if (! $background) {
            $info = @getimagesizefromstring($source);

            if ($info !== false && $info[0] * $info[1] > self::INLINE_PIXELS && $info[0] * $info[1] <= self::MAX_PIXELS) {
                unset($source);
                MakeThumbnail::dispatch($node->id);

                return $this->afterQueueing($node);
            }
        } elseif (($limit = ini_get('memory_limit')) !== '-1' && ini_parse_quantity($limit) < ini_parse_quantity(self::MEMORY_LIMIT)) {
            ini_set('memory_limit', self::MEMORY_LIMIT);
        }

        $thumbnail = $this->render($source);

        if ($thumbnail === null) {
            // Do not queue the same hopeless image on every view.
            Cache::put($this->failedKey($node), true, now()->addDay());

            return null;
        }

        $encrypted = $node->encryption_key_id !== null;
        $this->storage->filesystem($node->disk)->put(
            $this->cacheKey($node),
            $encrypted ? app(BlobCipher::class)->encryptString($thumbnail) : $thumbnail,
        );

        return $thumbnail;
    }

    /**
     * A sync queue has already run the job: the thumbnail, or the note that it failed, is there now.
     */
    private function afterQueueing(Node $node): string|true|null
    {
        return $this->cached($node) ?? (Cache::has($this->failedKey($node)) ? null : true);
    }

    private function cacheKey(Node $node): string
    {
        return "thumbnails/{$node->path}.jpg";
    }

    private function failedKey(Node $node): string
    {
        return 'thumbnail-failed:'.$node->path;
    }

    private function cached(Node $node): ?string
    {
        $filesystem = $this->storage->filesystem($node->disk);

        if (! $filesystem->exists($this->cacheKey($node))) {
            return null;
        }

        $cached = $filesystem->get($this->cacheKey($node));

        // The thumbnail of an encrypted file is encrypted too (a small image is as revealing as the file).
        if ($node->encryption_key_id === null || ! is_string($cached)) {
            return is_string($cached) ? $cached : null;
        }

        try {
            return app(BlobCipher::class)->decryptString($cached);
        } catch (DecryptionFailed) {
            // Left from before the file was encrypted, or damaged: make it again.
            return null;
        }
    }

    private function render(string $source): ?string
    {
        $info = @getimagesizefromstring($source);

        if ($info === false) {
            return null;
        }

        [$width, $height] = $info;

        // GD keeps about 4 bytes per pixel, and the resize needs a second, smaller copy.
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS || ! $this->hasMemoryFor($width * $height * 5)) {
            return null;
        }

        $image = @imagecreatefromstring($source);

        if ($image === false) {
            return null;
        }

        $image = $this->orient($image, $source);
        $width = imagesx($image);
        $height = imagesy($image);

        $scale = min(1, self::SIZE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 80);

        return ob_get_clean() ?: null;
    }

    private function orient(\GdImage $image, string $source): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($source, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($source));
        $angle = match ($exif['Orientation'] ?? 1) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    private function hasMemoryFor(int $bytes): bool
    {
        $limit = ini_get('memory_limit');

        if ($limit === '-1') {
            return true;
        }

        return $bytes < ini_parse_quantity($limit) - memory_get_usage();
    }
}
