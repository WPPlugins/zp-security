<?php

namespace Zpdock\Framework\Queue;

/**
 * The worker. Drives jobs across chained loopback HTTP requests with a DB lease
 * so long work survives PHP time limits and crashes. See spec §2.4 and
 * zp-backup-implementation.md §2.4.
 */
final class Runner
{
    /** Shared REST route: POST /wp-json/zpdock-framework/v1/queue-run, token-gated. */
    public const REST_NAMESPACE = 'zpdock-framework/v1';
    public const REST_ROUTE     = '/queue-run';

    /** Option holding the 32-byte hex loopback token (created on install). */
    public const TOKEN_OPTION = 'zpdock_queue_token';

    /** Transient caching the last loopback probe (see {@see self::loopbackWorks()}). */
    public const PROBE_TRANSIENT = 'zpdock_queue_loopback_ok';

    /** Lease length + default per-step budget (seconds). */
    private const LEASE_SECONDS = 90;
    private const MAX_BUDGET    = 20;

    /**
     * Loopback probe: how long to wait for the answer, and how long to trust it.
     * A healthy loopback is re-checked hourly; a broken one every five minutes,
     * so a host that gets fixed goes green without waiting out the hour.
     */
    private const PROBE_TIMEOUT  = 5;
    private const PROBE_TTL_OK   = 3600;
    private const PROBE_TTL_FAIL = 300;

    private static ?float $deadline = null;

    /** Test seam: force a fixed per-request budget (seconds). */
    private static ?float $budgetOverride = null;

    /** Register the token-gated loopback route. Call on rest_api_init. */
    public static function registerRoute(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handleRun'],
            'permission_callback' => [self::class, 'authorize'],
        ]);
    }

    /** Permission = constant-time token match (loopback has no cookie/user context). */
    public static function authorize(\WP_REST_Request $req): bool
    {
        $sent  = (string) $req->get_param('token');
        $known = (string) get_option(self::TOKEN_OPTION, '');

        return $known !== '' && hash_equals($known, $sent);
    }

    /** Ensure the loopback token exists. Call from Activator + before spawn. */
    public static function ensureToken(): string
    {
        $token = (string) get_option(self::TOKEN_OPTION, '');
        if ($token === '') {
            $token = bin2hex(random_bytes(32));
            add_option(self::TOKEN_OPTION, $token, '', 'no');
        }

        return $token;
    }

    /**
     * Fire a non-blocking loopback request to drain the queue. Safe to call
     * often — the DB claim CAS is the real concurrency guard.
     */
    public static function spawn(): void
    {
        // Test/opt-out seam: skip the real HTTP loopback (e.g. in unit tests).
        if (!apply_filters('zpdock_queue_can_spawn', true)) {
            return;
        }

        $token = self::ensureToken();

        wp_remote_post(rest_url(self::REST_NAMESPACE . self::REST_ROUTE), [
            'timeout'   => 0.01,
            'blocking'  => false,
            // As core's spawn_cron(): a loopback to this site verifies TLS only when the host opts in.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body'      => ['token' => $token],
        ]);
    }

    /**
     * REST callback: run the drain loop within a time budget.
     *
     * `probe=1` answers without draining. The health check below only asks
     * whether this request can be made at all, and a diagnostic that also ran
     * the queue would be a side effect nobody asked for — a slow one, since the
     * probe blocks for the answer while a drain can take the whole budget.
     */
    public static function handleRun(?\WP_REST_Request $req = null): \WP_REST_Response
    {
        if ($req !== null && $req->get_param('probe')) {
            return new \WP_REST_Response(['ok' => true, 'probe' => true], 200);
        }

        self::drain();

        return new \WP_REST_Response(['ok' => true], 200);
    }

    /**
     * Can this site actually reach its own queue-run route?
     *
     * The chained loopback is the entire mechanism by which long jobs survive
     * PHP time limits, so consumers surface its health. The only honest answer
     * comes from asking: sends the same POST {@see self::spawn()} sends — same
     * URL, same token — but blocking and with `probe=1`, and calls it healthy
     * only on a 200 whose body is our own `{"ok":true}`. That one request covers
     * route registration, reachability and token auth together; a 200 from a
     * cache layer or a captive portal does not carry the body.
     *
     * Cached in a transient, because `/state` reads this on every admin page
     * load (TTLs above). Pass `$fresh` to force a probe — for a "re-check" button
     * or a test.
     *
     * Answers false, without touching the network, whenever spawning is switched
     * off (`zpdock_queue_can_spawn`): a loopback that will never be used is not "ok",
     * and a test bootstrap that disables it must not get real HTTP out of a
     * diagnostics read.
     *
     * False negatives are possible and deliberate. A host with a single busy PHP
     * worker cannot serve this blocking self-request and will time out, even
     * though the non-blocking spawn it would make later is fine. That is the safe
     * direction to be wrong in: it reads as "cron fallback", which still drains
     * the queue — where the opposite error hides a queue that can never advance.
     */
    public static function loopbackWorks(bool $fresh = false): bool
    {
        if (!apply_filters('zpdock_queue_can_spawn', true)) {
            return false;
        }

        if (!$fresh) {
            $cached = get_transient(self::PROBE_TRANSIENT);
            if ($cached !== false) {
                return $cached === '1';
            }
        }

        $res = wp_remote_post(rest_url(self::REST_NAMESPACE . self::REST_ROUTE), [
            'timeout'   => self::PROBE_TIMEOUT,
            'blocking'  => true,
            // As core's spawn_cron(): a loopback to this site verifies TLS only when the host opts in.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body'      => ['token' => self::ensureToken(), 'probe' => '1'],
        ]);

        $ok = false;
        if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
            $body = json_decode((string) wp_remote_retrieve_body($res), true);
            $ok   = is_array($body) && !empty($body['ok']);
        }

        set_transient(
            self::PROBE_TRANSIENT,
            $ok ? '1' : '0',
            $ok ? self::PROBE_TTL_OK : self::PROBE_TTL_FAIL
        );

        return $ok;
    }

    /**
     * Claim and run jobs until the budget is exhausted. Each iteration claims one
     * job (or a crashed job whose lease expired) and runs as many time-boxed
     * slices as fit; a job that yields is requeued and the runner chains a new
     * loopback request. See §2.4.
     */
    public static function drain(): void
    {
        ignore_user_abort(true);
        self::$deadline = microtime(true) + self::budget();

        do {
            $row = self::claim();
            if ($row === null) {
                return; // queue empty
            }
            self::runClaimed($row);
        } while (!self::shouldYield());
    }

    /** True once the current step has used its time budget; steps poll this in loops. */
    public static function shouldYield(): bool
    {
        return self::$deadline !== null && microtime(true) >= self::$deadline;
    }

    /**
     * Cancel a job. Two guarded (CAS) statements, so there is no read-then-write
     * race with claim(): a pending job is cancelled in place; a job that claim()
     * flipped to running in the meantime gets the cancel flag instead, which the
     * runner polls before every slice (and steps poll via JobState). The flag is
     * a table column — cache-proof across requests, unlike transients/options.
     * Returns false when the job is unknown or already terminal.
     */
    public static function requestCancel(int $id): bool
    {
        global $wpdb;
        $table = Schema::table();
        $now   = self::now();

        // Direct-cancel ONLY a job that never executed a slice (empty state):
        // there is nothing for onAbort to clean up. A job that already ran and
        // yielded is also 'pending', but it MUST go through the runner so
        // onAbort releases its resources (temp dirs, partial archives).
        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET status='cancelled', message='Cancelled', cancel_requested=0,
                    lease_until=NULL, updated_at=%s
              WHERE id=%d AND status='pending' AND attempts=0
                AND (state IS NULL OR state IN ('[]', '{}'))",
            $now,
            $id
        ));
        if ($affected === 1) {
            return true;
        }

        // Anything still live (running, or pending mid-flight): raise the flag;
        // the runner cancels + aborts it on its next claim/slice. Spawn so that
        // happens promptly rather than on the next cron kick.
        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET cancel_requested=1, updated_at=%s
              WHERE id=%d AND status IN ('pending', 'running')",
            $now,
            $id
        ));
        if ($affected === 1) {
            self::spawn();
            return true;
        }

        return false;
    }

    /** Fresh, cache-proof read of a job's cancel flag. */
    public static function cancelRequested(int $id): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT cancel_requested FROM %i WHERE id = %d',
            Schema::table(),
            $id
        ));
    }

    // --- internals ---------------------------------------------------------

    /**
     * Claim one runnable job via optimistic concurrency (compare-and-swap): read
     * a candidate, then UPDATE only if it is still exactly as read. A losing
     * worker's UPDATE affects 0 rows and retries. Crashed jobs (status=running,
     * lease expired) are reclaimable and count as an attempt.
     *
     * **Only types registered in this request are candidates** (both branches).
     * The table is shared by the whole suite, the handler map is per request,
     * and "this request has no handler" says nothing about the job: WordPress
     * runs a plugin's activation hook before it writes `active_plugins`, so a
     * job dispatched at activation can be drained by a request that loaded the
     * framework through another suite plugin but not the dispatching one. That
     * drain used to claim it and dead-letter it `No handler` — zp-image's first
     * library pass died that way on carot-shop staging (handler-aware-claim
     * chunk). Filtered here, such a job stays `pending` with its attempts
     * untouched until a request that can run it comes along, and it does not
     * block the queue behind it.
     *
     * @return array<string,mixed>|null the claimed row, or null if none.
     */
    private static function claim(): ?array
    {
        global $wpdb;
        $table = Schema::table();

        // Nothing registered means nothing this request could run — and an
        // empty IN () is a syntax error, so there is no query to make.
        $types = Queue::registeredTypes();
        if ($types === []) {
            return null;
        }
        $in = implode(', ', array_fill(0, count($types), '%s'));

        for ($tries = 0; $tries < 8; $tries++) {
            $now = self::now();
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL -- $table is ours; $in is a list of %s placeholders filled by prepare().
                    "SELECT * FROM {$table}
                      WHERE type IN ({$in})
                        AND (
                              (status = 'pending' AND (run_at <= %s OR cancel_requested = 1))
                           OR (status = 'running' AND lease_until IS NOT NULL AND lease_until < %s)
                        )
                   ORDER BY id ASC
                      LIMIT 1",
                    ...array_merge($types, [$now, $now])
                ),
                ARRAY_A
            );
            if (!$row) {
                return null;
            }

            $isReclaim = ($row['status'] === 'running'); // crashed worker
            $lease     = self::leaseUntil();

            // CAS: guard on the exact status + lease we read. The two branches
            // are spelled out in full (rather than built into a $sql variable)
            // so every query reaching $wpdb->query() is a literal run through
            // prepare() on the spot, table name included (%i).
            if ($row['lease_until'] === null) {
                $affected = $wpdb->query($wpdb->prepare(
                    "UPDATE %i
                        SET status='running', lease_until=%s, attempts=attempts+%d, updated_at=%s
                      WHERE id=%d AND status=%s AND lease_until IS NULL",
                    $table,
                    $lease,
                    $isReclaim ? 1 : 0,
                    $now,
                    (int) $row['id'],
                    $row['status']
                ));
            } else {
                $affected = $wpdb->query($wpdb->prepare(
                    "UPDATE %i
                        SET status='running', lease_until=%s, attempts=attempts+%d, updated_at=%s
                      WHERE id=%d AND status=%s AND lease_until=%s",
                    $table,
                    $lease,
                    $isReclaim ? 1 : 0,
                    $now,
                    (int) $row['id'],
                    $row['status'],
                    $row['lease_until']
                ));
            }

            if ($affected === 1) {
                $row['status']      = 'running';
                $row['lease_until'] = $lease;
                $row['attempts']    = (int) $row['attempts'] + ($isReclaim ? 1 : 0);
                return $row;
            }
            // Lost the race (another worker claimed it) — pick a new candidate.
        }

        return null;
    }

    /** Run slices of a claimed job until it finishes, fails, yields, or is cancelled. */
    private static function runClaimed(array $row): void
    {
        $id       = (int) $row['id'];
        $attempts = (int) $row['attempts'];
        $max      = (int) $row['max_attempts'];

        $payload   = json_decode((string) ($row['payload'] ?? '[]'), true) ?: [];
        $stateData = json_decode((string) ($row['state'] ?? '[]'), true) ?: [];
        $state     = new JobState($stateData, (int) $row['progress'], (string) $row['message']);
        $state->attachJob($id, static fn(): bool => self::cancelRequested($id));

        // A defence, not a path. claim() only takes types registered in this
        // request, so this can fire only if the handler map changed between the
        // claim and here. Kept rather than removed: a job with no class to run
        // must end somewhere visible, never fatal on `new null`.
        $jobClass = Queue::handlerFor((string) $row['type']);
        if ($jobClass === null) {
            self::terminate($id, 'dead', $state, "No handler for job type '{$row['type']}'");
            return;
        }
        /** @var Job $job */
        $job = new $jobClass();

        // A job reclaimed after too many crashes is dead-lettered before running.
        // >= matches the FAIL path in fail(), so both stop after max executions.
        if ($attempts >= $max) {
            self::terminate($id, 'dead', $state, 'Exceeded max attempts after repeated crashes');
            self::safeAbort($job, $payload, $state);
            return;
        }

        do {
            if (self::cancelRequested($id)) {
                self::terminate($id, 'cancelled', $state, 'Cancelled');
                self::safeAbort($job, $payload, $state);
                return;
            }

            try {
                $result = $job->step($payload, $state);
            } catch (\Throwable $e) {
                self::fail($id, $attempts, $max, $job, $payload, $state, $e->getMessage());
                return;
            }

            self::persist($id, $state);

            if ($result === JobState::DONE) {
                self::terminate($id, 'done', $state, $state->message() ?: 'Done');
                return;
            }
            if ($result === JobState::FAIL) {
                self::fail($id, $attempts, $max, $job, $payload, $state, $state->message() ?: 'Job failed');
                return;
            }
            // CONTINUE: yield to the next request when the budget is spent.
            if (self::shouldYield()) {
                self::requeue($id);
                self::spawn();
                return;
            }
        } while (true);
    }

    /** Persist state + progress + message and extend the lease (heartbeat). */
    private static function persist(int $id, JobState $state): void
    {
        global $wpdb;
        $wpdb->update(
            Schema::table(),
            [
                'state'       => wp_json_encode($state->data()),
                'progress'    => $state->progress(),
                'message'     => mb_substr($state->message(), 0, 255),
                'lease_until' => self::leaseUntil(),
                'updated_at'  => self::now(),
            ],
            ['id' => $id]
        );
    }

    /** Move a job to a terminal state (done|dead|cancelled|failed). */
    private static function terminate(int $id, string $status, JobState $state, string $message, ?int $attempts = null): void
    {
        global $wpdb;
        $data = [
            'status'           => $status,
            'progress'         => $status === 'done' ? 100 : $state->progress(),
            'message'          => mb_substr($message, 0, 255),
            'state'            => wp_json_encode($state->data()),
            'lease_until'      => null,
            'cancel_requested' => 0,
            'updated_at'       => self::now(),
        ];
        if ($attempts !== null) {
            $data['attempts'] = $attempts;
        }
        $wpdb->update(Schema::table(), $data, ['id' => $id]);
    }

    /** A step failed: retry with backoff, or dead-letter after max attempts. */
    private static function fail(
        int $id,
        int $attempts,
        int $max,
        Job $job,
        array $payload,
        JobState $state,
        string $message
    ): void {
        // A FAIL returned because the step saw the cancel flag (the documented
        // in-slice cancel protocol) is a cancellation, not a failure — terminal
        // `cancelled`, no retry/backoff.
        if (self::cancelRequested($id)) {
            self::terminate($id, 'cancelled', $state, 'Cancelled');
            self::safeAbort($job, $payload, $state);
            return;
        }

        $attempts++; // count this failure

        if ($attempts >= $max) {
            self::terminate($id, 'dead', $state, $message, $attempts);
            self::safeAbort($job, $payload, $state);
            return;
        }

        global $wpdb;
        $backoff = min(300, 15 * (2 ** ($attempts - 1)));
        $wpdb->update(
            Schema::table(),
            [
                'status'      => 'pending',
                'attempts'    => $attempts,
                'run_at'      => self::now(time() + $backoff),
                'message'     => mb_substr($message, 0, 255),
                'state'       => wp_json_encode($state->data()),
                'lease_until' => null,
                'updated_at'  => self::now(),
            ],
            ['id' => $id]
        );
    }

    /** Budget spent mid-job: return it to the pool for the next request to resume. */
    private static function requeue(int $id): void
    {
        global $wpdb;
        $wpdb->update(
            Schema::table(),
            ['status' => 'pending', 'run_at' => self::now(), 'lease_until' => null, 'updated_at' => self::now()],
            ['id' => $id]
        );
    }

    private static function safeAbort(Job $job, array $payload, JobState $state): void
    {
        try {
            $job->onAbort($payload, $state);
        } catch (\Throwable $e) {
            // Abort cleanup must never mask the terminal state.
        }
    }

    private static function budget(): float
    {
        if (self::$budgetOverride !== null) {
            return self::$budgetOverride;
        }
        $max = (int) ini_get('max_execution_time');
        if ($max > 0) {
            return (float) min(self::MAX_BUDGET, max(5, $max - 5));
        }

        return (float) self::MAX_BUDGET;
    }

    /** Test seam: pin the per-request budget (null = restore default). */
    public static function forceBudget(?float $seconds): void
    {
        self::$budgetOverride = $seconds;
    }

    private static function leaseUntil(): string
    {
        return self::now(time() + self::LEASE_SECONDS);
    }

    private static function now(?int $ts = null): string
    {
        return gmdate('Y-m-d H:i:s', $ts ?? time());
    }
}
