<?php

namespace Zpdock\Framework\Storage;

/**
 * A resumable chunked upload in progress. The caller streams the archive in
 * chunkSize() pieces, persisting cursor() into the job state after every put()
 * — that is the resumability contract. See zp-backup-implementation.md §3.3.
 *
 * Resume contract: after beginUpload(..., $resume) the caller MUST re-read
 * cursor() and seek its SOURCE stream to that offset — the session may rewind
 * the cursor when the destination lost data (e.g. crash before write-back).
 */
interface UploadSession
{
    /** Driver-chosen chunk size in bytes (S3 multipart requires >= 5 MiB). */
    public function chunkSize(): int;

    /** Upload the next sequential chunk. */
    public function put(string $bytes): void;

    /** @return array<string,mixed> serializable resume state (part numbers, ETags, offset, session URI…). */
    public function cursor(): array;

    /** Commit the upload (S3 CompleteMultipartUpload, GDrive final PUT…). */
    public function finish(): void;

    /** Abandon the upload and release any server-side parts. */
    public function abort(): void;
}
