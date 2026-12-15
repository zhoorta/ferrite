# Serving files

User files are the main security surface: they are served from the app's own origin, so anything the browser renders inline could run with the viewer's session. All of it goes through `NodeResponder`; routes are in `NodeFileController`.

| Route | What it does |
| --- | --- |
| `nodes/{node}/download` | Always `Content-Disposition: attachment`. |
| `nodes/{node}/preview` | Inline only for types in `FileKind`, otherwise an attachment. |
| `nodes/{node}/thumbnail` | 256px JPEG of an image, cached on the node's disk as `thumbnails/<key>.jpg`; 404 when none. |
| `nodes/{node}/zip` | Folder as a ZIP, streamed (no temp file, stored without compression), trash excluded. |

Rules that every response follows:

- `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin`, `Referrer-Policy: no-referrer`.
- The MIME type comes from the server's own sniffing at upload, never from the client.
- Inline allowlist: JPEG, PNG, GIF, WebP, AVIF, PDF, MP4/WebM/Ogg video, common audio, and text. Text-like types, HTML and XML included, are sent as `text/plain`. SVG is not on the list, so it downloads.
- Inline responses other than PDF also get `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`. (A sandbox CSP stops browsers' built-in PDF viewer, so PDFs go without.)
- Trashed files, and files inside trashed folders, are not served, not even to the owner.
- Permission is `NodePolicy::view` (owner, or a share on the node or an ancestor).

Downloads support a single `Range` (`bytes=a-b`, `a-`, `-n`), answer `416` for unsatisfiable ranges, ignore multi-range requests, and use the SHA-256 as the `ETag` (`If-None-Match` gives `304`). The stream is opened at the start offset by `StorageManager::openStream()`: seeked on the local disk, fetched at that offset on SFTP, requested as a byte range on S3 (see `docs/storage-search-activity.md`).

Thumbnails use GD. Images up to 12 megapixels are made while the request waits. Bigger ones (a 600 dpi A3 scan is about 70 megapixels) are made by a `MakeThumbnail` job on the `default` queue, whose worker raises its memory limit to 1 GB for it; until it is done the thumbnail URL answers `202` with `Retry-After`, and the browser shows the placeholder icon until the next load. Images over 30 MB, over 150 megapixels, or that would not fit in memory get none, and are not tried again for a day. Without a queue worker (`QUEUE_CONNECTION=sync`) the job runs inside the request. Video thumbnails, and previews of Office files, are not supported.

## Hardening still recommended

Serve user files from a separate domain (for example `files.example.com`, no cookies) so that even a bypass cannot reach the app's session. That needs signed, short-lived URLs and is planned with share links.
