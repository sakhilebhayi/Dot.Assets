<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Support\Collection;

/**
 * The three lines of support (spec section 19): the service desk is line 1, the service provider's consultant line 2 and its engineer line 3. A person can work a
 * call whose line is at or below the highest line they hold (an engineer can pick up a line-1 call, a desk agent cannot take a line-2 one). The System Administrator
 * covers every line.
 */
class SupportLines
{
    public const MAX = 3;

    public function __construct(private readonly AccessResolver $access) {}

    public static function levelOf(Role $role): int
    {
        return match ($role) {
            Role::ServiceDesk => 1,
            Role::ServiceConsultant => 2,
            Role::ServiceEngineer, Role::SystemAdministrator => 3,
            default => 0,
        };
    }

    public static function label(int $line): string
    {
        return match ($line) {
            1 => 'Line 1 (service desk)',
            2 => 'Line 2 (consultant)',
            default => 'Line 3 (engineer)',
        };
    }

    /** The highest line this person holds here (0 = none). */
    public function highest(User $user): int
    {
        return (int) $this->access->assignments($user)->map(fn (RoleAssignment $a) => self::levelOf($a->role))->max();
    }

    public function canWork(User $user, int $line): bool
    {
        return $this->highest($user) >= $line;
    }

    /** The people whose own line is exactly this one: who is told when a call arrives in its queue. */
    public function staffOf(int $line): Collection
    {
        $roles = array_values(array_filter(Role::cases(), fn (Role $r) => self::levelOf($r) === $line && $r !== Role::SystemAdministrator));

        return User::query()->whereIn('id', RoleAssignment::query()->whereIn('role', array_map(fn (Role $r) => $r->value, $roles))->select('user_id'))->get();
    }

    /** People who can be given a call at this line: everyone who holds that line or a higher one. */
    public function assignable(int $line): Collection
    {
        $roles = array_values(array_filter(Role::cases(), fn (Role $r) => self::levelOf($r) >= $line));

        return User::query()->whereIn('id', RoleAssignment::query()->whereIn('role', array_map(fn (Role $r) => $r->value, $roles))->select('user_id'))->orderBy('name')->get();
    }
}
