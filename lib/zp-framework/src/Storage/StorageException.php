<?php

namespace Zpdock\Framework\Storage;

/**
 * A storage/transport error carrying enough classification for the upload job
 * to decide retry-with-backoff vs. surface-to-UI. See §3.3 / §5.8.
 */
final class StorageException extends \RuntimeException
{
    private bool $retryable;
    private bool $needsReauth;

    public function __construct(string $message, bool $retryable = false, bool $needsReauth = false, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->retryable   = $retryable;
        $this->needsReauth = $needsReauth;
    }

    /** Transient (5xx, 429, timeout) — the job retries with backoff. */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    /** Credentials/authorization dead — surface a "Reconnect" action to the user. */
    public function needsReauth(): bool
    {
        return $this->needsReauth;
    }

    public static function retryable(string $message, int $code = 0, ?\Throwable $previous = null): self
    {
        return new self($message, true, false, $code, $previous);
    }

    public static function reauth(string $message, int $code = 0, ?\Throwable $previous = null): self
    {
        return new self($message, false, true, $code, $previous);
    }

    public static function fatal(string $message, int $code = 0, ?\Throwable $previous = null): self
    {
        return new self($message, false, false, $code, $previous);
    }
}
