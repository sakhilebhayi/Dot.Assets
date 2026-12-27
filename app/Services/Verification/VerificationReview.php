<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\AssetStatus;
use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationRecord;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetChanges;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A supervisor decides each discrepancy. Accept: what the verifier found is true; where it concerns the location, condition or responsible person (or an
 * asset nobody can find) the register is changed to say so, through AssetChanges, with this decision standing as the second person's approval. Resolve: it is
 * explained or dismissed and the register stays as it is. Never the verifier's own find (ApprovalGuard), and never over a register that has moved on since.
 */
class VerificationReview
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly ApprovalGuard $guard,
        private readonly AccessResolver $access,
        private readonly AssetChanges $changes,
    ) {}

    /**
     * @throws ApprovalRefused
     * @throws VerificationRefused
     */
    public function decide(User $decider, VerificationDiscrepancy $discrepancy, bool $accept, ?string $note = null): VerificationDiscrepancy
    {
        return DB::transaction(function () use ($decider, $discrepancy, $accept, $note): VerificationDiscrepancy {
            $discrepancy = VerificationDiscrepancy::query()->whereKey($discrepancy->getKey())->lockForUpdate()->firstOrFail();

            if ($discrepancy->status !== DiscrepancyStatus::Open) {
                throw new VerificationRefused('This discrepancy has already been decided.');
            }

            $project = $discrepancy->project;

            if ($project->isReviewed()) {
                throw new VerificationRefused('The results of this project are approved, so nothing in them can change.');
            }

            if (! $accept && blank($note)) {
                throw new VerificationRefused('Say why you are resolving it without changing the register.');
            }

            /** @var VerificationRecord|null $record */
            $record = $discrepancy->record;
            $this->guard->assertDifferentPeople($record !== null ? $record->verified_by : (int) $project->closed_by, $decider->getKey(), 'verification finding');

            $asset = $discrepancy->asset_id !== null ? Asset::query()->whereKey($discrepancy->asset_id)->lockForUpdate()->first() : null;

            if ($asset !== null && ! $this->access->canOn($decider, Permission::VerificationReview, $asset)) {
                throw new ApprovalRefused('You do not have the right to decide findings for this asset.');
            }

            $changed = [];

            if ($accept && $asset !== null) {
                $changed = $this->applyToRegister($decider, $discrepancy, $asset, $note);
            }

            $discrepancy->forceFill([
                'status' => $accept ? DiscrepancyStatus::Accepted : DiscrepancyStatus::Resolved, 'decided_by' => $decider->getKey(), 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'register_changed' => $changed !== [],
            ])->save();

            $this->audit->record($accept ? 'verification.discrepancy.accepted' : 'verification.discrepancy.resolved', [
                'subject' => $discrepancy, 'actor' => $decider, 'reason' => $note, 'approval_status' => $accept ? 'approved' : 'rejected',
                'before' => ['status' => DiscrepancyStatus::Open->value], 'after' => ['status' => $discrepancy->status->value, 'type' => $discrepancy->type->value, 'register_changed' => array_keys($changed)],
            ]);

            return $discrepancy;
        });
    }

    /**
     * @return array<string, mixed> the fields that changed (empty when accepting changes nothing in the register)
     */
    private function applyToRegister(User $decider, VerificationDiscrepancy $discrepancy, Asset $asset, ?string $note): array
    {
        $detail = $discrepancy->detail ?? [];
        $changes = [];

        switch ($discrepancy->type) {
            case DiscrepancyType::LocationMismatch:
                $this->assertUnchanged($asset->location_id, $detail['registered_location_id'] ?? null, 'location');
                $changes = ['location_id' => $detail['found_location_id'] ?? null];
                break;
            case DiscrepancyType::ConditionChange:
                $this->assertUnchanged($asset->condition->value, $detail['registered'] ?? null, 'condition');
                $changes = ['condition' => $detail['found'] ?? null];
                break;
            case DiscrepancyType::CustodianMismatch:
                $this->assertUnchanged($asset->custodian_id, $detail['registered_custodian_id'] ?? null, 'responsible person');

                if (($detail['found_custodian_id'] ?? null) === null) {
                    throw new VerificationRefused('The verifier did not say who has the asset, so the register cannot be updated. Resolve this finding and ask for it to be re-verified.');
                }

                $changes = ['custodian_id' => $detail['found_custodian_id']];
                break;
            case DiscrepancyType::NotFound:
            case DiscrepancyType::NotScanned:
                $changes = ['status' => AssetStatus::Missing->value];
                break;
            default:
                return [];
        }

        $source = 'verification:'.$discrepancy->project_id;
        $reason = 'Verification finding accepted'.($note !== null && $note !== '' ? ': '.$note : '.');

        try {
            $applied = $this->changes->updateApproved($decider, $asset, $changes, $source, $reason);
        } catch (ValidationException $e) {
            throw new VerificationRefused(collect($e->errors())->flatten()->first() ?? 'The register would not accept the change.');
        }

        return $applied === [] ? [] : $changes;
    }

    private function assertUnchanged(mixed $now, mixed $then, string $what): void
    {
        if ((string) ($now ?? '') !== (string) ($then ?? '')) {
            throw new VerificationRefused("The register's {$what} has changed since this was found, so it cannot be applied. Resolve the finding and verify again.");
        }
    }
}
