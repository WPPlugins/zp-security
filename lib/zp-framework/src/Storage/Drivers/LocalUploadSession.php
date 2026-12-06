<?php

namespace Zpdock\Framework\Storage\Drivers;

use Zpdock\Framework\Storage\StorageException;
use Zpdock\Framework\Storage\UploadSession;

/**
 * Resumable "upload" to local disk: append sequential chunks to the target file.
 * The cursor is simply the number of bytes written, so a resumed session
 * truncates to that offset and continues. See §3.3.
 */
final class LocalUploadSession implements UploadSession
{
    private const CHUNK = 8 * 1024 * 1024;

    private string $path;
    private int $written;

    /** @param array{written?:int}|null $resume */
    public function __construct(string $path, ?array $resume = null)
    {
        $this->path    = $path;
        $this->written = (int) ($resume['written'] ?? 0);

        $dir = dirname($path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        clearstatcache(true, $path);
        $actual = is_file($path) ? (int) filesize($path) : 0;

        if ($actual < $this->written) {
            // The disk is BEHIND the persisted cursor (file deleted, or a crash
            // lost buffered write-back — fflush is not fsync). ftruncate would
            // extend the file with NUL bytes and silently corrupt the upload,
            // so instead rewind the cursor to what is really there; the caller
            // re-reads cursor() after beginUpload and re-sends from that offset.
            $this->written = $actual;
            if ($actual === 0) {
                file_put_contents($path, '');
            }
        } elseif ($actual > $this->written) {
            // Disk is ahead of the confirmed cursor (chunk landed but the cursor
            // was never persisted): drop the unconfirmed tail so appends line up.
            // ftruncate() needs a handle and there is no wp_* / file_*_contents
            // equivalent that truncates in place — reading the (multi-GB) target
            // back just to rewrite a prefix is not an option.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- truncating a partially uploaded file in the plugin's own storage dir; ftruncate() has no WP_Filesystem or file_put_contents equivalent.
            $fh = fopen($path, 'c+b');
            if ($fh === false) {
                throw StorageException::fatal(esc_html("Local upload: cannot open {$path}."));
            }
            ftruncate($fh, $this->written);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened just above.
            fclose($fh);
            clearstatcache(true, $path);
        }
    }

    public function chunkSize(): int
    {
        return self::CHUNK;
    }

    public function put(string $bytes): void
    {
        // FILE_APPEND does what the previous fopen('ab')/fwrite/fflush/fclose
        // did — open for append, write, flush on close — in one call that the
        // WordPress standard accepts.
        $n = file_put_contents($this->path, $bytes, FILE_APPEND);
        if ($n === false) {
            throw StorageException::fatal(esc_html("Local upload: write failed for {$this->path}."));
        }
        // Size changed on disk — drop PHP's cached stat so filesize()/verify()
        // (which may run later in the same process) sees the new length.
        clearstatcache(true, $this->path);
        $this->written += $n;
    }

    public function cursor(): array
    {
        return ['written' => $this->written];
    }

    public function finish(): void
    {
        // Nothing to commit for local storage — bytes are already on disk.
    }

    public function abort(): void
    {
        if (is_file($this->path)) {
            wp_delete_file($this->path);
        }
    }
}
