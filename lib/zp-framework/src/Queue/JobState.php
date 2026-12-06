<?php

namespace Zpdock\Framework\Queue;

/**
 * Mutable per-job state handed to {@see Job::step()}. Wraps the `state` JSON
 * column plus progress/message; the Runner persists it after every step.
 *
 * Cancellation: long-running steps should call {@see isCancelRequested()} once
 * per unit of work (file, table page, upload chunk — NOT every byte; each call
 * is one primary-key DB read) and return {@see self::FAIL} when it fires — the
 * Runner recognises the cancel flag and terminates the job as `cancelled`
 * (no retry) instead of `failed`.
 */
final class JobState
{
    /** step() return values. */
    public const CONTINUE = 'continue';
    public const DONE     = 'done';
    public const FAIL     = 'fail';

    /** @var array<string,mixed> */
    private array $data;
    private int $progress;
    private string $message;
    private ?int $jobId = null;
    /** @var callable|null fresh cancel-flag probe injected by the Runner. */
    private $cancelProbe = null;

    /** @param array<string,mixed> $data */
    public function __construct(array $data = [], int $progress = 0, string $message = '')
    {
        $this->data     = $data;
        $this->progress = $progress;
        $this->message  = $message;
    }

    /** Called by the Runner before step() so the state knows its job row. */
    public function attachJob(int $jobId, callable $cancelProbe): void
    {
        $this->jobId       = $jobId;
        $this->cancelProbe = $cancelProbe;
    }

    public function jobId(): ?int
    {
        return $this->jobId;
    }

    /** @return mixed */
    public function get(string $key, $default = null)
    {
        return $this->data[$key] ?? $default;
    }

    /** @param mixed $value */
    public function set(string $key, $value): void
    {
        $this->data[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function setProgress(int $percent): void
    {
        $this->progress = max(0, min(100, $percent));
    }

    public function setMessage(string $message): void
    {
        // Column is VARCHAR(255).
        $this->message = mb_substr($message, 0, 255);
    }

    /**
     * Has the user asked to cancel this job? Reads the job row's cancel flag
     * fresh from the DB (cache-proof — the flag is set from another request).
     */
    public function isCancelRequested(): bool
    {
        return $this->cancelProbe !== null && (bool) ($this->cancelProbe)();
    }

    /** @return array<string,mixed> */
    public function data(): array
    {
        return $this->data;
    }

    public function progress(): int
    {
        return $this->progress;
    }

    public function message(): string
    {
        return $this->message;
    }
}
