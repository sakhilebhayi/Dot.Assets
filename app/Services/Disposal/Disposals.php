<?php

declare(strict_types=1);

namespace App\Services\Disposal;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\Disposal;
use App\Models\MovementItem;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetChanges;
use App\Services\Register\Settings;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Disposal of an asset (spec section 6). The chain is: requested by one person, approved for the asset side by a second, approved for finance by a third
 * (when the organisation asks for it, the default), then carried out, which moves the asset to Disposed through the lifecycle machine (retired first when it
 * has to be). Nobody decides their own request, and the two approvers are different people. The carrying value is taken when it is carried out, and the gain or
 * loss is the proceeds less that value.
 *
 * Every other way an asset reaches Disposed (an approved lifecycle request, a reconciliation write-off) leaves a completed disposal here too (recordCompleted),
 * so the register of disposals is complete whichever door was used.
 */
class Disposals
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly AssetChanges $changes,
        private readonly ApprovalGuard $guard,
        private readonly AccessResolver $access,
        private readonly Settings $settings,
    ) {}

    /** @throws DisposalRefused */
    public function request(User $actor, Asset $asset, DisposalMethod $method, string $reason, string $disposalOn, string|int|null $proceeds = null, ?string $recipient = null, string $source = 'web'): Disposal
    {
        if (blank(trim($reason))) {
            throw new DisposalRefused('Say why the asset is being disposed of.');
        }

        $proceedsCents = is_int($proceeds) ? $proceeds : ($proceeds === null || trim((string) $proceeds) === '' ? 0 : Cents::parse((string) $proceeds));

        if ($proceedsCents === null || $proceedsCents < 0) {
            throw new DisposalRefused('That amount is not money. Use digits such as 12500 or 12 500.50, with no minus sign.');
        }

        $recipient = $recipient !== null && trim($recipient) !== '' ? mb_substr(trim($recipient), 0, 160) : null;

        if ($proceedsCents > 0 && ! $method->bringsProceeds()) {
            throw new DisposalRefused("A {$method->label()} has no proceeds. Leave the amount empty, or choose sale, auction or trade-in.");
        }

        if ($recipient === null && in_array($method, [DisposalMethod::Sale, DisposalMethod::Auction, DisposalMethod::TradeIn, DisposalMethod::Donation, DisposalMethod::TransferOut], true)) {
            throw new DisposalRefused('Say who the buyer or recipient is.');
        }

        $on = $this->date($disposalOn);

        return DB::transaction(function () use ($actor, $asset, $method, $reason, $on, $proceedsCents, $recipient, $source): Disposal {
            $asset = Asset::query()->whereKey($asset->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->access->canOn($actor, Permission::DisposalsRequest, $asset)) {
                throw new DisposalRefused('You do not have the right to dispose of this asset.');
            }

            $this->assertDisposable($asset);

            if (MovementItem::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists()) {
                throw new DisposalRefused('The asset is in a movement that has not finished.');
            }

            if (Disposal::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists()) {
                throw new DisposalRefused('The asset already has a disposal in progress.');
            }

            $disposal = Disposal::query()->create([
                'reference' => $this->nextReference(), 'asset_id' => $asset->getKey(), 'open_asset_id' => $asset->getKey(), 'status' => DisposalStatus::Requested,
                'method' => $method, 'reason' => trim($reason), 'disposal_on' => $on->toDateString(), 'proceeds_cents' => $proceedsCents, 'recipient' => $recipient,
                'write_off' => $method === DisposalMethod::WriteOff, 'requested_by' => $actor->getKey(),
            ]);

            $this->audit->record('disposal.requested', [
                'subject' => $disposal, 'actor' => $actor, 'source' => $source, 'reason' => $reason, 'approval_status' => 'pending',
                'after' => ['reference' => $disposal->reference, 'asset_id' => $asset->getKey(), 'asset' => $asset->asset_number, 'method' => $method->value, 'proceeds_cents' => $proceedsCents, 'disposal_on' => $on->toDateString()],
            ]);

            return $disposal;
        });
    }

    /** The asset side's decision. @throws DisposalRefused|ApprovalRefused */
    public function decideAsset(User $decider, Disposal $disposal, bool $approve, ?string $note = null, string $source = 'web'): Disposal
    {
        return DB::transaction(function () use ($decider, $disposal, $approve, $note, $source): Disposal {
            $disposal = $this->locked($disposal);
            $asset = $this->assetOf($disposal);

            if ($disposal->status !== DisposalStatus::Requested) {
                throw new DisposalRefused("This disposal is {$disposal->status->label()}, so the asset side cannot decide it now.");
            }

            $this->guard->assertDifferentPeople($disposal->requested_by, $decider->getKey(), 'disposal request');
            $this->mustHold($decider, Permission::DisposalsApprove, $asset, 'approve this disposal');

            if (! $approve && blank($note)) {
                throw new DisposalRefused('Say why you are rejecting it.');
            }

            $next = ! $approve ? DisposalStatus::Rejected : ($this->settings->current()->disposal_needs_finance ? DisposalStatus::AssetApproved : DisposalStatus::Approved);

            $disposal->forceFill(['status' => $next, 'asset_decided_by' => $decider->getKey(), 'asset_decided_at' => now(), 'asset_decision_note' => $note !== null ? mb_substr($note, 0, 500) : null])->save();

            if (! $approve) {
                $this->release($disposal);
            }

            $this->audit->record($approve ? 'disposal.asset_approved' : 'disposal.rejected', [
                'subject' => $disposal, 'actor' => $decider, 'source' => $source, 'reason' => $note, 'approval_status' => $approve ? 'approved' : 'rejected', 'after' => ['reference' => $disposal->reference, 'status' => $next->value],
            ]);

            return $disposal;
        });
    }

    /** Finance's decision: a third person, neither the requester nor the asset-side approver. @throws DisposalRefused|ApprovalRefused */
    public function decideFinance(User $decider, Disposal $disposal, bool $approve, ?string $note = null, string $source = 'web'): Disposal
    {
        return DB::transaction(function () use ($decider, $disposal, $approve, $note, $source): Disposal {
            $disposal = $this->locked($disposal);
            $asset = $this->assetOf($disposal);

            if ($disposal->status !== DisposalStatus::AssetApproved) {
                throw new DisposalRefused("This disposal is {$disposal->status->label()}, so finance cannot decide it now.");
            }

            $this->guard->assertDifferentPeople($disposal->requested_by, $decider->getKey(), 'disposal request');
            $this->guard->assertDifferentPeople((int) $disposal->asset_decided_by, $decider->getKey(), 'asset-side approval');
            $this->mustHold($decider, Permission::DisposalsApproveFinance, $asset, 'approve this disposal for finance');

            if (! $approve && blank($note)) {
                throw new DisposalRefused('Say why you are rejecting it.');
            }

            $next = $approve ? DisposalStatus::Approved : DisposalStatus::Rejected;
            $disposal->forceFill(['status' => $next, 'finance_decided_by' => $decider->getKey(), 'finance_decided_at' => now(), 'finance_decision_note' => $note !== null ? mb_substr($note, 0, 500) : null])->save();

            if (! $approve) {
                $this->release($disposal);
            }

            $this->audit->record($approve ? 'disposal.finance_approved' : 'disposal.rejected', [
                'subject' => $disposal, 'actor' => $decider, 'source' => $source, 'reason' => $note, 'approval_status' => $approve ? 'approved' : 'rejected', 'after' => ['reference' => $disposal->reference, 'status' => $next->value],
            ]);

            return $disposal;
        });
    }

    /** Carry it out: the asset becomes Disposed. @throws DisposalRefused|ApprovalRefused */
    public function complete(User $actor, Disposal $disposal, string $source = 'web'): Disposal
    {
        return DB::transaction(function () use ($actor, $disposal, $source): Disposal {
            $disposal = $this->locked($disposal);
            $asset = Asset::query()->whereKey($disposal->asset_id)->lockForUpdate()->firstOrFail();

            if ($disposal->status !== DisposalStatus::Approved) {
                throw new DisposalRefused("This disposal is {$disposal->status->label()}, so it cannot be carried out now.");
            }

            $this->mustHold($actor, Permission::DisposalsComplete, $asset, 'record this disposal as carried out');
            $path = $this->assertDisposable($asset);
            $requester = User::query()->findOrFail($disposal->requested_by);
            $carrying = (int) $asset->current_value_cents;

            foreach ($path as $step) {
                $asset->refresh();
                $this->changes->apply($asset, ['lifecycle' => $step], $requester, $source === 'web' ? 'disposal:'.$disposal->reference : $source, $disposal->reason, 'approved', null, 'asset.disposal', $actor);
            }

            $disposal->forceFill([
                'status' => DisposalStatus::Completed, 'open_asset_id' => null, 'carrying_value_cents' => $carrying, 'gain_loss_cents' => $disposal->proceeds_cents - $carrying,
                'completed_by' => $actor->getKey(), 'completed_at' => now(), 'closed_by' => $actor->getKey(), 'closed_at' => now(),
            ])->save();

            $this->audit->record('disposal.completed', [
                'subject' => $disposal, 'actor' => $actor, 'source' => $source, 'approval_status' => 'approved',
                'after' => ['reference' => $disposal->reference, 'asset_id' => $asset->getKey(), 'proceeds_cents' => $disposal->proceeds_cents, 'carrying_value_cents' => $carrying, 'gain_loss_cents' => $disposal->gain_loss_cents],
            ]);

            return $disposal;
        });
    }

    /** @throws DisposalRefused */
    public function cancel(User $actor, Disposal $disposal, string $note, string $source = 'web'): Disposal
    {
        return DB::transaction(function () use ($actor, $disposal, $note, $source): Disposal {
            $disposal = $this->locked($disposal);

            if (! $disposal->status->canMoveTo(DisposalStatus::Cancelled)) {
                throw new DisposalRefused("This disposal is {$disposal->status->label()} and cannot be cancelled.");
            }

            if (blank(trim($note))) {
                throw new DisposalRefused('Say why the disposal is being cancelled.');
            }

            $disposal->forceFill(['status' => DisposalStatus::Cancelled, 'closed_by' => $actor->getKey(), 'closed_at' => now(), 'close_note' => mb_substr(trim($note), 0, 500)])->save();
            $this->release($disposal);

            $this->audit->record('disposal.cancelled', ['subject' => $disposal, 'actor' => $actor, 'source' => $source, 'reason' => $note, 'after' => ['reference' => $disposal->reference]]);

            return $disposal;
        });
    }

    /**
     * An asset that has just become Disposed by another door (an approved lifecycle request, a reconciliation write-off) gets its completed disposal here.
     * The caller owns the transaction and has already moved the asset. One per reconciliation case: asking again for the same case returns the first.
     */
    public function recordCompleted(Asset $asset, User $proposer, User $decider, DisposalMethod $method, string $reason, string $source, ?int $exceptionId = null): Disposal
    {
        if ($exceptionId !== null && ($existing = Disposal::query()->where('exception_id', $exceptionId)->first()) !== null) {
            return $existing;
        }

        $carrying = (int) $asset->current_value_cents;

        $disposal = Disposal::query()->create([
            'reference' => $this->nextReference(), 'asset_id' => $asset->getKey(), 'open_asset_id' => null, 'status' => DisposalStatus::Completed, 'method' => $method,
            'reason' => mb_substr($reason, 0, 500), 'disposal_on' => now()->toDateString(), 'proceeds_cents' => 0, 'write_off' => $method === DisposalMethod::WriteOff,
            'carrying_value_cents' => $carrying, 'gain_loss_cents' => -$carrying, 'requested_by' => $proposer->getKey(), 'asset_decided_by' => $decider->getKey(), 'asset_decided_at' => now(),
            'completed_by' => $decider->getKey(), 'completed_at' => now(), 'closed_by' => $decider->getKey(), 'closed_at' => now(), 'exception_id' => $exceptionId,
        ]);

        $this->audit->record('disposal.recorded', [
            'subject' => $disposal, 'actor' => $decider, 'source' => $source, 'reason' => $reason, 'approval_status' => 'approved',
            'after' => ['reference' => $disposal->reference, 'asset_id' => $asset->getKey(), 'method' => $method->value, 'carrying_value_cents' => $carrying, 'exception_id' => $exceptionId],
        ]);

        return $disposal;
    }

    /** Is a disposal of this asset under way? */
    public function openFor(Asset $asset): bool
    {
        return Disposal::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists();
    }

    /**
     * Disposals this person may see: those of assets they may see.
     *
     * @return Builder<Disposal>
     */
    public function visibleTo(User $user): Builder
    {
        // A role that covers the whole organisation sees every disposal: no need to match each one against the whole register.
        if ($this->access->canAcrossOrganisation($user, Permission::DisposalsView)) {
            return Disposal::query();
        }

        return Disposal::query()->whereIn('asset_id', $this->access->limitAssets(Asset::query(), $user, Permission::DisposalsView)->select('assets.id'));
    }

    /**
     * @return list<AssetLifecycle> the moves that dispose of it
     *
     * @throws DisposalRefused
     */
    private function assertDisposable(Asset $asset): array
    {
        if ($asset->isArchived() || $asset->pending_approval) {
            throw new DisposalRefused('The asset is archived or not yet approved, so it cannot be disposed of.');
        }

        return $asset->lifecycle->pathToDisposed()
            ?? throw new DisposalRefused("The asset is {$asset->lifecycle->label()} and cannot be disposed of from there. Bring it into service first.");
    }

    /** @throws ApprovalRefused */
    private function mustHold(User $user, Permission $permission, Asset $asset, string $what): void
    {
        if (! $this->access->canOn($user, $permission, $asset)) {
            throw new ApprovalRefused("You do not have the right to {$what}.");
        }
    }

    private function assetOf(Disposal $disposal): Asset
    {
        return Asset::query()->whereKey($disposal->asset_id)->firstOrFail();
    }

    private function release(Disposal $disposal): void
    {
        $disposal->forceFill(['open_asset_id' => null, 'closed_by' => $disposal->closed_by ?? ($disposal->finance_decided_by ?? $disposal->asset_decided_by), 'closed_at' => $disposal->closed_at ?? now()])->save();
    }

    private function locked(Disposal $disposal): Disposal
    {
        return Disposal::query()->whereKey($disposal->getKey())->lockForUpdate()->firstOrFail();
    }

    private function date(string $value): Carbon
    {
        try {
            return Carbon::createFromFormat('!Y-m-d', $value) ?: throw new DisposalRefused('The date is not a date.');
        } catch (\Throwable) {
            throw new DisposalRefused('The date is not a date.');
        }
    }

    private function nextReference(): string
    {
        $next = Disposal::query()->count() + 1;

        while (Disposal::query()->where('reference', sprintf('DS-%06d', $next))->exists()) {
            $next++;
        }

        return sprintf('DS-%06d', $next);
    }
}
