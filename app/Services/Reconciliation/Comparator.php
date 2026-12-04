<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\AssetStatus;
use App\Enums\ReconClass;

/**
 * Two records the engine has decided are the same asset, set side by side: every way they disagree, each as one typed difference. Pure (no database, no clock):
 * the same two records and the same rules always give the same answer, which is what makes a run repeatable.
 *
 * @phpstan-type Asset array{id: int, asset_number: string, description: string|null, acquisition_date: string|null, acquisition_cost_cents: int, current_value_cents: int, cost_centre_code: string|null, lifecycle: string, status: string}
 * @phpstan-type Line array{id: int, asset_number: string, description: string|null, acquisition_date: string|null, cost_cents: int, carrying_value_cents: int, cost_centre_code: string|null, disposed: bool}
 * @phpstan-type Difference array{class: ReconClass, register: int|null, finance: int|null, detail: array<string, mixed>}
 */
final class Comparator
{
    /**
     * @param  Asset  $asset
     * @param  Line  $line
     * @param  array<string, int|bool>  $rules
     * @return list<Difference>
     */
    public static function differences(array $asset, array $line, array $rules): array
    {
        $out = [];

        $costDiff = $asset['acquisition_cost_cents'] - $line['cost_cents'];

        if (! ReconciliationRules::within($costDiff, max($asset['acquisition_cost_cents'], $line['cost_cents']), (int) $rules['cost_tolerance_cents'], (int) $rules['cost_tolerance_bp'])) {
            $out[] = ['class' => ReconClass::CostDifference, 'register' => $asset['acquisition_cost_cents'], 'finance' => $line['cost_cents'], 'detail' => []];
        }

        // A disposed asset has no carrying value on either side worth comparing.
        if (! $line['disposed'] && $asset['lifecycle'] !== AssetLifecycle::Disposed->value) {
            $valueDiff = $asset['current_value_cents'] - $line['carrying_value_cents'];

            if (! ReconciliationRules::within($valueDiff, max($asset['current_value_cents'], $line['carrying_value_cents']), (int) $rules['value_tolerance_cents'], (int) $rules['value_tolerance_bp'])) {
                $out[] = ['class' => ReconClass::ValueDifference, 'register' => $asset['current_value_cents'], 'finance' => $line['carrying_value_cents'], 'detail' => []];
            }
        }

        $assetCc = self::norm($asset['cost_centre_code']);
        $lineCc = self::norm($line['cost_centre_code']);

        if ($lineCc !== '' && $assetCc !== $lineCc) {
            $out[] = ['class' => ReconClass::CostCentreDifference, 'register' => null, 'finance' => null, 'detail' => ['register' => $asset['cost_centre_code'], 'finance' => $line['cost_centre_code']]];
        }

        if (trim((string) $asset['description']) !== '' && trim((string) $line['description']) !== '' && Similarity::text($asset['description'], $line['description']) < 50) {
            $out[] = ['class' => ReconClass::DescriptionDifference, 'register' => null, 'finance' => null, 'detail' => ['register' => $asset['description'], 'finance' => $line['description']]];
        }

        if ($asset['acquisition_date'] !== null && $line['acquisition_date'] !== null) {
            $days = abs((int) round((strtotime($asset['acquisition_date']) - strtotime($line['acquisition_date'])) / 86400));

            if ($days > (int) $rules['date_tolerance_days']) {
                $out[] = ['class' => ReconClass::DateDifference, 'register' => null, 'finance' => null, 'detail' => ['register' => $asset['acquisition_date'], 'finance' => $line['acquisition_date'], 'days' => $days]];
            }
        }

        $inRegisterAsGone = in_array($asset['lifecycle'], [AssetLifecycle::Retired->value, AssetLifecycle::Disposed->value], true);

        if ($line['disposed'] && ! $inRegisterAsGone) {
            $out[] = ['class' => ReconClass::DisposedButPresent, 'register' => $asset['current_value_cents'], 'finance' => $line['carrying_value_cents'], 'detail' => ['lifecycle' => $asset['lifecycle']]];
        } elseif (! $line['disposed'] && $inRegisterAsGone) {
            $out[] = ['class' => ReconClass::RetiredButFinanciallyActive, 'register' => $asset['current_value_cents'], 'finance' => $line['carrying_value_cents'], 'detail' => ['lifecycle' => $asset['lifecycle']]];
        }

        if (! $line['disposed'] && ! $inRegisterAsGone && $asset['status'] === AssetStatus::Missing->value) {
            $out[] = ['class' => ReconClass::MissingButFinanciallyActive, 'register' => $asset['current_value_cents'], 'finance' => $line['carrying_value_cents'], 'detail' => ['source' => 'register status']];
        }

        return $out;
    }

    /**
     * What is wrong with a finance line on its own (before it is set against the register). Empty when it reads sensibly.
     *
     * @param  Line  $line
     * @return list<string>
     */
    public static function invalidReasons(array $line, string $asAt): array
    {
        $reasons = [];

        if (! $line['disposed'] && $line['cost_cents'] <= 0) {
            $reasons[] = 'The cost is nil on an asset that is not disposed.';
        }

        if ($line['carrying_value_cents'] > $line['cost_cents']) {
            $reasons[] = 'The carrying value is more than the cost.';
        }

        if ($line['acquisition_date'] !== null && $line['acquisition_date'] > $asAt) {
            $reasons[] = 'It was acquired after the date the register is as at.';
        }

        return $reasons;
    }

    private static function norm(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }
}
