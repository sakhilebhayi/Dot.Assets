<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\Disposal;
use App\Models\Movement;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationProject;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Who is told when something in the register needs a decision or has been decided (P3, P5 and P7 deferred these to the notification engine). Wired to the models' own
 * events so no service has to remember to send one, and it never writes anything but the notice: a notice that cannot be sent is reported and the work goes on. A notice
 * is queued after the commit, so one for a change that was rolled back is never sent, and nobody is told about their own action.
 */
class NoticeEvents
{
    public static function register(): void
    {
        ApprovalRequest::created(fn (ApprovalRequest $r) => self::run(fn () => self::holders(Permission::AssetsApprove, $r->proposed_by, 'approval.requested', 'An approval is waiting for you', 'A request to change the register is waiting for a decision.', route('approvals.index'), self::coversAssets([$r->asset_id]))));
        ApprovalRequest::updated(fn (ApprovalRequest $r) => self::run(fn () => $r->wasChanged('status') && $r->status->value !== 'pending'
            ? self::to([$r->proposed_by], $r->decided_by, 'approval.decided', 'Your request was '.$r->status->value, 'A request you made to change the register was '.$r->status->value.'.', route('approvals.index')) : null));

        // The items are written just after the movement row, so who is told is worked out once the transaction has committed and they exist.
        Movement::created(fn (Movement $m) => DB::afterCommit(fn () => self::run(fn () => self::holders(Permission::MovementsApprove, $m->requested_by, 'movement.requested', 'A movement needs your approval', 'Assets are waiting to be moved.', route('movements.show', $m), self::coversAssets($m->items()->pluck('asset_id')->all())))));
        Movement::updated(fn (Movement $m) => self::run(fn () => $m->wasChanged('status') && in_array(self::value($m->status), ['approved', 'rejected'], true)
            ? self::to([$m->requested_by], $m->decided_by, 'movement.decided', 'Your movement was '.self::value($m->status), 'A movement you requested was '.self::value($m->status).'.', route('movements.show', $m)) : null));

        Disposal::created(fn (Disposal $d) => self::run(fn () => self::holders(Permission::DisposalsApprove, $d->requested_by, 'disposal.requested', 'A disposal needs your decision', 'An asset is waiting to be disposed of.', route('disposals.show', $d), self::coversAssets([$d->asset_id]))));
        Disposal::updated(fn (Disposal $d) => self::run(function () use ($d) {
            if (! $d->wasChanged('status')) {
                return null;
            }

            $status = self::value($d->status);

            if ($status === 'asset_approved') {
                return self::holders(Permission::DisposalsApproveFinance, $d->asset_decided_by, 'disposal.requested', 'A disposal needs finance approval', 'A disposal was approved for the asset side and waits for finance.', route('disposals.show', $d), self::coversAssets([$d->asset_id]));
            }

            return in_array($status, ['approved', 'rejected', 'completed'], true)
                ? self::to([$d->requested_by], $d->finance_decided_by ?? $d->asset_decided_by, 'disposal.decided', 'Your disposal was '.$status, 'A disposal you requested was '.$status.'.', route('disposals.show', $d)) : null;
        }));

        VerificationProject::updated(fn (VerificationProject $p) => self::run(function () use ($p) {
            if (! $p->wasChanged('status')) {
                return null;
            }

            return match (self::value($p->status)) {
                'active' => self::to($p->verifiers()->get(), null, 'verification.assigned', 'You were added to a verification project', 'A verification project you are assigned to is now active.', route('verification.show', $p)),
                'closed' => self::holders(Permission::VerificationReview, null, 'verification.review', 'A verification project is ready for review', 'A verification project was closed and its results can be reviewed.', route('verification.show', $p), fn (User $u, Permission $permission): bool => app(AccessResolver::class)->canCreateIn($u, $permission, $p->department_id, $p->cost_centre_id)),
                default => null,
            };
        }));
    }

    /**
     * Everyone in the current organisation whose role holds the permission, bar the person who acted.
     *
     * @return Collection<int, User>
     */
    public static function people(Permission $permission, ?int $exceptUserId = null): Collection
    {
        $access = app(AccessResolver::class);
        $ids = RoleAssignment::query()->pluck('user_id')->unique()->values();

        return User::query()->whereIn('id', $ids)->get()->filter(fn (User $u) => $u->getKey() !== $exceptUserId && $access->can($u, $permission))->values();
    }

    /**
     * @param  null|\Closure(User, Permission): bool  $covers  Whether this holder's role reaches the record: a notice that names a record must not go to someone whose scope cannot open it.
     */
    private static function holders(Permission $permission, ?int $exceptUserId, string $type, string $title, string $message, string $url, ?\Closure $covers = null): bool
    {
        $people = self::people($permission, $exceptUserId);

        if ($covers !== null) {
            $people = $people->filter(fn (User $u) => $covers($u, $permission))->values();
        }

        return self::to($people, $exceptUserId, $type, $title, $message, $url);
    }

    /**
     * A holder covers the record when their role reaches at least one of its assets (an unrestricted role reaches all of them).
     *
     * @param  list<int|null>  $assetIds
     */
    private static function coversAssets(array $assetIds): \Closure
    {
        return function (User $u, Permission $permission) use ($assetIds): bool {
            $access = app(AccessResolver::class);
            $assets = Asset::query()->whereIn('id', array_filter($assetIds))->get();

            return $assets->isNotEmpty() && $assets->contains(fn (Asset $a) => $access->canOn($u, $permission, $a));
        };
    }

    /** @param  iterable<int|User>  $people */
    private static function to(iterable $people, ?int $exceptUserId, string $type, string $title, string $message, string $url): bool
    {
        $users = Collection::make($people)->map(fn ($p) => $p instanceof User ? $p : User::query()->find($p))->filter()->filter(fn (User $u) => $u->getKey() !== $exceptUserId)->unique(fn (User $u) => $u->getKey())->values();

        if ($users->isEmpty()) {
            return false;
        }

        Notification::send($users, new SupportNotice($type, $title, $message, $url));

        return true;
    }

    private static function run(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function value(mixed $status): string
    {
        return $status instanceof BackedEnum ? (string) $status->value : (string) $status;
    }

    /** For tests: the model that fires these. @return list<class-string<Model>> */
    public static function models(): array
    {
        return [ApprovalRequest::class, Movement::class, Disposal::class, VerificationProject::class];
    }
}
