<?php

namespace Zpdock\Framework\Queue;

/**
 * A resumable, time-boxed background job. See zp-backup-implementation.md §2.2.
 *
 * A Job class is stateless: all input is in $payload (immutable) and all resume
 * data is in $state (persisted after every step). The Runner calls step()
 * repeatedly across separate HTTP requests until it returns DONE or FAIL.
 */
interface Job
{
    /** Stable type string, e.g. 'backup.create'. Maps to this class in the handler registry. */
    public static function type(): string;

    /**
     * Run ONE time-boxed slice of work.
     *
     * Contract:
     *  - MUST return within the Runner budget — poll {@see Runner::shouldYield()}
     *    inside any loop and return JobState::CONTINUE to be resumed.
     *  - MUST be safe to re-run after a crash: either idempotent per slice, or
     *    self-repairing from $state (e.g. truncate a half-written file to the
     *    last persisted offset).
     *  - Update progress/message via $state for the UI.
     *
     * @param array<string,mixed> $payload immutable input from Queue::dispatch()
     * @param JobState            $state   mutable resume data + progress/message
     * @return string one of JobState::CONTINUE | JobState::DONE | JobState::FAIL
     */
    public function step(array $payload, JobState $state): string;

    /**
     * Cleanup on terminal failure/cancel (delete temp files, abort remote
     * uploads, roll back a partial restore). Called exactly once.
     *
     * @param array<string,mixed> $payload
     */
    public function onAbort(array $payload, JobState $state): void;
}
