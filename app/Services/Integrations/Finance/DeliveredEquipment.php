<?php

declare(strict_types=1);

namespace App\Services\Integrations\Finance;

use App\Enums\ApprovalKind;
use App\Enums\ApprovalStatus;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\AssetSource;
use App\Models\User;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Equipment that arrived on a purchase order in Dot.Finance, registered here. Dot.Finance is asked in the person's own name, so they get only what they could
 * read there; nothing is written there. The asset is made by AssetChanges like any other, so a second person approves it. Off unless
 * ASSETS_FROM_FINANCE_ENABLED and Dot Connect are on.
 */
class DeliveredEquipment
{
    public const PLATFORM = 'finance';

    public function __construct(private readonly AssetChanges $changes) {}

    public static function enabled(): bool
    {
        return (bool) config('assets.from_finance.enabled') && Connect::enabled();
    }

    /**
     * @return array{uuid: string, description: string, delivered: int, delivered_on: string|null, supplier: string|null, order_number: string|null, currency: string, unit_price_cents: int, price_includes_vat: bool}
     *
     * @throws FinanceRefused
     */
    public function find(User $user, string $uuid): array
    {
        $team = CurrentOrganisation::forUser($user);

        if ($team === null || blank($team->getAttribute('infodot_team_uuid')) || blank($user->infodot_user_uuid)) {
            throw new FinanceRefused('This company is not linked to its InfoDot company here yet. Open Dot.Assets from InfoDot once, then try again.');
        }

        try {
            $answer = Connect::call(self::PLATFORM, ['records.read'], (string) $user->infodot_user_uuid, (string) $team->getAttribute('infodot_team_uuid'))->get('/equipment/'.rawurlencode($uuid));
        } catch (ConnectUnavailable|ConnectionException $e) {
            Log::notice('Dot.Finance could not be asked for delivered equipment.', ['reason' => $e instanceof ConnectUnavailable ? $e->reason : 'unreachable']);

            throw new FinanceRefused('Dot.Finance could not be reached. Try again in a moment, or register the asset by hand.');
        }

        $found = (array) $answer->json('equipment');

        if ($answer->status() === 404 || $answer->status() === 403) {
            throw new FinanceRefused('Dot.Finance has no delivered equipment for this link that you can see as '.$team->name.'. If the order belongs to another company, switch to it and open the link again.');
        }

        if (! $answer->successful() || ($found['uuid'] ?? null) !== $uuid || (int) ($found['delivered'] ?? 0) < 1) {
            throw new FinanceRefused('Dot.Finance could not be reached. Try again in a moment, or register the asset by hand.');
        }

        $text = fn (string $field, int $max): ?string => filled($found[$field] ?? null) ? mb_substr(trim((string) $found[$field]), 0, $max) : null;
        $day = (string) ($found['delivered_on'] ?? '');

        return [
            'uuid' => $uuid,
            'description' => $text('description', 255) ?? 'Equipment from Dot.Finance',
            'delivered' => (int) $found['delivered'],
            'delivered_on' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : null,
            'supplier' => $text('supplier', 160),
            'order_number' => $text('order_number', 80),
            'currency' => $text('currency', 3) ?? 'ZAR',
            'unit_price_cents' => max(0, (int) ($found['unit_price_cents'] ?? 0)),
            'price_includes_vat' => (bool) ($found['price_includes_vat'] ?? false),
        ];
    }

    /**
     * The units of this line that are not in the register, lowest first. One that was turned down is free again; one that was sold or scrapped since is not.
     *
     * @return list<int>
     */
    public function free(string $uuid, int $delivered): array
    {
        $taken = $this->sources($uuid)->whereNotNull('unit_no')->whereNotIn('asset_id', $this->turnedDown($uuid))->pluck('unit_no')->map(fn ($n) => (int) $n)->all();

        return count($taken) >= $delivered ? [] : array_values(array_diff(range(1, $delivered), $taken));
    }

    /**
     * Registers one unit of the line, the one the page was opened for, so sending the form twice makes one asset.
     *
     * @param  array<string, mixed>  $fields
     * @return array{asset: Asset, left: int}
     *
     * @throws FinanceRefused
     */
    public function register(User $user, string $uuid, int $unit, array $fields): array
    {
        $delivered = $this->find($user, $uuid)['delivered'];

        try {
            return DB::transaction(function () use ($user, $uuid, $unit, $fields, $delivered): array {
                $this->sources($uuid)->whereIn('asset_id', $this->turnedDown($uuid))->update(['unit_no' => null]);
                $free = $this->free($uuid, $delivered);

                if ($free === []) {
                    throw new FinanceRefused($this->full($delivered));
                }

                if (! in_array($unit, $free, true)) {
                    throw new FinanceRefused('Number '.$unit.' of '.$delivered.' is already in the register, so nothing more was saved. Open the link in Dot.Finance again to add the next one.');
                }

                $asset = $this->changes->create($user, $fields, 'dot.finance');
                AssetSource::query()->create(['asset_id' => $asset->getKey(), 'platform' => self::PLATFORM, 'record_uuid' => $uuid, 'unit_no' => $unit]);

                return ['asset' => $asset, 'left' => count($free) - 1];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two people registered the same unit at once, or the asset number was taken a moment ago: nothing was saved for this one.
            Log::notice('Equipment from Dot.Finance was registered twice at once.', ['record_uuid' => $uuid]);

            throw new FinanceRefused('Someone else registered an asset at the same moment, so nothing was saved. Try again.', previous: $e);
        }
    }

    public function full(int $delivered): string
    {
        return $delivered === 1 ? 'This one is already in the register.' : 'All '.$delivered.' that were delivered are already in the register.';
    }

    /** @return Builder<AssetSource> */
    private function sources(string $uuid): Builder
    {
        return AssetSource::query()->where('platform', self::PLATFORM)->where('record_uuid', $uuid);
    }

    /** @return list<int> assets from this line whose registration was turned down and never restored */
    private function turnedDown(string $uuid): array
    {
        $ids = $this->sources($uuid)->pluck('asset_id');
        $archived = Asset::query()->whereKey($ids)->whereNotNull('archived_at')->pluck('id');

        return ApprovalRequest::query()->whereIn('asset_id', $archived)->where('kind', ApprovalKind::Creation)->where('status', ApprovalStatus::Rejected)->pluck('asset_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
