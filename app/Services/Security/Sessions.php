<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Active sessions (database session driver): who is signed in, from where (the browser's name only, never an address) and since when; an administrator may end another
 * person's session. It lists only people who hold a role in this organisation, and ending one is an audit entry and a security event.
 */
class Sessions
{
    public function __construct(private readonly AuditLog $audit, private readonly SecurityLog $log) {}

    public function available(): bool
    {
        return config('session.driver') === 'database' && Schema::hasTable('sessions');
    }

    /** @return Collection<int, \stdClass> each with id, user_id, name, agent, last_activity and current */
    public function active(?string $exceptId = null): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        $ids = RoleAssignment::query()->pluck('user_id')->unique()->values();
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id');
        $limit = now()->subMinutes((int) config('session.lifetime', 120))->getTimestamp();

        /** @var Collection<int, \stdClass> $sessions */
        $sessions = DB::table('sessions')->whereIn('user_id', $ids)->where('last_activity', '>=', $limit)->orderByDesc('last_activity')->limit(200)->get(['id', 'user_id', 'user_agent', 'last_activity'])
            ->map(fn ($s) => (object) ['id' => (string) $s->id, 'user_id' => (int) $s->user_id, 'name' => (string) ($names[$s->user_id] ?? 'Unknown'), 'agent' => $this->browser((string) $s->user_agent), 'last_activity' => (int) $s->last_activity, 'current' => $s->id === $exceptId]);

        return $sessions;
    }

    public function end(User $by, string $sessionId): bool
    {
        $row = DB::table('sessions')->where('id', $sessionId)->first(['id', 'user_id']);
        $member = $row !== null && RoleAssignment::query()->where('user_id', $row->user_id)->exists();

        if (! $member) {
            return false;
        }

        DB::table('sessions')->where('id', $sessionId)->delete();
        $target = User::query()->find($row->user_id);
        $this->audit->record('security.session_ended', ['actor' => $by, 'subject_type' => 'user', 'subject_id' => $row->user_id]);
        $this->log->record(SecurityLog::SESSION_ENDED, $target, 'Ended by '.$by->name);

        return true;
    }

    private function browser(string $agent): string
    {
        foreach (['Edg' => 'Edge', 'Chrome' => 'Chrome', 'Firefox' => 'Firefox', 'Safari' => 'Safari'] as $needle => $name) {
            if (str_contains($agent, $needle)) {
                return $name.(preg_match('/Mobile|Android|iPhone/', $agent) ? ' on a phone' : '');
            }
        }

        return $agent === '' ? 'Unknown' : 'Other browser';
    }
}
