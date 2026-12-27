<?php

declare(strict_types=1);

namespace App\Services\Quality;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\VerificationOutcome;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\FinancialRegisterLine;
use App\Models\ImportBatch;
use App\Models\Location;
use App\Models\VerificationRecord;
use App\Services\Register\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The first data-quality checks (spec section 43) over the live register, as real counts: nothing is estimated and nothing is invented. A score is shown only
 * for the parts that can be measured today; "verification" needs verification projects (P3) and reads "not measured". A register with no assets has no score.
 *
 *   completeness     the mandatory facts every asset needs (category, department, cost centre, location, custodian, acquisition date, cost)
 *   uniqueness       assets that share a serial number or differ from another only by capitals in the number
 *   location         assets placed in a location that is archived or missing
 *   financial match  assets whose cost agrees with the latest imported financial register (only once one has been applied)
 */
class DataQuality
{
    /** field => [label, column] of the facts a complete asset has. */
    public const MANDATORY = [
        'category_id' => 'Category', 'department_id' => 'Department', 'cost_centre_id' => 'Cost centre', 'location_id' => 'Location',
        'custodian_id' => 'Custodian', 'acquisition_date' => 'Acquisition date',
    ];

    /** How many example assets a check lists. */
    public const EXAMPLES = 15;

    /**
     * @return array{
     *     assets: int, score: int|null, components: list<array{key: string, label: string, percent: int|null, note: string}>,
     *     checks: list<array{key: string, label: string, count: int, severity: string, hint: string, examples: list<array{id: int, number: string}>}>,
     *     financial: array{batch: int|null, as_at: string|null, lines: int}
     * }
     */
    public function run(): array
    {
        $total = $this->live()->count();
        $checks = [];

        if ($total === 0) {
            return ['assets' => 0, 'score' => null, 'components' => [], 'checks' => [], 'financial' => $this->financialInfo()];
        }

        // ---- completeness
        $missing = [];

        foreach (self::MANDATORY as $column => $label) {
            $missing[$column] = $this->live()->whereNull($column)->count();
            $checks[] = $this->check('missing_'.$column, "Missing {$label}", $missing[$column], 'warn', 'These assets have no '.mb_strtolower($label).'.', fn () => $this->live()->whereNull($column));
        }

        $noCost = $this->live()->where('acquisition_cost_cents', 0);
        $missing['acquisition_cost_cents'] = (clone $noCost)->count();
        $checks[] = $this->check('missing_cost', 'Missing acquisition cost', $missing['acquisition_cost_cents'], 'warn', 'The cost is nil.', fn () => clone $noCost);

        $facts = count(self::MANDATORY) + 1;
        $completeness = $this->percent($total * $facts - array_sum($missing), $total * $facts);

        // ---- uniqueness
        $serials = $this->duplicateGroups('serial_number');
        $numbers = $this->duplicateGroups('asset_number');
        $checks[] = $this->check('duplicate_serial', 'Duplicate serial numbers', $serials['assets'], 'warn', 'The same serial number is on more than one asset.', fn () => $this->live()->whereIn(DB::raw('lower(assets.serial_number)'), $serials['keys']));
        $checks[] = $this->check('duplicate_number', 'Asset numbers that differ only by capitals', $numbers['assets'], 'crit', 'Two numbers that look the same to a person are different to the system.', fn () => $this->live()->whereIn(DB::raw('lower(assets.asset_number)'), $numbers['keys']));
        $uniqueness = $this->percent($total - min($total, $serials['assets'] + $numbers['assets']), $total);

        // ---- invalid asset numbers (letters, digits and . _ / - only, no stray spaces)
        $invalid = [];

        foreach ($this->live()->select(['id', 'asset_number'])->toBase()->cursor() as $row) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/\-]{0,39}$/', (string) $row->asset_number) !== 1) {
                $invalid[] = (int) $row->id;
            }
        }

        $checks[] = $this->check('invalid_number', 'Odd asset numbers', count($invalid), 'info', 'Numbers with spaces, symbols or an unusual start. They work, but they are hard to scan and to match to the finance register.', fn () => $this->live()->whereIn('assets.id', array_slice($invalid, 0, 500)));

        // ---- locations, cost centres and others that are archived (invalid) or in conflict
        $archivedLocation = $this->live()->whereIn('location_id', Location::query()->whereNotNull('archived_at')->select('id'))->count();
        $noLocation = $missing['location_id'];
        $checks[] = $this->check('archived_location', 'In an archived location', $archivedLocation, 'warn', 'The place the asset is recorded in has been archived.', fn () => $this->live()->whereIn('location_id', Location::query()->whereNotNull('archived_at')->select('id')));
        $checks[] = $this->check('archived_cost_centre', 'On an archived cost centre', $this->live()->whereIn('cost_centre_id', CostCentre::query()->whereNotNull('archived_at')->select('id'))->count(), 'warn', 'The cost centre has been archived.', fn () => $this->live()->whereIn('cost_centre_id', CostCentre::query()->whereNotNull('archived_at')->select('id')));
        $checks[] = $this->check('archived_department', 'In an archived department', $this->live()->whereIn('department_id', Department::query()->whereNotNull('archived_at')->select('id'))->count(), 'warn', 'The department has been archived.', fn () => $this->live()->whereIn('department_id', Department::query()->whereNotNull('archived_at')->select('id')));
        $checks[] = $this->check('archived_custodian', 'With an archived custodian', $this->live()->whereIn('custodian_id', Custodian::query()->whereNotNull('archived_at')->select('id'))->count(), 'warn', 'The person it is assigned to has been archived: it is an orphan.', fn () => $this->live()->whereIn('custodian_id', Custodian::query()->whereNotNull('archived_at')->select('id')));

        $conflict = fn (): Builder => $this->live()->whereRaw('exists (select 1 from cost_centres cc where cc.id = assets.cost_centre_id and cc.department_id is not null and assets.department_id is not null and cc.department_id <> assets.department_id)');
        $checks[] = $this->check('conflicting', 'Cost centre and department disagree', $conflict()->count(), 'warn', 'The cost centre belongs to a different department than the one on the asset.', $conflict);

        $stale = fn (): Builder => $this->live()->where('assets.updated_at', '<', now()->subMonths(24));
        $checks[] = $this->check('stale', 'Not touched in 24 months', $stale()->count(), 'info', 'Nobody has changed or confirmed these records for two years.', $stale);

        $location = $this->percent($total - min($total, $archivedLocation + $noLocation), $total);

        // ---- verification (P5): measured once any asset has been scanned in a verification project, from the newest present scan of each asset
        $verificationPercent = null;
        $verificationNote = 'Measured once verification projects exist.';

        if (VerificationRecord::query()->where('outcome', VerificationOutcome::Present->value)->exists()) {
            $months = app(Settings::class)->peek()->stale_verification_months;
            $cutoff = now()->subMonths($months)->utc()->format('Y-m-d H:i:s');
            $unverified = fn (): Builder => $this->live()->where(fn (Builder $q) => $q->whereNull('assets.last_verified_at')->orWhere('assets.last_verified_at', '<', $cutoff));
            $count = $unverified()->count();
            $checks[] = $this->check('stale_verification', "Not verified in {$months} months", $count, 'warn', 'These assets were never seen in a verification project, or not for longer than the organisation allows.', $unverified);
            $verificationPercent = $this->percent($total - $count, $total);
            $verificationNote = ($total - $count).' of '.$total." assets were seen in a verification in the last {$months} months.";
        }

        // ---- financial match
        $financial = $this->financialInfo();
        $matchPercent = null;
        $matchNote = 'Import the financial register to measure this.';

        if ($financial['batch'] !== null) {
            $matched = $this->financial($financial['batch']);
            $checks[] = $this->check('finance_missing', 'Not in the financial register', $matched['missing_in_finance'], 'crit', 'The asset register has them, the finance register does not.', fn () => $this->live()->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_register_lines as f')->whereColumn(DB::raw('lower(f.asset_number)'), DB::raw('lower(assets.asset_number)'))->where('f.batch_id', $financial['batch'])));
            $checks[] = $this->check('finance_unknown', 'In the financial register only', $matched['missing_in_register'], 'crit', 'The finance register has lines for numbers that are not in the asset register. Reconciliation will list them.', null);
            $checks[] = $this->check('finance_cost', 'Cost differs from the financial register', $matched['cost_differs'], 'crit', 'The cost in the asset register is not the cost on the finance register.', fn () => $this->live()->whereExists(fn ($q) => $q->selectRaw('1')->from('financial_register_lines as f')->whereColumn(DB::raw('lower(f.asset_number)'), DB::raw('lower(assets.asset_number)'))->where('f.batch_id', $financial['batch'])->whereColumn('f.cost_cents', '<>', 'assets.acquisition_cost_cents')));
            $matchPercent = $this->percent($matched['equal'], $total);
            $matchNote = $matched['equal'].' of '.$total.' assets agree with the financial register as at '.$financial['as_at'].'.';
        }

        /** @var list<array{key: string, label: string, percent: int|null, note: string}> $components */
        $components = [
            ['key' => 'completeness', 'label' => 'Completeness', 'percent' => $completeness, 'note' => 'The mandatory facts every asset needs are filled in.'],
            ['key' => 'uniqueness', 'label' => 'Uniqueness', 'percent' => $uniqueness, 'note' => 'Assets that do not share a serial number or a number that differs only by capitals.'],
            ['key' => 'financial', 'label' => 'Financial match', 'percent' => $matchPercent, 'note' => $matchNote],
            ['key' => 'location', 'label' => 'Location accuracy', 'percent' => $location, 'note' => 'Assets placed in a location that exists and is in use.'],
            ['key' => 'verification', 'label' => 'Verification', 'percent' => $verificationPercent, 'note' => $verificationNote],
        ];

        $measured = array_filter(array_column($components, 'percent'), fn ($p) => $p !== null);

        return [
            'assets' => $total, 'score' => $measured === [] ? null : (int) round(array_sum($measured) / count($measured)),
            'components' => $components, 'checks' => $checks, 'financial' => $financial,
        ];
    }

    /** The assets the checks look at: in the register, not archived, and approved (an asset still awaiting its first approval is not yet part of it). @return Builder<Asset> */
    private function live(): Builder
    {
        return Asset::query()->notArchived()->where('assets.pending_approval', false);
    }

    /**
     * @return array{assets: int, keys: list<string>}
     */
    private function duplicateGroups(string $column): array
    {
        $groups = $this->live()->whereNotNull($column)->where($column, '<>', '')
            ->selectRaw("lower({$column}) as k, count(*) as c")->groupByRaw("lower({$column})")->havingRaw('count(*) > 1')->toBase()->get();

        return ['assets' => (int) $groups->sum('c'), 'keys' => $groups->pluck('k')->take(500)->map(fn ($k) => (string) $k)->all()];
    }

    /**
     * @param  (callable(): Builder<Asset>)|null  $examples
     * @return array{key: string, label: string, count: int, severity: string, hint: string, examples: list<array{id: int, number: string}>}
     */
    private function check(string $key, string $label, int $count, string $severity, string $hint, ?callable $examples): array
    {
        $list = [];

        if ($count > 0 && $examples !== null) {
            $list = $examples()->orderBy('assets.asset_number')->limit(self::EXAMPLES)->get(['assets.id', 'assets.asset_number'])
                ->map(fn (Asset $a) => ['id' => (int) $a->getKey(), 'number' => $a->asset_number])->all();
        }

        return ['key' => $key, 'label' => $label, 'count' => $count, 'severity' => $count === 0 ? 'ok' : $severity, 'hint' => $hint, 'examples' => $list];
    }

    private function percent(int $part, int $whole): int
    {
        return $whole <= 0 ? 100 : (int) round(100 * max(0, $part) / $whole);
    }

    /** @return array{batch: int|null, as_at: string|null, lines: int} the latest applied financial register */
    private function financialInfo(): array
    {
        $batch = ImportBatch::query()->where('kind', ImportKind::FinancialRegister->value)->where('status', ImportStatus::Applied->value)->orderByDesc('applied_at')->orderByDesc('id')->first();

        if ($batch === null) {
            return ['batch' => null, 'as_at' => null, 'lines' => 0];
        }

        return ['batch' => (int) $batch->getKey(), 'as_at' => (string) $batch->option('as_at'), 'lines' => FinancialRegisterLine::query()->where('batch_id', $batch->getKey())->count()];
    }

    /** @return array{equal: int, cost_differs: int, missing_in_finance: int, missing_in_register: int} */
    private function financial(int $batch): array
    {
        $join = fn () => $this->live()->join('financial_register_lines as f', fn ($j) => $j->on(DB::raw('lower(f.asset_number)'), '=', DB::raw('lower(assets.asset_number)'))->where('f.batch_id', '=', $batch));

        $equal = $join()->whereColumn('f.cost_cents', 'assets.acquisition_cost_cents')->count();
        $differs = $join()->whereColumn('f.cost_cents', '<>', 'assets.acquisition_cost_cents')->count();
        $lines = FinancialRegisterLine::query()->where('batch_id', $batch)->count();
        $registerTotal = $this->live()->count();
        $matchedAssets = $equal + $differs;

        return ['equal' => $equal, 'cost_differs' => $differs, 'missing_in_finance' => max(0, $registerTotal - $matchedAssets), 'missing_in_register' => max(0, $lines - $matchedAssets)];
    }
}
