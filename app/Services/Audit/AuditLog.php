<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\User;
use App\Services\Webhooks\Webhooks;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The only writer of the audit chain. Each entry stores the hash of the one before it and its own, so changing, removing or inserting a row breaks every
 * row after it; verify() finds the first break. One chain per organisation (chain 0 holds events that belong to none). Writes take the chain's lock inside
 * a transaction (SQLite: the IMMEDIATE transaction mode; PostgreSQL: FOR UPDATE on the chain head), so two writers can never both extend the same head.
 * The database also refuses UPDATE and DELETE on the table (triggers).
 *
 * WHO (actor_id), WHAT (action, subject, before, after), WHEN (created_at), WHERE (source, request id, hashed IP), WHY (reason), approval status.
 */
class AuditLog
{
    private static ?string $processRequestId = null;

    /**
     * @param  array{organisation_id?: int|null, actor?: User|int|null, subject?: Model|null, subject_type?: string|null, subject_id?: int|null, before?: array<string, mixed>|null, after?: array<string, mixed>|null, reason?: string|null, source?: string, approval_status?: string|null}  $entry
     * @return int the new entry's id
     */
    public function record(string $action, array $entry = []): int
    {
        $organisation = array_key_exists('organisation_id', $entry) ? $entry['organisation_id'] : CurrentOrganisation::id();
        $actor = $entry['actor'] ?? Auth::id();
        $actorId = $actor instanceof User ? $actor->getKey() : ($actor === null ? null : (int) $actor);
        $subject = $entry['subject'] ?? null;

        $row = [
            'chain' => (int) ($organisation ?? 0),
            'organisation_id' => $organisation,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subject !== null ? Str::snake(class_basename($subject)) : ($entry['subject_type'] ?? null),
            'subject_id' => $subject !== null ? (int) $subject->getKey() : ($entry['subject_id'] ?? null),
            'before' => isset($entry['before']) ? self::canonical($entry['before']) : null,
            'after' => isset($entry['after']) ? self::canonical($entry['after']) : null,
            'reason' => isset($entry['reason']) && $entry['reason'] !== '' ? mb_substr((string) $entry['reason'], 0, 500) : null,
            'source' => $entry['source'] ?? (app()->runningInConsole() ? 'console' : 'web'),
            'approval_status' => $entry['approval_status'] ?? null,
            'request_id' => $this->requestId(),
            'ip_hash' => $this->ipHash(),
            'created_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ];

        $id = DB::transaction(function () use ($row): int {
            $head = $this->lockedHead($row['chain']);
            $row['seq'] = $head->head_seq + 1;
            $row['prev_hash'] = $head->head_hash;
            $row['hash'] = self::hashOf($row);

            $id = (int) DB::table('audit_entries')->insertGetId($row);

            DB::table('audit_chains')->where('chain', $row['chain'])->update(['head_seq' => $row['seq'], 'head_hash' => $row['hash']]);

            return $id;
        });

        $this->tellWebhooks($row);

        return $id;
    }

    /** Webhooks hear of an entry once the work that wrote it has committed (a rolled-back action is never announced). Never throws. */
    private function tellWebhooks(array $row): void
    {
        if ($row['organisation_id'] === null || str_starts_with($row['action'], 'webhook.') || str_starts_with($row['action'], 'api.')) {
            return;
        }

        DB::afterCommit(fn () => app(Webhooks::class)->emit($row['action'], (int) $row['organisation_id'], $row['subject_type'], $row['subject_id'] !== null ? (int) $row['subject_id'] : null));
    }

    /**
     * Walk one chain from its first row: every link, every hash, every sequence number, and the head the chain says it has.
     *
     * @return array{ok: bool, checked: int, broken_at: int|null, message: string}
     */
    public function verify(?int $organisationId): array
    {
        $chain = (int) ($organisationId ?? 0);
        $expectedPrev = str_repeat('0', 64);
        $expectedSeq = 1;
        $checked = 0;

        foreach (DB::table('audit_entries')->where('chain', $chain)->orderBy('seq')->lazyById(500) as $row) {
            $data = (array) $row;

            if ((int) $data['seq'] !== $expectedSeq) {
                return $this->broken($checked, $expectedSeq, 'An entry is missing or out of order.');
            }

            if ($data['prev_hash'] !== $expectedPrev) {
                return $this->broken($checked, $expectedSeq, 'An entry no longer follows the one before it.');
            }

            if (! hash_equals(self::hashOf($data), (string) $data['hash'])) {
                return $this->broken($checked, $expectedSeq, 'An entry has been changed since it was written.');
            }

            $expectedPrev = (string) $data['hash'];
            $expectedSeq++;
            $checked++;
        }

        $head = DB::table('audit_chains')->where('chain', $chain)->first();
        $headSeq = (int) ($head->head_seq ?? 0);

        if ($headSeq !== $checked || ($head !== null && $head->head_hash !== $expectedPrev && $checked > 0)) {
            return $this->broken($checked, $checked + 1, 'The end of the chain is missing entries.');
        }

        return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'message' => $checked === 0 ? 'The chain is empty.' : "All {$checked} entries are intact."];
    }

    /** @param  array<string, mixed>  $row */
    public static function hashOf(array $row): string
    {
        $fields = [
            'chain', 'seq', 'organisation_id', 'actor_id', 'action', 'subject_type', 'subject_id', 'before', 'after', 'reason', 'source',
            'approval_status', 'request_id', 'ip_hash', 'created_at', 'prev_hash',
        ];

        $payload = [];

        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            $payload[$field] = $value === null ? null : (string) $value;
        }

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Sorted keys at every level, so the same data always becomes the same text. */
    public static function canonical(mixed $value): string
    {
        return (string) json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn ($v) => self::sorted($v), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function lockedHead(int $chain): object
    {
        DB::table('audit_chains')->insertOrIgnore(['chain' => $chain, 'head_seq' => 0, 'head_hash' => str_repeat('0', 64)]);

        $head = DB::table('audit_chains')->where('chain', $chain)->lockForUpdate()->first();

        if ($head === null) {
            throw new RuntimeException('The audit chain could not be opened.');
        }

        return $head;
    }

    /** @return array{ok: bool, checked: int, broken_at: int|null, message: string} */
    private function broken(int $checked, int $at, string $message): array
    {
        return ['ok' => false, 'checked' => $checked, 'broken_at' => $at, 'message' => "{$message} The first problem is at entry {$at}."];
    }

    private function requestId(): string
    {
        if (app()->bound('request') && ! app()->runningInConsole()) {
            $request = request();
            $id = $request->attributes->get('assets.request_id');

            if (! is_string($id)) {
                $id = (string) Str::ulid();
                $request->attributes->set('assets.request_id', $id);
            }

            return $id;
        }

        return self::$processRequestId ??= (string) Str::ulid();
    }

    private function ipHash(): ?string
    {
        if (app()->runningInConsole() || ! app()->bound('request')) {
            return null;
        }

        $ip = request()->ip();

        return $ip === null ? null : substr(hash_hmac('sha256', $ip, (string) config('app.key')), 0, 16);
    }
}
