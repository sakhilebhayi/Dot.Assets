<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\ExceptionStatus;
use App\Enums\Permission;
use App\Enums\ReconClass;
use App\Enums\ResolutionKind;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Disposal;
use App\Models\FinancialRegisterLine;
use App\Models\MatchLink;
use App\Models\MovementItem;
use App\Models\ReconciliationException;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Disposal\Disposals;
use App\Services\Import\Normaliser;
use App\Services\Register\AssetChanges;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The life of one exception (spec section 12): someone is given it (an owner and a due date), someone proposes how it ends, and a DIFFERENT person decides.
 * When the answer changes the register it does so through AssetChanges, with the decision standing as the second person's approval. Nothing here touches a
 * signed-off run, and a proposal is checked again at the moment it is decided against a register that may have moved.
 */
class ExceptionWorkflow
{
    public const MAX_BULK = 200;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly ApprovalGuard $guard,
        private readonly AccessResolver $access,
        private readonly AssetChanges $changes,
    ) {}

    /**
     * @throws ReconciliationRefused
     * @throws ApprovalRefused
     */
    public function assign(User $actor, ReconciliationException $exception, ?int $ownerId, ?string $dueOn): ReconciliationException
    {
        $this->assertCan($actor, Permission::ReconciliationWork);

        return DB::transaction(function () use ($actor, $exception, $ownerId, $dueOn): ReconciliationException {
            $exception = $this->lock($exception);
            $this->assertEditable($exception);

            if (! $exception->status->isActive()) {
                throw new ReconciliationRefused('This case is already closed.');
            }

            $owner = null;

            if ($ownerId !== null) {
                $owner = User::query()->find($ownerId);

                if ($owner === null || ! $this->access->canAcrossOrganisation($owner, Permission::ReconciliationWork)) {
                    throw new ReconciliationRefused('That person cannot work on reconciliation cases here.');
                }
            }

            $due = $dueOn !== null && $dueOn !== '' ? $this->date($dueOn) : null;
            $before = ['owner_id' => $exception->owner_id, 'due_on' => $exception->due_on?->toDateString()];

            $exception->forceFill(['owner_id' => $owner?->getKey(), 'due_on' => $due ?? $exception->due_on])->save();

            $this->audit->record('reconciliation.exception.assigned', [
                'subject' => $exception, 'actor' => $actor, 'before' => $before, 'after' => ['owner_id' => $exception->owner_id, 'due_on' => $exception->due_on?->toDateString()],
                'reason' => $exception->reference().' given to '.($owner !== null ? $owner->name : 'nobody'),
            ]);

            return $exception;
        });
    }

    /**
     * @throws ReconciliationRefused
     * @throws ApprovalRefused
     */
    public function propose(User $actor, ReconciliationException $exception, ResolutionKind $kind, string $reason): ReconciliationException
    {
        $this->assertCan($actor, Permission::ReconciliationWork);

        return DB::transaction(function () use ($actor, $exception, $kind, $reason): ReconciliationException {
            $exception = $this->lock($exception);
            $this->assertEditable($exception);

            if ($exception->status !== ExceptionStatus::Open) {
                throw new ReconciliationRefused($exception->status === ExceptionStatus::Proposed ? 'A proposal is already waiting for a decision.' : 'This case is already closed.');
            }

            if (! in_array($kind, $exception->class->resolutions(), true)) {
                throw new ReconciliationRefused('"'.$kind->label().'" is not a way to close this kind of case.');
            }

            if (mb_strlen(trim($reason)) < 5) {
                throw new ReconciliationRefused('Say why, in a few words, so the person deciding can see it.');
            }

            $proposal = $this->build($exception, $kind);

            $exception->forceFill([
                'status' => ExceptionStatus::Proposed, 'resolution' => $kind, 'proposal' => $proposal, 'proposal_reason' => mb_substr(trim($reason), 0, 500),
                'proposed_by' => $actor->getKey(), 'proposed_at' => now(), 'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
            ])->save();

            $this->audit->record('reconciliation.exception.proposed', [
                'subject' => $exception, 'actor' => $actor, 'reason' => trim($reason), 'approval_status' => 'pending',
                'before' => ['status' => ExceptionStatus::Open->value], 'after' => ['status' => ExceptionStatus::Proposed->value, 'resolution' => $kind->value, 'proposal' => $proposal],
            ]);

            return $exception;
        });
    }

    /**
     * @throws ReconciliationRefused
     * @throws ApprovalRefused
     */
    public function decide(User $decider, ReconciliationException $exception, bool $approve, ?string $note = null): ReconciliationException
    {
        $this->assertCan($decider, Permission::ReconciliationDecide);

        return DB::transaction(function () use ($decider, $exception, $approve, $note): ReconciliationException {
            $exception = $this->lock($exception);
            $this->assertEditable($exception);

            if ($exception->status !== ExceptionStatus::Proposed || $exception->proposed_by === null || $exception->resolution === null) {
                throw new ReconciliationRefused('There is no proposal waiting for a decision on this case.');
            }

            $this->guard->assertDifferentPeople($exception->proposed_by, $decider->getKey(), 'proposal');

            if (! $approve && blank($note)) {
                throw new ReconciliationRefused('Say why you are turning it down.');
            }

            $kind = $exception->resolution;
            $proposer = User::query()->findOrFail($exception->proposed_by);

            if (! $approve) {
                $exception->forceFill([
                    'status' => ExceptionStatus::Open, 'decided_by' => $decider->getKey(), 'decided_at' => now(), 'decision_note' => mb_substr((string) $note, 0, 500),
                    'resolution' => null, 'proposal' => null, 'proposal_reason' => null, 'proposed_by' => null, 'proposed_at' => null,
                ])->save();

                $this->audit->record('reconciliation.exception.rejected', [
                    'subject' => $exception, 'actor' => $decider, 'reason' => $note, 'approval_status' => 'rejected',
                    'before' => ['status' => ExceptionStatus::Proposed->value, 'resolution' => $kind->value], 'after' => ['status' => ExceptionStatus::Open->value],
                ]);

                return $exception;
            }

            $changed = $this->carryOut($decider, $proposer, $exception, $kind);

            $exception->forceFill([
                'status' => ExceptionStatus::Resolved, 'decided_by' => $decider->getKey(), 'decided_at' => now(), 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null,
                'register_changed' => $changed,
            ])->save();

            $this->audit->record('reconciliation.exception.approved', [
                'subject' => $exception, 'actor' => $decider, 'reason' => $note ?: $exception->proposal_reason, 'approval_status' => 'approved',
                'before' => ['status' => ExceptionStatus::Proposed->value], 'after' => ['status' => ExceptionStatus::Resolved->value, 'resolution' => $kind->value, 'register_changed' => $changed],
            ]);

            return $exception;
        });
    }

    /**
     * The same step for many cases: each is checked on its own and a case that is refused does not stop the rest.
     *
     * @param  list<int>  $ids
     * @return array{done: int, failed: array<string, string>} the references that were refused, with why
     */
    public function bulk(array $ids, callable $step): array
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, self::MAX_BULK);
        $done = 0;
        $failed = [];

        foreach (ReconciliationException::query()->whereIn('id', $ids)->orderBy('number')->get() as $exception) {
            try {
                $step($exception);
                $done++;
            } catch (ReconciliationRefused|ApprovalRefused $e) {
                $failed[$exception->reference()] = $e->getMessage();
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    /**
     * What carrying the proposal out would do, worked out when it is proposed (so the person deciding sees it) and again when it is decided.
     *
     * @return array<string, mixed>
     *
     * @throws ReconciliationRefused
     */
    private function build(ReconciliationException $exception, ResolutionKind $kind): array
    {
        switch ($kind) {
            case ResolutionKind::FlagFinance:
            case ResolutionKind::AcceptVariance:
                return [];

            case ResolutionKind::UpdateRegister:
                return ['fields' => $this->fieldsFor($exception)];

            case ResolutionKind::WriteOff:
                $asset = $this->assetOf($exception);
                $path = $this->pathToDisposed($asset);

                return ['path' => array_map(fn (AssetLifecycle $s) => $s->value, $path), 'from' => $asset->lifecycle->value];

            case ResolutionKind::NewAsset:
                return ['input' => $this->newAssetInput($exception)];

            case ResolutionKind::LinkMatch:
                if ($exception->class !== ReconClass::PossibleMatch || $exception->asset_id === null) {
                    throw new ReconciliationRefused('Only a possible match can be linked.');
                }

                return ['finance_number' => $exception->asset_number, 'asset_id' => $exception->asset_id];
        }
    }

    /** @return array<string, mixed> */
    private function fieldsFor(ReconciliationException $exception): array
    {
        $asset = $this->assetOf($exception);

        return match ($exception->class) {
            ReconClass::CostDifference => ['acquisition_cost_cents' => (int) $exception->finance_cents],
            ReconClass::ValueDifference => ['current_value_cents' => (int) $exception->finance_cents],
            ReconClass::DescriptionDifference => ['description' => mb_substr((string) ($exception->detail['finance'] ?? ''), 0, 255)],
            ReconClass::DateDifference => ['acquisition_date' => (string) ($exception->detail['finance'] ?? '')],
            ReconClass::CostCentreDifference => ['cost_centre_id' => $this->costCentreId((string) ($exception->detail['finance'] ?? ''), $asset)],
            default => throw new ReconciliationRefused('The register cannot be updated from this kind of case.'),
        };
    }

    private function costCentreId(string $code, Asset $asset): int
    {
        $found = CostCentre::query()->whereRaw('lower(code) = ?', [mb_strtolower(trim($code))])->whereNull('archived_at')->value('id');

        if ($found === null) {
            throw new ReconciliationRefused("Finance's cost centre \"{$code}\" does not exist here. Add it under Structure, or flag the finance record instead.");
        }

        return (int) $found;
    }

    private function assetOf(ReconciliationException $exception): Asset
    {
        $asset = $exception->asset_id !== null ? Asset::query()->whereKey($exception->asset_id)->first() : null;

        if ($asset === null) {
            throw new ReconciliationRefused('This case has no asset in the register to change.');
        }

        return $asset;
    }

    /** @return list<AssetLifecycle> the steps from where the asset is to Disposed */
    private function pathToDisposed(Asset $asset): array
    {
        if ($asset->isArchived() || $asset->pending_approval) {
            throw new ReconciliationRefused('The asset is archived or not yet approved, so it cannot be written off.');
        }

        if (MovementItem::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists() || Disposal::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists()) {
            throw new ReconciliationRefused('The asset is in a movement or a disposal that has not finished. Finish or cancel that first, then write it off.');
        }

        if ($asset->lifecycle->canMoveTo(AssetLifecycle::Disposed)) {
            return [AssetLifecycle::Disposed];
        }

        if ($asset->lifecycle->canMoveTo(AssetLifecycle::Retired)) {
            return [AssetLifecycle::Retired, AssetLifecycle::Disposed];
        }

        throw new ReconciliationRefused("The asset is {$asset->lifecycle->label()} and cannot be retired from there. Move it on first, or choose another way to close this case.");
    }

    /** @return array<string, mixed> */
    private function newAssetInput(ReconciliationException $exception): array
    {
        $line = $exception->financial_line_id !== null ? FinancialRegisterLine::query()->find($exception->financial_line_id) : null;

        if ($line === null || ! in_array($exception->class, [ReconClass::MissingInRegister], true)) {
            throw new ReconciliationRefused('Only an asset the financial register has and the register lacks can be registered from here.');
        }

        if (Asset::query()->whereRaw('lower(asset_number) = ?', [Normaliser::key($line->asset_number)])->exists()) {
            throw new ReconciliationRefused("The register already has an asset numbered {$line->asset_number}.");
        }

        $costCentre = $line->cost_centre_code !== null ? CostCentre::query()->whereRaw('lower(code) = ?', [mb_strtolower($line->cost_centre_code)])->whereNull('archived_at')->value('id') : null;

        return array_filter([
            'asset_number' => $line->asset_number, 'description' => $line->description ?: 'Asset '.$line->asset_number, 'acquisition_date' => $line->acquisition_date?->toDateString(),
            'acquisition_cost_cents' => $line->cost_cents, 'current_value_cents' => $line->carrying_value_cents, 'gl_account' => $line->gl_account, 'cost_centre_id' => $costCentre,
            'lifecycle' => AssetLifecycle::InService->value,
        ], fn ($v) => $v !== null);
    }

    /** Do what the proposal says. Returns whether the register changed. */
    private function carryOut(User $decider, User $proposer, ReconciliationException $exception, ResolutionKind $kind): bool
    {
        $source = 'reconciliation:'.$exception->run_id;
        $reason = $exception->reference().': '.$exception->proposal_reason;

        switch ($kind) {
            case ResolutionKind::FlagFinance:
            case ResolutionKind::AcceptVariance:
                return false;

            case ResolutionKind::UpdateRegister:
                $asset = Asset::query()->whereKey($exception->asset_id)->lockForUpdate()->first() ?? throw new ReconciliationRefused('The asset is gone.');
                $this->assertUnchanged($exception, $asset);
                $fields = $this->fieldsFor($exception);

                try {
                    $applied = $this->changes->updateApproved($decider, $asset, $fields, $source, $reason);
                } catch (ValidationException $e) {
                    throw new ReconciliationRefused(collect($e->errors())->flatten()->first() ?? 'The register would not accept the change.');
                }

                return $applied !== [];

            case ResolutionKind::WriteOff:
                $asset = Asset::query()->whereKey($exception->asset_id)->lockForUpdate()->first() ?? throw new ReconciliationRefused('The asset is gone.');

                foreach ($this->pathToDisposed($asset) as $step) {
                    $asset->refresh();
                    $this->changes->apply($asset, ['lifecycle' => $step], $proposer, $source, $reason, 'approved', null, 'asset.reconciliation_write_off', $decider);
                }

                // P5: the write-off is a disposal of the register too, and it points back at this case.
                app(Disposals::class)->recordCompleted($asset, $proposer, $decider, DisposalMethod::WriteOff, $reason, $source, (int) $exception->getKey());

                return true;

            case ResolutionKind::NewAsset:
                $this->changes->createApproved($decider, $this->newAssetInput($exception), $source, $reason);

                return true;

            case ResolutionKind::LinkMatch:
                $key = Normaliser::key($exception->asset_number);
                $existing = MatchLink::query()->where('finance_number_key', $key)->first();

                if ($existing !== null && $existing->asset_id !== $exception->asset_id) {
                    throw new ReconciliationRefused('That finance number is already linked to a different asset.');
                }

                MatchLink::query()->updateOrCreate(['finance_number_key' => $key], ['asset_id' => $exception->asset_id, 'confirmed_by' => $decider->getKey(), 'exception_id' => $exception->getKey()]);

                return false;
        }
    }

    /** The register must still say what it said when the difference was found. */
    private function assertUnchanged(ReconciliationException $exception, Asset $asset): void
    {
        $now = match ($exception->class) {
            ReconClass::CostDifference => $asset->acquisition_cost_cents,
            ReconClass::ValueDifference => $asset->current_value_cents,
            default => null,
        };

        if ($now !== null && $exception->register_cents !== null && $now !== $exception->register_cents) {
            throw new ReconciliationRefused('The register has changed since this difference was found, so it cannot be applied. Reject the proposal and run the reconciliation again.');
        }
    }

    private function lock(ReconciliationException $exception): ReconciliationException
    {
        return ReconciliationException::query()->whereKey($exception->getKey())->lockForUpdate()->with('run')->firstOrFail();
    }

    private function assertEditable(ReconciliationException $exception): void
    {
        if ($exception->run->isSignedOff()) {
            throw new ReconciliationRefused('This run has been signed off, so nothing in it can change.');
        }

        if ($exception->status === ExceptionStatus::Superseded) {
            throw new ReconciliationRefused('A newer run replaced this case. Open the newer run.');
        }
    }

    /** @throws ApprovalRefused */
    private function assertCan(User $user, Permission $permission): void
    {
        if (! $this->access->canAcrossOrganisation($user, $permission)) {
            throw new ApprovalRefused('You do not have the right to do this.');
        }
    }

    private function date(string $value): string
    {
        try {
            $date = Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            throw new ReconciliationRefused('That is not a date.');
        }

        if ($date->lt(now()->startOfDay())) {
            throw new ReconciliationRefused('The due date cannot be in the past.');
        }

        return $date->toDateString();
    }
}
