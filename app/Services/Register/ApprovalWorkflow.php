<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Enums\ApprovalKind;
use App\Enums\ApprovalStatus;
use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\User;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Disposal\Disposals;
use Illuminate\Support\Facades\DB;

/** Decides approval requests: the guard first (a different person, with the right), then either the change is applied or the request is closed unchanged. */
class ApprovalWorkflow
{
    public function __construct(private readonly ApprovalGuard $guard, private readonly AssetChanges $changes, private readonly AuditLog $audit, private readonly Disposals $disposals) {}

    /** @throws ApprovalRefused */
    public function decide(User $decider, ApprovalRequest $request, bool $approve, ?string $note = null, string $source = 'web'): ApprovalRequest
    {
        return DB::transaction(function () use ($decider, $request, $approve, $note, $source): ApprovalRequest {
            $request = ApprovalRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            $this->guard->ensureCanDecide($decider, $request);

            if (! $approve && blank($note)) {
                throw new ApprovalRefused('Say why you are rejecting it.');
            }

            $asset = Asset::query()->whereKey($request->asset_id)->lockForUpdate()->firstOrFail();
            $proposer = User::query()->findOrFail($request->proposed_by);
            $status = $approve ? ApprovalStatus::Approved : ApprovalStatus::Rejected;

            $request->forceFill(['status' => $status, 'decided_by' => $decider->getKey(), 'decided_at' => now(), 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null])->save();

            if ($approve) {
                $this->applyApproved($asset, $request, $proposer, $decider, $note, $source);
            } else {
                $this->applyRejected($asset, $request, $proposer, $decider, $note, $source);
            }

            return $request;
        });
    }

    private function applyApproved(Asset $asset, ApprovalRequest $request, User $proposer, User $decider, ?string $note, string $source): void
    {
        if ($request->kind === ApprovalKind::Creation) {
            $this->changes->apply($asset, ['pending_approval' => false], $proposer, $source, $note ?: $request->reason, ApprovalStatus::Approved->value, $request, 'asset.creation.approved', $decider);

            return;
        }

        /** @var array<string, mixed> $fields */
        $fields = $request->payload['fields'] ?? [];

        // Two requests on the same field can be decided in either order; the later decision must not silently overwrite a value somebody approved in between.
        $before = $request->payload['before'] ?? null;
        $moved = is_array($before) ? $this->changes->changedSince($asset, $before) : [];

        if ($moved !== []) {
            throw new ApprovalRefused('The asset\'s '.implode(', ', array_map(fn (string $f) => str_replace(['_cents', '_id', '_'], ['', '', ' '], $f), $moved)).' changed after this request was made, so approving it now would overwrite that change. Reject it and ask again from the current values.');
        }

        if (isset($fields['lifecycle'])) {
            $fields['lifecycle'] = AssetLifecycle::from((string) $fields['lifecycle']);

            if (! $asset->lifecycle->canMoveTo($fields['lifecycle'])) {
                throw new ApprovalRefused("The asset is now {$asset->lifecycle->label()}, so this move is no longer possible. Reject the request.");
            }
        }

        $this->changes->apply($asset, $fields, $proposer, $source, $request->reason, ApprovalStatus::Approved->value, $request, 'approval.approved', $decider);

        // However an asset reaches Disposed, the register of disposals says so (P5).
        if (($fields['lifecycle'] ?? null) === AssetLifecycle::Disposed) {
            $this->disposals->recordCompleted($asset, $proposer, $decider, $request->kind === ApprovalKind::WriteOff ? DisposalMethod::WriteOff : DisposalMethod::Other, $request->reason, $source);
        }
    }

    private function applyRejected(Asset $asset, ApprovalRequest $request, User $proposer, User $decider, ?string $note, string $source): void
    {
        if ($request->kind === ApprovalKind::Creation) {
            // A creation that is turned down is archived, not erased: the history of the attempt stays.
            $this->changes->apply($asset, ['archived_at' => now(), 'pending_approval' => false], $proposer, $source, $note, ApprovalStatus::Rejected->value, $request, 'asset.creation.rejected', $decider);

            return;
        }

        $this->audit->record('approval.rejected', [
            'subject' => $asset, 'actor' => $decider, 'source' => $source, 'reason' => $note, 'approval_status' => ApprovalStatus::Rejected->value,
            'before' => $request->payload['fields'] ?? [], 'after' => null,
        ]);
    }
}
