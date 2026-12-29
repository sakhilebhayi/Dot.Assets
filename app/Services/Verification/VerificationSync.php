<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\Permission;
use App\Enums\VerificationOutcome;
use App\Models\Asset;
use App\Models\Custodian;
use App\Models\Location;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Takes scan results from a device, online or replayed after being offline, and makes records of them. Each item stands alone: its own transaction, its own
 * verdict, so one bad item never costs the others. The device's `key` is the idempotency key (a replay answers "duplicate" and changes nothing); the server
 * looks the asset up itself from the code and never trusts the device's idea of it; and the register is never changed here: whatever disagrees with it becomes a
 * discrepancy for a different person to decide.
 */
class VerificationSync
{
    public const MAX_ITEMS = 200;

    public function __construct(private readonly AuditLog $audit, private readonly AccessResolver $access, private readonly ProjectScope $scope) {}

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>> one verdict per item, in the same order
     */
    public function submit(User $user, string $device, array $items): array
    {
        $results = [];

        foreach (array_slice($items, 0, self::MAX_ITEMS) as $item) {
            $results[] = $this->one($user, $device, $item);
        }

        return $results;
    }

    /** Not more than a day ahead of the server (clock drift on a phone) and not more than two years behind it. */
    private function plausibleTime(mixed $value): bool
    {
        try {
            $when = Carbon::parse((string) $value);
        } catch (Throwable) {
            return false;
        }

        return $when->lessThanOrEqualTo(now()->addDay()) && $when->greaterThanOrEqualTo(now()->subYears(2));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function one(User $user, string $device, array $item): array
    {
        $key = is_string($item['key'] ?? null) ? $item['key'] : '';

        // A device sends whatever it was handed. A NUL or another control character in a code or a note is never part of one, and a scan dated in the future (a device with a
        // wrong clock) or years in the past would sit in the count as evidence it is not, so the text is cleaned and the time must be plausible (round 4).
        foreach (['code', 'notes'] as $text) {
            if (is_string($item[$text] ?? null)) {
                $item[$text] = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $item[$text]);
            }
        }

        $validator = Validator::make($item, [
            'key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'project_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:120'],
            'outcome' => ['required', 'in:present,not_found,unregistered'],
            'location_id' => ['nullable', 'integer'],
            'condition' => ['nullable', 'string', 'max:20'],
            'custodian_confirmed' => ['nullable', 'boolean'],
            'custodian_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'verified_at' => ['required', 'date', fn ($a, $v, $fail) => $this->plausibleTime($v) || $fail('The time of the scan is not plausible. Check the clock on the device.')],
            'baseline' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->verdict($key, 'rejected', 'invalid', 'The scan is incomplete: '.$validator->errors()->first(), $item);
        }

        $existing = VerificationRecord::query()->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            return $this->verdict($key, 'duplicate', null, 'Already received.', $item, $existing);
        }

        $project = VerificationProject::query()->find((int) $item['project_id']);

        if ($project === null) {
            return $this->verdict($key, 'rejected', 'unknown_project', 'That project does not exist here.', $item);
        }

        if (! $this->access->can($user, Permission::VerificationPerform) || ! $project->verifiers()->where('users.id', $user->getKey())->exists()) {
            return $this->verdict($key, 'rejected', 'not_assigned', 'You are not a verifier on this project.', $item);
        }

        if (! $project->isActive()) {
            return $this->verdict($key, 'rejected', 'project_not_running', $project->status->value === 'closed' ? 'The project has closed, so this scan could not be counted. Keep the details and tell the supervisor.' : 'The project has not started.', $item);
        }

        try {
            return DB::transaction(function () use ($user, $device, $project, $item, $key): array {
                if (! $project->refresh()->isActive()) {
                    throw new InvalidScan('project_not_running', 'The project closed at the same moment, so this scan could not be counted. Keep the details and tell the supervisor.');
                }

                return $this->record($user, $device, $project, $item, $key);
            });
        } catch (UniqueConstraintViolationException) {
            // Two deliveries of the same key raced: the unique index let one through, so this one is the replay.
            $existing = VerificationRecord::query()->where('idempotency_key', $key)->first();

            return $this->verdict($key, 'duplicate', null, 'Already received.', $item, $existing);
        } catch (InvalidScan $e) {
            return $this->verdict($key, 'rejected', $e->reason, $e->getMessage(), $item);
        } catch (Throwable $e) {
            report($e);

            return $this->verdict($key, 'rejected', 'server_error', 'The server could not store this scan. It is kept on your device; try again.', $item);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function record(User $user, string $device, VerificationProject $project, array $item, string $key): array
    {
        $code = trim((string) $item['code']);
        $assets = $this->lookup($code);

        if ($assets->count() > 1) {
            throw new InvalidScan('ambiguous_code', "The code {$code} belongs to more than one asset. Check the labels; nothing was recorded.");
        }

        $asset = $assets->first();
        $outcome = VerificationOutcome::from((string) $item['outcome']);

        // The server is the authority on what a code is. A code the register does not know is "found, not in the register" whatever the device thought;
        // a code the device did not know but the register does (an asset outside the downloaded list) is checked as a present asset.
        if ($asset === null) {
            if ($outcome === VerificationOutcome::NotFound) {
                throw new InvalidScan('unknown_asset', "No asset has the code {$code}, so it cannot be reported as not found.");
            }

            $outcome = VerificationOutcome::Unregistered;
        } elseif ($outcome === VerificationOutcome::Unregistered) {
            $outcome = VerificationOutcome::Present;
        }

        $locationId = $this->reference(Location::class, $item['location_id'] ?? null, 'location');
        $custodianId = $this->reference(Custodian::class, $item['custodian_id'] ?? null, 'responsible person');
        $condition = isset($item['condition']) && $item['condition'] !== '' ? AssetCondition::tryFrom((string) $item['condition']) : null;

        if (isset($item['condition']) && $item['condition'] !== '' && $condition === null) {
            throw new InvalidScan('invalid', 'That condition is not one the register knows.');
        }

        $verifiedAt = Carbon::parse((string) $item['verified_at']);
        $verifiedAt = $verifiedAt->isFuture() ? now() : $verifiedAt;

        // The newest scan of an asset is the current one, by when it was made on the device, not by when it arrived: a scan replayed late from another
        // device must not push a newer result aside. The older record is kept either way.
        $isCurrent = true;

        if ($asset !== null) {
            $newer = DB::table('verification_records')->where('project_id', $project->getKey())->where('asset_id', $asset->getKey())->where('is_current', true)->where('verified_at', '>', $verifiedAt->utc()->format('Y-m-d H:i:s'))->exists();

            if ($newer) {
                $isCurrent = false;
            } else {
                DB::table('verification_records')->where('project_id', $project->getKey())->where('asset_id', $asset->getKey())->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
            }
        }

        $record = VerificationRecord::query()->create([
            'project_id' => $project->getKey(), 'asset_id' => $asset?->getKey(), 'scanned_code' => mb_substr($code, 0, 120), 'outcome' => $outcome, 'is_current' => $isCurrent,
            'location_id' => $locationId, 'observed_condition' => $condition, 'custodian_confirmed' => $item['custodian_confirmed'] ?? null, 'observed_custodian_id' => $custodianId,
            'notes' => isset($item['notes']) && trim((string) $item['notes']) !== '' ? trim((string) $item['notes']) : null, 'verified_by' => $user->getKey(),
            'verified_at' => $verifiedAt, 'received_at' => now(), 'device_id' => mb_substr($device, 0, 64), 'idempotency_key' => $key,
            'expected' => $asset === null ? null : $this->snapshot($asset),
        ]);

        // P5: the asset page and the stale-verification check read a column. It follows the newest present scan, by when the scan was made.
        if ($asset !== null && $outcome === VerificationOutcome::Present) {
            Asset::query()->whereKey($asset->getKey())->toBase()->where(fn ($q) => $q->whereNull('last_verified_at')->orWhere('last_verified_at', '<', $verifiedAt->utc()->format('Y-m-d H:i:s')))
                ->update(['last_verified_at' => $verifiedAt->utc()->format('Y-m-d H:i:s')]);
        }

        $types = $this->discrepancies($project, $record, $asset, $item);

        foreach ($types as $type => $detail) {
            VerificationDiscrepancy::query()->create([
                'project_id' => $project->getKey(), 'record_id' => $record->getKey(), 'asset_id' => $asset?->getKey(), 'type' => $type, 'detail' => $detail, 'status' => DiscrepancyStatus::Open,
            ]);
        }

        $this->audit->record('verification.record.recorded', [
            'subject' => $record, 'actor' => $user, 'source' => 'device:'.mb_substr($device, 0, 40),
            'after' => ['project_id' => $project->getKey(), 'asset_id' => $asset?->getKey(), 'code' => $record->scanned_code, 'outcome' => $outcome->value, 'discrepancies' => array_keys($types)],
        ]);

        return $this->verdict($key, 'recorded', null, 'Recorded.', $item, $record, array_keys($types), $asset);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, array<string, mixed>> discrepancy type => detail
     */
    private function discrepancies(VerificationProject $project, VerificationRecord $record, ?Asset $asset, array $item): array
    {
        $found = [];

        if ($record->outcome === VerificationOutcome::Unregistered) {
            return [DiscrepancyType::Unregistered->value => ['code' => $record->scanned_code, 'location_id' => $record->location_id]];
        }

        if ($asset === null) {
            return [];
        }

        if ($record->outcome === VerificationOutcome::NotFound) {
            return [DiscrepancyType::NotFound->value => ['expected_location_id' => $asset->location_id]];
        }

        if (! $this->scope->contains($project, $asset)) {
            $found[DiscrepancyType::OutsideScope->value] = ['department_id' => $asset->department_id, 'cost_centre_id' => $asset->cost_centre_id, 'location_id' => $asset->location_id];
        }

        if ($asset->archived_at !== null || in_array($asset->lifecycle, [AssetLifecycle::Retired, AssetLifecycle::Disposed], true)) {
            $found[DiscrepancyType::InactiveAssetFound->value] = ['lifecycle' => $asset->lifecycle->value, 'archived' => $asset->archived_at !== null];
        }

        if ($record->location_id !== null && $record->location_id !== $asset->location_id) {
            $found[DiscrepancyType::LocationMismatch->value] = ['registered_location_id' => $asset->location_id, 'found_location_id' => $record->location_id];
        }

        if ($record->observed_condition !== null && $record->observed_condition !== $asset->condition) {
            $found[DiscrepancyType::ConditionChange->value] = ['registered' => $asset->condition->value, 'found' => $record->observed_condition->value];
        }

        if ($record->custodian_confirmed === false) {
            $found[DiscrepancyType::CustodianMismatch->value] = ['registered_custodian_id' => $asset->custodian_id, 'found_custodian_id' => $record->observed_custodian_id];
        }

        $baseline = is_array($item['baseline'] ?? null) ? $item['baseline'] : null;

        if ($baseline !== null) {
            $then = ['location_id' => $baseline['location_id'] ?? null, 'custodian_id' => $baseline['custodian_id'] ?? null, 'condition' => $baseline['condition'] ?? null];
            $now = ['location_id' => $asset->location_id, 'custodian_id' => $asset->custodian_id, 'condition' => $asset->condition->value];

            if ($this->normal($then) !== $this->normal($now)) {
                $found[DiscrepancyType::ChangedSinceDownload->value] = ['downloaded' => $then, 'now' => $now];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|null>
     */
    private function normal(array $values): array
    {
        return array_map(fn ($v) => $v === null || $v === '' ? null : (string) $v, $values);
    }

    /** @return Collection<int, Asset> */
    private function lookup(string $code): Collection
    {
        $lower = mb_strtolower($code);

        return Asset::query()
            ->where(fn ($q) => $q->whereRaw('lower(asset_number) = ?', [$lower])->orWhereRaw('lower(barcode) = ?', [$lower])->orWhereRaw('lower(rfid_tag) = ?', [$lower]))
            ->limit(3)->get();
    }

    /**
     * @param  class-string<Location|Custodian>  $model
     */
    private function reference(string $model, mixed $id, string $what): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        $found = $model::query()->whereKey((int) $id)->value('id');

        if ($found === null) {
            throw new InvalidScan('invalid', "The {$what} chosen does not exist here.");
        }

        return (int) $found;
    }

    /** @return array<string, mixed> */
    private function snapshot(Asset $asset): array
    {
        return [
            'location_id' => $asset->location_id, 'custodian_id' => $asset->custodian_id, 'condition' => $asset->condition->value, 'department_id' => $asset->department_id,
            'cost_centre_id' => $asset->cost_centre_id, 'lifecycle' => $asset->lifecycle->value, 'updated_at' => $asset->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $discrepancies
     * @return array<string, mixed>
     */
    private function verdict(string $key, string $status, ?string $error, string $message, array $item, ?VerificationRecord $record = null, array $discrepancies = [], ?Asset $asset = null): array
    {
        $asset ??= $record?->asset_id !== null ? Asset::query()->find($record->asset_id) : null;

        return [
            'key' => $key, 'status' => $status, 'error' => $error, 'message' => $message, 'code' => is_string($item['code'] ?? null) ? $item['code'] : null,
            'record_id' => $record?->getKey(), 'outcome' => $record?->outcome->value, 'discrepancies' => $discrepancies ?: ($record !== null ? $record->discrepancies()->pluck('type')->map(fn ($t) => $t->value)->all() : []),
            'asset' => $asset === null ? null : ['id' => $asset->getKey(), 'number' => $asset->asset_number, 'description' => $asset->description],
        ];
    }
}
