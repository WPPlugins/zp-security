<?php

namespace Zpdock\Framework\Updates;

/**
 * The framework's memory of the last `GET /v1/updates/check` for one plugin — one
 * transient, `zpdock_<slug>_updates` (spec "Cache and failure"):
 *
 *   {checkedAt, freshUntil, installed, result|null, lastError|null, offered|null}
 *
 * Two lifetimes live in one record on purpose. `freshUntil` is the answer's window (12 h
 * for a 200/204, 1 h for every failure row): while it holds, `Checker` answers from here
 * and sends nothing. `offered` — the last 200's `{version, sha256}` — outlives that window
 * and every later failure, because core keeps `package` in its own `update_plugins`
 * transient and the admin may click Update long after the check; the `Downloader` needs
 * the digest for exactly that version and refuses without one. Only a change of the
 * installed version (or a `drop()`) ends it. Hence the transient's own TTL is long and
 * freshness is tracked inside the record.
 *
 * @phpstan-type Offered array{version:string,sha256:string}
 * @phpstan-type Record array{checkedAt:int,freshUntil:int,installed:string,result:?array<string,mixed>,lastError:?string,offered:?Offered}
 */
final class Cache
{
    /** A 200 or 204: core asks twice a day, so this is at most one feed call per core check. */
    public const FRESH_ANSWER = 12 * 3600;
    /** Every failure row: unreachable, 429, 5xx, non-JSON, 400/401/403. */
    public const FRESH_FAILURE = 3600;
    /** How long the record (and with it `offered`) may sit unread before WordPress reaps it. */
    private const KEEP = 30 * 24 * 3600;

    private string $slug;

    public function __construct(string $slug)
    {
        $this->slug = $slug;
    }

    public static function key(string $slug): string
    {
        return "zpdock_{$slug}_updates";
    }

    /**
     * The drop every outside event uses — activation, a status move on verify,
     * deactivation, "Check now". Static so the license stack needs no instance.
     */
    public static function forget(string $slug): void
    {
        delete_transient(self::key($slug));
    }

    /** @return Record|null */
    public function get(): ?array
    {
        $raw = get_transient(self::key($this->slug));
        if (!is_array($raw) || !isset($raw['installed'])) {
            return null;
        }

        return [
            'checkedAt'  => (int) ($raw['checkedAt'] ?? 0),
            'freshUntil' => (int) ($raw['freshUntil'] ?? 0),
            'installed'  => (string) $raw['installed'],
            'result'     => is_array($raw['result'] ?? null) ? $raw['result'] : null,
            'lastError'  => isset($raw['lastError']) ? (string) $raw['lastError'] : null,
            'offered'    => self::validOffered($raw['offered'] ?? null),
        ];
    }

    /** Whether the record answers for `$installed` right now, without a call. */
    public function fresh(?array $record, string $installed, ?int $now = null): bool
    {
        return $record !== null
            && $record['installed'] === $installed
            && $record['freshUntil'] > ($now ?? time());
    }

    /**
     * Record a 200 document: offered moves to this version.
     *
     * @param array<string,mixed> $result the validated feed document
     */
    public function putOffer(string $installed, array $result): void
    {
        $this->write($installed, $result, null, [
            'version' => (string) $result['version'],
            'sha256'  => (string) $result['sha256'],
        ], self::FRESH_ANSWER);
    }

    /** A 204: nothing newer. A previous offer for the same installed version stays. */
    public function putNothing(string $installed): void
    {
        $this->write($installed, null, null, $this->carriedOffer($installed), self::FRESH_ANSWER);
    }

    /** Any failure row. `result` goes, `offered` stays (spec: a hold never clears it). */
    public function putFailure(string $installed, string $error): void
    {
        $this->write($installed, null, $error, $this->carriedOffer($installed), self::FRESH_FAILURE);
    }

    public function drop(): void
    {
        self::forget($this->slug);
    }

    /** @return Offered|null */
    private function carriedOffer(string $installed): ?array
    {
        $prev = $this->get();

        return $prev !== null && $prev['installed'] === $installed ? $prev['offered'] : null;
    }

    /**
     * @param array<string,mixed>|null $result
     * @param Offered|null              $offered
     */
    private function write(string $installed, ?array $result, ?string $error, ?array $offered, int $freshFor): void
    {
        $now = time();
        set_transient(self::key($this->slug), [
            'checkedAt'  => $now,
            'freshUntil' => $now + $freshFor,
            'installed'  => $installed,
            'result'     => $result,
            'lastError'  => $error,
            'offered'    => $offered,
        ], self::KEEP);
    }

    /** @return Offered|null */
    private static function validOffered($offered): ?array
    {
        if (!is_array($offered) || !isset($offered['version'], $offered['sha256'])) {
            return null;
        }

        return ['version' => (string) $offered['version'], 'sha256' => (string) $offered['sha256']];
    }
}
