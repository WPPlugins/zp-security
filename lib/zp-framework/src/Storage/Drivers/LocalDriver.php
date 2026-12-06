<?php

namespace Zpdock\Framework\Storage\Drivers;

use Zpdock\Framework\Storage\StorageDriver;
use Zpdock\Framework\Storage\StorageException;
use Zpdock\Framework\Storage\UploadSession;

/**
 * Local-disk destination: "upload" = write into a target dir under the
 * workspace. Generic (no backup specifics), so it lives in the framework.
 * See §3.3.
 */
final class LocalDriver implements StorageDriver
{
    private string $targetDir;

    public function __construct(string $targetDir)
    {
        $this->targetDir = rtrim($targetDir, '/\\');
    }

    public function id(): string
    {
        return 'local';
    }

    public function test(): void
    {
        if (!is_dir($this->targetDir)) {
            wp_mkdir_p($this->targetDir);
        }
        $probe = $this->targetDir . '/.probe';
        if (@file_put_contents($probe, 'ok') === false) {
            throw StorageException::fatal(esc_html("Local storage: {$this->targetDir} is not writable."));
        }
        wp_delete_file($probe);
    }

    public function beginUpload(string $remoteName, array $meta, ?array $resume = null): UploadSession
    {
        return new LocalUploadSession($this->pathFor($remoteName), $resume);
    }

    public function delete(string $remoteName): void
    {
        $path = $this->pathFor($remoteName);
        if (is_file($path)) {
            wp_delete_file($path);
        }
    }

    /** @return array<int,array{name:string,size:int,mtime:int}> */
    public function list(string $prefix = ''): array
    {
        $out  = [];
        $base = $this->targetDir;
        if (!is_dir($base)) {
            return $out;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $name = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($base))), '/');
            if ($name === '' || str_starts_with(basename($name), '.')) {
                continue; // skip guard/probe files
            }
            if ($prefix !== '' && strpos($name, $prefix) !== 0) {
                continue;
            }
            $out[] = ['name' => $name, 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
        }

        return $out;
    }

    public function verify(string $remoteName, array $meta): bool
    {
        $path = $this->pathFor($remoteName);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return false;
        }
        if (isset($meta['size']) && (int) $meta['size'] !== filesize($path)) {
            return false;
        }
        if (!empty($meta['sha256'])) {
            return hash_equals((string) $meta['sha256'], hash_file('sha256', $path));
        }

        return true;
    }

    public function download(string $remoteName, string $localPath, ?callable $onProgress = null): void
    {
        $src = $this->pathFor($remoteName);
        if (!is_file($src)) {
            throw StorageException::fatal(esc_html("Local storage: {$remoteName} not found."));
        }
        if (realpath($src) === realpath($localPath)) {
            return; // already there
        }
        $dir = dirname($localPath);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!@copy($src, $localPath)) {
            throw StorageException::fatal(esc_html("Local storage: failed to copy {$remoteName}."));
        }
        if ($onProgress) {
            $onProgress(filesize($localPath), filesize($localPath));
        }
    }

    /** Resolve a remote name to an absolute path, rejecting traversal. */
    private function pathFor(string $remoteName): string
    {
        $name = ltrim(str_replace('\\', '/', $remoteName), '/');
        if (strpos($name, '..') !== false) {
            throw StorageException::fatal('Local storage: invalid name.');
        }

        return $this->targetDir . '/' . $name;
    }
}
