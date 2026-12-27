<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Enums\ApprovalKind;
use App\Enums\ApprovalStatus;
use App\Enums\AssetLifecycle;
use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\Disposal;
use App\Models\MovementItem;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ONE writer of the asset register. Every change to an asset goes through here, and every field that changes leaves a row in asset_changes (who,
 * what, previous, new, when, source, reason, approval) and one entry in the audit chain. Sensitive changes (spec section 6) do not apply: they become an
 * approval request that a second person decides (ApprovalWorkflow), and apply() runs only then.
 *
 *   creation                  a new asset exists but is "awaiting approval" until a second person approves it
 *   transfer                  department, cost centre or location
 *   reassignment              custodian
 *   value change              acquisition cost, current value, depreciation, GL account
 *   lifecycle                 retired and disposed (a write-off is a disposal marked as one)
 */
class AssetChanges
{
    /** field => the kind of approval it needs; any field not listed here applies at once. */
    public const SENSITIVE = [
        'department_id' => ApprovalKind::Transfer,
        'cost_centre_id' => ApprovalKind::Transfer,
        'location_id' => ApprovalKind::Transfer,
        'custodian_id' => ApprovalKind::Reassignment,
        'acquisition_cost_cents' => ApprovalKind::ValueChange,
        'current_value_cents' => ApprovalKind::ValueChange,
        'depreciation_method' => ApprovalKind::ValueChange,
        'useful_life_months' => ApprovalKind::ValueChange,
        'salvage_value_cents' => ApprovalKind::ValueChange,
        'gl_account' => ApprovalKind::ValueChange,
    ];

    /** Lifecycle states a new asset may enter the register in (it may already be in use). */
    public const ENTRY_STATES = [AssetLifecycle::Planned, AssetLifecycle::Procured, AssetLifecycle::Received, AssetLifecycle::Registered, AssetLifecycle::Tagged, AssetLifecycle::Assigned, AssetLifecycle::InService];

    public function __construct(private readonly AuditLog $audit) {}

    /** @param  array<string, mixed>  $input */
    public function create(User $actor, array $input, string $source = 'web'): Asset
    {
        return DB::transaction(function () use ($actor, $input, $source): Asset {
            $values = $this->pick($input);

            // EA round 2 F3: a role narrowed to a department or cost centre registers assets inside it only, never in someone else's.
            if (! app(AccessResolver::class)->canCreateIn($actor, Permission::AssetsCreate, isset($values['department_id']) ? (int) $values['department_id'] : null, isset($values['cost_centre_id']) ? (int) $values['cost_centre_id'] : null)) {
                throw ValidationException::withMessages(['department_id' => 'Your role covers only some departments or cost centres. Choose one of them for the new asset.']);
            }

            $values['asset_number'] = filled($values['asset_number'] ?? null) ? $values['asset_number'] : $this->nextNumber();
            $lifecycle = $input['lifecycle'] ?? AssetLifecycle::Planned;
            $lifecycle = $lifecycle instanceof AssetLifecycle ? $lifecycle : AssetLifecycle::from((string) $lifecycle);

            if (! in_array($lifecycle, self::ENTRY_STATES, true)) {
                throw ValidationException::withMessages(['lifecycle' => 'A new asset cannot enter the register as retired or disposed.']);
            }

            $asset = new Asset($values);
            $asset->lifecycle = $lifecycle;
            $asset->pending_approval = true;
            $asset->created_by = $actor->getKey();
            $asset->save();

            $request = ApprovalRequest::query()->create([
                'asset_id' => $asset->getKey(), 'kind' => ApprovalKind::Creation, 'payload' => [], 'reason' => 'New asset registered',
                'status' => ApprovalStatus::Pending, 'proposed_by' => $actor->getKey(),
            ]);

            $after = $this->snapshot($asset);
            $entry = $this->audit->record('asset.created', ['subject' => $asset, 'after' => $after, 'reason' => 'New asset registered', 'source' => $source, 'actor' => $actor, 'approval_status' => ApprovalStatus::Pending->value]);

            foreach ($after as $field => $value) {
                if ($value !== null && $value !== '') {
                    $this->row($asset, $actor, $field, null, $value, $source, 'New asset registered', ApprovalStatus::Pending->value, $request->getKey(), $entry);
                }
            }

            return $asset;
        });
    }

    /**
     * Apply what may apply now, and turn the rest into approval requests.
     *
     * @param  array<string, mixed>  $input
     * @return array{applied: list<string>, requests: Collection<int, ApprovalRequest>}
     */
    public function update(User $actor, Asset $asset, array $input, ?string $reason = null, string $source = 'web'): array
    {
        return DB::transaction(function () use ($actor, $asset, $input, $reason, $source): array {
            $asset = $this->locked($asset);
            $this->assertEditable($asset);

            $changes = $this->diff($asset, $this->pick($input));
            $direct = $asset->pending_approval ? $changes : array_diff_key($changes, self::SENSITIVE);
            $sensitive = $asset->pending_approval ? [] : array_intersect_key($changes, self::SENSITIVE);

            if ($sensitive !== [] && blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why: a change to the department, cost centre, location, custodian or a financial value has to be approved by someone else.']);
            }

            $applied = $direct === [] ? [] : $this->apply($asset, $direct, $actor, $source, $reason, null, null, 'asset.updated');

            $requests = new Collection;

            foreach ($this->groupByKind($sensitive) as $kind => $fields) {
                $request = ApprovalRequest::query()->create([
                    // `before` is what the asset held when the request was made: approving later checks that nobody has changed those fields since (round 4).
                    'asset_id' => $asset->getKey(), 'kind' => ApprovalKind::from($kind), 'payload' => ['fields' => $fields, 'before' => array_intersect_key($this->snapshot($asset), $fields)],
                    'reason' => (string) $reason, 'status' => ApprovalStatus::Pending, 'proposed_by' => $actor->getKey(),
                ]);

                $this->audit->record('approval.requested', [
                    'subject' => $asset, 'actor' => $actor, 'source' => $source, 'reason' => $reason, 'approval_status' => ApprovalStatus::Pending->value,
                    'before' => array_intersect_key($this->snapshot($asset), $fields), 'after' => $fields,
                ]);

                $requests->push($request);
            }

            return ['applied' => $applied, 'requests' => $requests];
        });
    }

    /**
     * A new asset that arrives through an import batch a second person has already approved: it is registered as approved (no per-asset request),
     * with one audit entry and one history row per field, tagged with the batch as its source. The caller owns the transaction (the batch's).
     *
     * @param  array<string, mixed>  $input
     */
    public function createApproved(User $actor, array $input, string $source, string $reason): Asset
    {
        $values = $this->pick($input);
        $lifecycle = $input['lifecycle'] ?? AssetLifecycle::Registered;
        $lifecycle = $lifecycle instanceof AssetLifecycle ? $lifecycle : AssetLifecycle::from((string) $lifecycle);

        if (! in_array($lifecycle, self::ENTRY_STATES, true)) {
            throw ValidationException::withMessages(['lifecycle' => 'A new asset cannot enter the register as retired or disposed.']);
        }

        $asset = new Asset($values);
        $asset->lifecycle = $lifecycle;
        $asset->pending_approval = false;
        $asset->created_by = $actor->getKey();
        $asset->save();

        $after = $this->snapshot($asset);
        $entry = $this->audit->record('asset.imported', ['subject' => $asset, 'after' => $after, 'reason' => $reason, 'source' => $source, 'actor' => $actor, 'approval_status' => ApprovalStatus::Approved->value]);

        $rows = [];

        foreach ($after as $field => $value) {
            if ($value !== null && $value !== '') {
                $rows[] = [
                    'organisation_id' => $asset->organisation_id, 'asset_id' => $asset->getKey(), 'user_id' => $actor->getKey(), 'field' => $field, 'previous_value' => null,
                    'new_value' => $value, 'source' => $source, 'reason' => mb_substr($reason, 0, 500), 'approval_status' => ApprovalStatus::Approved->value,
                    'approval_request_id' => null, 'audit_entry_id' => $entry, 'created_at' => now()->format('Y-m-d H:i:s.u'),
                ];
            }
        }

        DB::table('asset_changes')->insert($rows);

        return $asset;
    }

    /**
     * Changes to an existing asset that an approved import batch carries (sensitive fields included: the batch's approval stands for theirs).
     * Same trail as any change: a history row per field and one audit entry. The caller owns the transaction and has locked the asset.
     *
     * @param  array<string, mixed>  $changes  field => new value
     * @return list<string> the fields that changed
     */
    public function updateApproved(User $actor, Asset $asset, array $changes, string $source, string $reason): array
    {
        $this->assertEditable($asset);

        $changes = $this->diff($asset, $this->pick($changes));

        return $changes === [] ? [] : $this->apply($asset, $changes, $actor, $source, $reason, ApprovalStatus::Approved->value, null, 'asset.imported');
    }

    /**
     * Undo the creation of an asset by an import that is being rolled back. The history of an asset is never deleted, so the asset is archived and the
     * identifiers it held are released (its number is renamed, its barcode and RFID tag emptied), each as a recorded change, so the same file can be imported again.
     * The caller owns the transaction and has locked the asset.
     */
    public function withdrawImported(User $actor, Asset $asset, string $source, string $reason, int $batchId): void
    {
        $released = mb_substr('RB'.$batchId.'-'.$asset->getKey().'-'.$asset->asset_number, 0, 40);

        $this->apply($asset, array_filter([
            'asset_number' => $released, 'barcode' => null, 'rfid_tag' => null, 'archived_at' => now(),
        ], fn ($v, $k) => $k === 'asset_number' || $k === 'archived_at' || $asset->getAttribute($k) !== null, ARRAY_FILTER_USE_BOTH), $actor, $source, $reason, ApprovalStatus::Approved->value, null, 'asset.import_withdrawn');
    }

    /** Move through the lifecycle. Retired and disposed wait for a second person. Returns the request when there is one. */
    public function transition(User $actor, Asset $asset, AssetLifecycle $to, string $reason, bool $writeOff = false, string $source = 'web'): ?ApprovalRequest
    {
        return DB::transaction(function () use ($actor, $asset, $to, $reason, $writeOff, $source): ?ApprovalRequest {
            $asset = $this->locked($asset);

            if ($asset->isArchived()) {
                throw ValidationException::withMessages(['lifecycle' => 'An archived asset cannot move through its lifecycle.']);
            }

            if ($asset->pending_approval) {
                throw ValidationException::withMessages(['lifecycle' => 'This asset has not been approved yet.']);
            }

            if (! $asset->lifecycle->canMoveTo($to)) {
                throw ValidationException::withMessages(['lifecycle' => "{$asset->lifecycle->label()} cannot move to {$to->label()}."]);
            }

            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why the asset is moving.']);
            }

            if ($to->needsApproval() && (MovementItem::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists() || Disposal::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists())) {
                throw ValidationException::withMessages(['lifecycle' => 'The asset is in a movement or a disposal that has not finished. Finish or cancel that first.']);
            }

            if ($writeOff && $to !== AssetLifecycle::Disposed) {
                throw ValidationException::withMessages(['write_off' => 'Only a disposal can be a write-off.']);
            }

            if (! $to->needsApproval()) {
                $this->apply($asset, ['lifecycle' => $to], $actor, $source, $reason, null, null, 'asset.lifecycle');

                return null;
            }

            $kind = $writeOff ? ApprovalKind::WriteOff : ApprovalKind::Transition;
            $request = ApprovalRequest::query()->create([
                'asset_id' => $asset->getKey(), 'kind' => $kind, 'payload' => ['fields' => ['lifecycle' => $to->value], 'before' => ['lifecycle' => $asset->lifecycle->value]],
                'reason' => $reason, 'status' => ApprovalStatus::Pending, 'proposed_by' => $actor->getKey(),
            ]);

            $this->audit->record('approval.requested', [
                'subject' => $asset, 'actor' => $actor, 'source' => $source, 'reason' => $reason, 'approval_status' => ApprovalStatus::Pending->value,
                'before' => ['lifecycle' => $asset->lifecycle->value], 'after' => ['lifecycle' => $to->value],
            ]);

            return $request;
        });
    }

    public function archive(User $actor, Asset $asset, string $reason, string $source = 'web'): void
    {
        DB::transaction(function () use ($actor, $asset, $reason, $source): void {
            $asset = $this->locked($asset);

            if ($asset->isArchived()) {
                return;
            }

            if (! in_array($asset->lifecycle, [AssetLifecycle::Planned, AssetLifecycle::Disposed], true) && ! $asset->pending_approval) {
                throw ValidationException::withMessages(['archive' => 'Only an asset that is planned or disposed can be archived. Retire and dispose of it first.']);
            }

            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why the asset is being archived.']);
            }

            $this->apply($asset, ['archived_at' => now()], $actor, $source, $reason, null, null, 'asset.archived');
        });
    }

    public function restore(User $actor, Asset $asset, string $reason, string $source = 'web'): void
    {
        DB::transaction(function () use ($actor, $asset, $reason, $source): void {
            $asset = $this->locked($asset);

            if (! $asset->isArchived()) {
                return;
            }

            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why the asset is being restored.']);
            }

            $this->apply($asset, ['archived_at' => null], $actor, $source, $reason, null, null, 'asset.restored');
        });
    }

    /**
     * Apply a set of field changes that has been allowed: write them, leave a history row per field and one audit entry. Used for direct changes and, by
     * ApprovalWorkflow, for approved requests (then $approvalStatus and $request say so, and $actor is the person who proposed it).
     *
     * @param  array<string, mixed>  $changes  field => new value
     * @return list<string> the fields that changed
     */
    public function apply(Asset $asset, array $changes, User $actor, string $source, ?string $reason, ?string $approvalStatus, ?ApprovalRequest $request, string $auditAction, ?User $auditActor = null): array
    {
        $before = [];
        $after = [];

        foreach ($changes as $field => $value) {
            $before[$field] = $this->format($asset->getAttribute($field));
            $asset->setAttribute($field, $value);
            $after[$field] = $this->format($asset->getAttribute($field));
        }

        if (array_key_exists('location_id', $changes)) {
            $asset->previous_location_id = $before['location_id'] !== null ? (int) $before['location_id'] : $asset->previous_location_id;
        }

        if (array_key_exists('custodian_id', $changes)) {
            $asset->previous_custodian_id = $before['custodian_id'] !== null ? (int) $before['custodian_id'] : $asset->previous_custodian_id;
        }

        $asset->save();

        $entry = $this->audit->record($auditAction, [
            'subject' => $asset, 'actor' => $auditActor ?? $actor, 'before' => $before, 'after' => $after, 'reason' => $reason, 'source' => $source, 'approval_status' => $approvalStatus,
        ]);

        foreach ($after as $field => $value) {
            $this->row($asset, $actor, $field, $before[$field], $value, $source, $reason, $approvalStatus, $request?->getKey(), $entry);
        }

        return array_keys($after);
    }

    private function row(Asset $asset, User $actor, string $field, ?string $previous, ?string $new, string $source, ?string $reason, ?string $approvalStatus, ?int $requestId, int $entry): void
    {
        AssetChange::query()->create([
            'asset_id' => $asset->getKey(), 'user_id' => $actor->getKey(), 'field' => $field, 'previous_value' => $previous, 'new_value' => $new,
            'source' => $source, 'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'approval_status' => $approvalStatus,
            'approval_request_id' => $requestId, 'audit_entry_id' => $entry,
        ]);
    }

    private function locked(Asset $asset): Asset
    {
        return Asset::query()->whereKey($asset->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertEditable(Asset $asset): void
    {
        if ($asset->isArchived() || $asset->lifecycle->isFinal()) {
            throw ValidationException::withMessages(['asset' => 'This asset is archived or disposed and can no longer be edited.']);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function pick(array $input): array
    {
        return array_intersect_key($input, array_flip(Asset::FIELDS));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed> only the fields whose value actually differs
     */
    private function diff(Asset $asset, array $values): array
    {
        $out = [];

        foreach ($values as $field => $value) {
            $value = $value === '' ? null : $value;

            if ($this->format($asset->getAttribute($field)) !== $this->format($value)) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, array<string, mixed>> approval kind => its fields
     */
    private function groupByKind(array $fields): array
    {
        $groups = [];

        foreach ($fields as $field => $value) {
            $groups[self::SENSITIVE[$field]->value][$field] = $this->format($value);
        }

        return $groups;
    }

    /**
     * The fields of a pending request whose value on the asset is no longer what it was when the request was made.
     *
     * @param  array<string, string|null>  $before
     * @return list<string>
     */
    public function changedSince(Asset $asset, array $before): array
    {
        $now = $this->snapshot($asset);

        return array_values(array_filter(array_keys($before), fn (string $field) => ($now[$field] ?? null) !== $before[$field]));
    }

    /** @return array<string, string|null> */
    private function snapshot(Asset $asset): array
    {
        $out = [];

        foreach (array_merge(Asset::FIELDS, ['lifecycle']) as $field) {
            $out[$field] = $this->format($asset->getAttribute($field));
        }

        return $out;
    }

    private function format(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    private function nextNumber(): string
    {
        $next = Asset::query()->count() + 1;

        while (Asset::query()->where('asset_number', sprintf('A-%06d', $next))->exists()) {
            $next++;
        }

        return sprintf('A-%06d', $next);
    }
}
