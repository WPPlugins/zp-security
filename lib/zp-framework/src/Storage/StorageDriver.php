<?php

namespace Zpdock\Framework\Storage;

/**
 * A backup destination: local disk, S3-compatible, Google Drive, … See
 * zp-backup-implementation.md §3.3. Uploads are chunked and resumable so a
 * crashed worker continues from the persisted cursor.
 *
 * v1 concrete drivers: LocalDriver (framework); S3Driver + GDriveDriver live in
 * the zp-backup plugin until a second consumer justifies promotion.
 */
interface StorageDriver
{
    /** 'local' | 's3' | 'gdrive'. */
    public function id(): string;

    /** Validate config + connectivity. Throws StorageException with a user-safe message. */
    public function test(): void;

    /**
     * Begin (or resume) a chunked upload.
     *
     * @param string                                    $remoteName remote object/file name
     * @param array{sha256:string,md5:string,size:int}  $meta       archive metadata
     * @param array<string,mixed>|null                  $resume     cursor from a prior session
     */
    public function beginUpload(string $remoteName, array $meta, ?array $resume = null): UploadSession;

    public function delete(string $remoteName): void;

    /** @return array<int,array{name:string,size:int,mtime:int}> */
    public function list(string $prefix = ''): array;

    /**
     * Post-upload verification: size (+ provider checksum where available).
     *
     * @param array{sha256:string,md5:string,size:int} $meta
     */
    public function verify(string $remoteName, array $meta): bool;

    /** Download to a local path — chunked/resumable — for restore-from-remote. */
    public function download(string $remoteName, string $localPath, ?callable $onProgress = null): void;
}
