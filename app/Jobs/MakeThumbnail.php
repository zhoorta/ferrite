<?php

namespace App\Jobs;

use App\Models\Node;
use App\Support\Thumbnailer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes the thumbnail of an image too big to decode inside a web request (a large scan, say). The
 * worker has no request time limit and `Thumbnailer` raises its memory limit here. Unique per file,
 * so a grid asking again and again queues it once.
 */
class MakeThumbnail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public int $nodeId) {}

    public function uniqueId(): string
    {
        return (string) $this->nodeId;
    }

    public function handle(Thumbnailer $thumbnailer): void
    {
        $node = Node::query()->find($this->nodeId);

        if ($node !== null) {
            $thumbnailer->get($node, background: true);
        }
    }
}
