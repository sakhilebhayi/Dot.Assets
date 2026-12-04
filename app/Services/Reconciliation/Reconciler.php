<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\ReconClass;
use App\Enums\VerificationOutcome;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\FinancialRegisterLine;
use App\Models\ReconciliationRun;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Services\Import\Normaliser;
use App\Services\Verification\ProjectScope;
use Illuminate\Support\Facades\DB;

/**
 * The matching engine (spec sections 10 to 13). One run, in layers, each deterministic:
 *
 *   1  every financial line looks for its asset by a confirmed link, then the asset number, the financial reference, the barcode, the RFID tag and the
 *      serial number (each switchable in the rules); a number that two lines or two assets share is a duplicate, never a guess
 *   2  a pair is set side by side (Comparator): cost, carrying value, cost centre, description, date, disposal and missing status
 *   3  what is left on both sides is scored (Similarity) for a possible match; a match is NEVER made without a person unless the rules set an automatic
 *      threshold, and a possible match is an exception to confirm
 *   4  what is still alone is missing on one side or the other
 *   5  the verification results, the ledger roll-forward and the year's additions add their own differences
 *
 * Memory is bounded: the register is held as key maps, the financial register and the register are read as streams, and exceptions are written in chunks.
 */
class Reconciler
{
    /** More unmatched records than this on a side and the possible-match layer is skipped (and the summary says so). */
    public const FUZZY_CAP = 5000;

    /** A word that more records than this share is too common to tell them apart. */
    private const COMMON_WORD = 50;

    private const CHUNK = 500;

    public function __construct(private readonly ProjectScope $scope, private readonly RollForward $rollForward, private readonly Additions $additions) {}

    /** @return array<string, mixed> the summary stored on the run */
    public function execute(ReconciliationRun $run, ExceptionSink $sink, callable $progress): array
    {
        /** @var array<string, int|bool> $rules */
        $rules = $run->rules;
        $costCentres = $this->costCentreCodes($run);
        $scopeCodes = $this->scopeCodes($run);
        $asAt = $run->period_end->toDateString();

        $progress('Reading the register', 0, 0);
        $index = AssetIndex::build($run);

        /** @var array<int, int> $matched asset id => financial line id */
        $matched = [];
        /** @var array<string, int> $financeSeen */
        $financeSeen = [];
        /** @var list<array<string, mixed>> $unmatchedLines */
        $unmatchedLines = [];
        /** @var list<array{asset_id: int, line: array<string, mixed>, layer: string, confidence: int}> $pairs */
        $pairs = [];
        $stats = ['assets' => $index->count, 'finance_lines' => 0, 'matched' => 0, 'by_layer' => [], 'out_of_scope' => 0, 'disposed_not_in_register' => 0];
        $emitted = [];

        $progress('Matching the financial register', 0, 0);

        foreach ($this->lines($run) as $row) {
            $line = $this->line($row);
            $stats['finance_lines']++;
            $key = Normaliser::key($line['asset_number']);

            $reasons = Comparator::invalidReasons($line, $asAt);

            if ($reasons !== []) {
                $sink->add(ReconClass::Invalid, $line['asset_number'], ['reasons' => $reasons], null, $line['id'], null, $line['cost_cents']);
            }

            if (isset($financeSeen[$key])) {
                $sink->add(ReconClass::DuplicateNumber, $line['asset_number'], ['side' => 'financial register', 'first_line' => $financeSeen[$key], 'note' => 'The number is on more than one line of the financial register.'], null, $line['id'], null, $line['cost_cents']);

                continue;
            }

            $financeSeen[$key] = $line['id'];
            $found = $index->find($key, $rules);

            if ($found === null) {
                if ($this->outOfScope($run, $scopeCodes, $line)) {
                    $stats['out_of_scope']++;

                    continue;
                }

                $unmatchedLines[] = $line;

                continue;
            }

            [$assetId, $layer] = $found;

            if (isset($matched[$assetId])) {
                $sink->add(ReconClass::DuplicateNumber, $line['asset_number'], ['side' => 'financial register', 'first_line' => $matched[$assetId], 'note' => 'Two lines of the financial register belong to one asset.'], $assetId, $line['id'], null, $line['cost_cents'], $layer);

                continue;
            }

            $matched[$assetId] = (int) $line['id'];
            $stats['matched']++;
            $pairs[] = ['asset_id' => $assetId, 'line' => $line, 'layer' => $layer, 'confidence' => 100];
            $stats['by_layer'][$layer] = ($stats['by_layer'][$layer] ?? 0) + 1;

            if (count($pairs) >= self::CHUNK) {
                $this->comparePairs($pairs, $costCentres, $rules, $sink, $emitted);
                $pairs = [];
                $progress('Matching the financial register', $stats['finance_lines'], 0);
            }
        }

        $this->comparePairs($pairs, $costCentres, $rules, $sink, $emitted);
        $pairs = [];

        // ---- possible matches among what is left
        $progress('Looking for possible matches', 0, 0);
        $fuzzy = $this->possibleMatches($run, $index, $matched, $unmatchedLines, $costCentres, $rules, $sink, $emitted, $stats);

        // ---- what is alone on one side
        $progress('Listing what is missing', 0, 0);
        $this->listMissing($run, $index, $matched, $fuzzy['consumed_assets'], $fuzzy['consumed_lines'], $unmatchedLines, $costCentres, $sink, $stats);
        $this->listDuplicates($index, $sink);

        // ---- verification
        $verification = $this->verification($run, $matched, $unmatchedLines, $sink, $emitted, $progress);

        // ---- the ledger and the year's additions
        $progress('Checking the ledger', 0, 0);
        $ledger = $this->rollForward->run($run, $sink, $rules);

        $progress('Checking this year\'s additions', 0, 0);
        $additions = $this->additions->run($run, $matched, $verification['recorded'], $sink, $rules);

        $sink->flush();

        return [
            'assets' => $stats['assets'], 'finance_lines' => $stats['finance_lines'], 'matched' => $stats['matched'] + count($fuzzy['auto_linked']), 'by_layer' => $stats['by_layer'],
            'out_of_scope' => $stats['out_of_scope'], 'disposed_not_in_register' => $stats['disposed_not_in_register'], 'classes' => $sink->counts(), 'exceptions' => $sink->total(),
            'possible' => ['considered_assets' => $fuzzy['assets'], 'considered_lines' => $fuzzy['lines'], 'skipped' => $fuzzy['skipped'], 'found' => $fuzzy['found'], 'auto_linked' => count($fuzzy['auto_linked'])],
            'verification' => ['project' => $verification['project'], 'not_verified' => $verification['not_verified'], 'unregistered' => $verification['unregistered']],
            'rollforward' => $ledger, 'additions' => $additions,
        ];
    }

    /** @return \Generator<int, object> */
    private function lines(ReconciliationRun $run): \Generator
    {
        yield from FinancialRegisterLine::query()->forOrganisation($run->organisation_id)->where('batch_id', $run->financial_batch_id)->orderBy('id')->toBase()->cursor();
    }

    /** @return array<string, mixed> */
    private function line(object $row): array
    {
        return [
            'id' => (int) $row->id, 'asset_number' => (string) $row->asset_number, 'description' => $row->description !== null ? (string) $row->description : null,
            'acquisition_date' => $row->acquisition_date !== null ? substr((string) $row->acquisition_date, 0, 10) : null, 'cost_cents' => (int) $row->cost_cents,
            'carrying_value_cents' => (int) $row->carrying_value_cents, 'cost_centre_code' => $row->cost_centre_code !== null ? (string) $row->cost_centre_code : null,
            'disposed' => (bool) $row->disposed,
        ];
    }

    /** @return array<int, string> cost centre id => code */
    private function costCentreCodes(ReconciliationRun $run): array
    {
        return CostCentre::query()->forOrganisation($run->organisation_id)->pluck('code', 'id')->map(fn ($c) => (string) $c)->all();
    }

    /** @return list<string>|null lower-case cost centre codes the run is confined to, or null for the whole organisation */
    private function scopeCodes(ReconciliationRun $run): ?array
    {
        if ($run->cost_centre_id === null && $run->department_id === null) {
            return null;
        }

        return CostCentre::query()->forOrganisation($run->organisation_id)
            ->when($run->cost_centre_id !== null, fn ($q) => $q->whereKey($run->cost_centre_id))
            ->when($run->department_id !== null, fn ($q) => $q->where('department_id', $run->department_id))
            ->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->all();
    }

    /**
     * @param  list<string>|null  $scopeCodes
     * @param  array<string, mixed>  $line
     */
    private function outOfScope(ReconciliationRun $run, ?array $scopeCodes, array $line): bool
    {
        if ($scopeCodes === null) {
            return false;
        }

        $code = mb_strtolower(trim((string) $line['cost_centre_code']));

        return $code === '' || ! in_array($code, $scopeCodes, true);
    }

    /**
     * Set each matched pair side by side and write what differs.
     *
     * @param  list<array{asset_id: int, line: array<string, mixed>, layer: string, confidence: int}>  $pairs
     * @param  array<int, string>  $costCentres
     * @param  array<string, int|bool>  $rules
     * @param  array<string, true>  $emitted
     */
    private function comparePairs(array $pairs, array $costCentres, array $rules, ExceptionSink $sink, array &$emitted): void
    {
        if ($pairs === []) {
            return;
        }

        $assets = Asset::query()->forOrganisation($sink->organisationId())
            ->whereIn('id', array_column($pairs, 'asset_id'))
            ->select(['id', 'asset_number', 'description', 'acquisition_date', 'acquisition_cost_cents', 'current_value_cents', 'cost_centre_id', 'lifecycle', 'status'])
            ->toBase()->get()->keyBy('id');

        foreach ($pairs as $pair) {
            $row = $assets->get($pair['asset_id']);

            if ($row === null) {
                continue;
            }

            $asset = [
                'id' => (int) $row->id, 'asset_number' => (string) $row->asset_number, 'description' => $row->description !== null ? (string) $row->description : null,
                'acquisition_date' => $row->acquisition_date !== null ? substr((string) $row->acquisition_date, 0, 10) : null,
                'acquisition_cost_cents' => (int) $row->acquisition_cost_cents, 'current_value_cents' => (int) $row->current_value_cents,
                'cost_centre_code' => $row->cost_centre_id !== null ? ($costCentres[(int) $row->cost_centre_id] ?? null) : null, 'lifecycle' => (string) $row->lifecycle, 'status' => (string) $row->status,
            ];

            foreach (Comparator::differences($asset, $pair['line'], $rules) as $difference) {
                $emitted[$difference['class']->value.':'.$asset['id']] = true;
                $sink->add($difference['class'], $asset['asset_number'], $difference['detail'] + ['finance_number' => $pair['line']['asset_number']], $asset['id'], $pair['line']['id'], $difference['register'], $difference['finance'], $pair['layer'], $pair['confidence']);
            }
        }
    }

    /**
     * @param  array<int, int>  $matched
     * @param  list<array<string, mixed>>  $unmatchedLines
     * @param  array<int, string>  $costCentres
     * @param  array<string, int|bool>  $rules
     * @param  array<string, true>  $emitted
     * @param  array<string, mixed>  $stats
     * @return array{consumed_assets: array<int, true>, consumed_lines: array<int, true>, auto_linked: array<int, int>, found: int, assets: int, lines: int, skipped: bool}
     */
    private function possibleMatches(ReconciliationRun $run, AssetIndex $index, array &$matched, array $unmatchedLines, array $costCentres, array $rules, ExceptionSink $sink, array &$emitted, array &$stats): array
    {
        $result = ['consumed_assets' => [], 'consumed_lines' => [], 'auto_linked' => [], 'found' => 0, 'assets' => 0, 'lines' => 0, 'skipped' => false];

        $lines = array_values(array_filter($unmatchedLines, fn (array $l) => ! $l['disposed']));

        if (! $rules['match_fuzzy'] || $lines === []) {
            return $result;
        }

        $assets = [];

        foreach ($this->unmatchedAssets($run, $matched) as $row) {
            if (count($assets) > self::FUZZY_CAP) {
                break;
            }

            $assets[(int) $row->id] = $row;
        }

        $result['assets'] = count($assets);
        $result['lines'] = count($lines);

        if (count($assets) > self::FUZZY_CAP || count($lines) > self::FUZZY_CAP) {
            $result['skipped'] = true;

            return $result;
        }

        // An inverted index of the distinctive words in the register's descriptions.
        $postings = [];

        foreach ($assets as $id => $row) {
            foreach (Similarity::tokens((string) $row->description) as $token) {
                $postings[$token][] = $id;
            }
        }

        $scored = [];

        foreach ($lines as $line) {
            $candidates = [];

            foreach (Similarity::tokens((string) $line['description']) as $token) {
                if (isset($postings[$token]) && count($postings[$token]) <= self::COMMON_WORD) {
                    foreach ($postings[$token] as $id) {
                        $candidates[$id] = true;
                    }
                }
            }

            foreach (array_keys($candidates) as $assetId) {
                $row = $assets[$assetId];
                $score = $this->score($row, $line, $costCentres, $rules);

                if ($score >= (int) $rules['possible_threshold']) {
                    $scored[] = ['score' => $score, 'asset' => $assetId, 'line' => $line['id']];
                }
            }
        }

        // The best pairs first, each asset and each line used once; a tie goes to the lower ids so the answer never depends on the order the data came in.
        usort($scored, fn (array $a, array $b) => [$b['score'], $a['asset'], $a['line']] <=> [$a['score'], $b['asset'], $b['line']]);

        $linesById = [];

        foreach ($lines as $line) {
            $linesById[$line['id']] = $line;
        }

        $pairs = [];

        foreach ($scored as $i => $candidate) {
            if (isset($result['consumed_assets'][$candidate['asset']]) || isset($result['consumed_lines'][$candidate['line']])) {
                continue;
            }

            $result['consumed_assets'][$candidate['asset']] = true;
            $result['consumed_lines'][$candidate['line']] = true;

            $line = $linesById[$candidate['line']];
            $auto = (int) $rules['auto_link_threshold'] > 0 && $candidate['score'] >= (int) $rules['auto_link_threshold'];

            // Another asset that scored nearly as well: the person has to know it is a close call.
            $rival = null;

            foreach (array_slice($scored, $i + 1, 25) as $other) {
                if ($other['line'] === $candidate['line'] && $other['asset'] !== $candidate['asset'] && $candidate['score'] - $other['score'] <= 5) {
                    $rival = $index->numbers[$other['asset']] ?? null;

                    break;
                }
            }

            if ($auto) {
                $matched[$candidate['asset']] = (int) $line['id'];
                $result['auto_linked'][$candidate['asset']] = (int) $line['id'];
                $pairs[] = ['asset_id' => $candidate['asset'], 'line' => $line, 'layer' => 'fuzzy', 'confidence' => $candidate['score']];

                continue;
            }

            $row = $assets[$candidate['asset']];
            $result['found']++;
            $sink->add(
                ReconClass::PossibleMatch, $line['asset_number'],
                ['level' => $candidate['score'] >= (int) $rules['high_threshold'] ? 'high' : 'possible', 'register_number' => (string) $row->asset_number, 'register_description' => $row->description, 'finance_description' => $line['description'], 'close_call_with' => $rival],
                $candidate['asset'], $line['id'], (int) $row->acquisition_cost_cents, $line['cost_cents'], 'fuzzy', $candidate['score'],
            );
        }

        $this->comparePairs($pairs, $costCentres, $rules, $sink, $emitted);
        $stats['by_layer']['fuzzy'] = count($pairs);

        return $result;
    }

    /**
     * @param  array<int, int>  $matched
     * @return \Generator<int, object>
     */
    private function unmatchedAssets(ReconciliationRun $run, array $matched): \Generator
    {
        $rows = Asset::query()->forOrganisation($run->organisation_id)
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhere('lifecycle', AssetLifecycle::Disposed->value))
            ->where('pending_approval', false)
            ->whereNotIn('lifecycle', [AssetLifecycle::Planned->value, AssetLifecycle::Procured->value, AssetLifecycle::Received->value, AssetLifecycle::Disposed->value])
            ->when($run->department_id !== null, fn ($q) => $q->where('department_id', $run->department_id))
            ->when($run->cost_centre_id !== null, fn ($q) => $q->where('cost_centre_id', $run->cost_centre_id))
            ->select(['id', 'asset_number', 'description', 'acquisition_date', 'acquisition_cost_cents', 'current_value_cents', 'cost_centre_id', 'lifecycle'])
            ->orderBy('id')->toBase()->cursor();

        foreach ($rows as $row) {
            if (! isset($matched[(int) $row->id])) {
                yield $row;
            }
        }
    }

    /**
     * @param  array<int, string>  $costCentres
     * @param  array<string, int|bool>  $rules
     * @param  array<string, mixed>  $line
     */
    private function score(object $asset, array $line, array $costCentres, array $rules): int
    {
        $description = Similarity::text((string) $asset->description, (string) $line['description']);
        $cost = Similarity::amount((int) $asset->acquisition_cost_cents, (int) $line['cost_cents'], (int) $rules['cost_tolerance_cents'], (int) $rules['cost_tolerance_bp']);
        $date = Similarity::date($asset->acquisition_date !== null ? substr((string) $asset->acquisition_date, 0, 10) : null, $line['acquisition_date'], (int) $rules['date_tolerance_days']);
        $assetCc = $asset->cost_centre_id !== null ? mb_strtolower($costCentres[(int) $asset->cost_centre_id] ?? '') : '';
        $lineCc = mb_strtolower(trim((string) $line['cost_centre_code']));
        $cc = $assetCc === '' || $lineCc === '' ? 50 : ($assetCc === $lineCc ? 100 : 0);

        return (int) round($description * 0.40 + $cost * 0.30 + $date * 0.15 + $cc * 0.15);
    }

    /**
     * What is alone on one side after every layer.
     *
     * @param  array<int, int>  $matched
     * @param  array<int, true>  $consumedAssets
     * @param  array<int, true>  $consumedLines
     * @param  list<array<string, mixed>>  $unmatchedLines
     * @param  array<int, string>  $costCentres
     * @param  array<string, mixed>  $stats
     */
    private function listMissing(ReconciliationRun $run, AssetIndex $index, array $matched, array $consumedAssets, array $consumedLines, array $unmatchedLines, array $costCentres, ExceptionSink $sink, array &$stats): void
    {
        foreach ($unmatchedLines as $line) {
            if (isset($consumedLines[$line['id']])) {
                continue;
            }

            if ($line['disposed']) {
                // Finance has disposed of it and the register no longer holds it: they agree.
                $stats['disposed_not_in_register']++;

                continue;
            }

            $sink->add(ReconClass::MissingInRegister, $line['asset_number'], ['finance_description' => $line['description'], 'cost_centre' => $line['cost_centre_code'], 'acquisition_date' => $line['acquisition_date']], null, $line['id'], null, $line['carrying_value_cents']);
        }

        $periodStart = $run->period_start->toDateString();
        $periodEnd = $run->period_end->toDateString();

        // An asset whose number differs from another's only by capitals is already a duplicate case; it is not also "missing".
        $secondary = [];

        foreach ($index->duplicateNumbers as $ids) {
            foreach (array_slice($ids, 1) as $id) {
                $secondary[$id] = true;
            }
        }

        foreach ($this->unmatchedAssets($run, $matched + $consumedAssets) as $row) {
            if (isset($secondary[(int) $row->id])) {
                continue;
            }

            $date = $row->acquisition_date !== null ? substr((string) $row->acquisition_date, 0, 10) : null;
            $isAddition = $date !== null && $date >= $periodStart && $date <= $periodEnd;

            $sink->add(
                $isAddition ? ReconClass::AdditionNotInFinance : ReconClass::MissingInFinance, (string) $row->asset_number,
                ['description' => $row->description, 'acquisition_date' => $date, 'cost_centre' => $row->cost_centre_id !== null ? ($costCentres[(int) $row->cost_centre_id] ?? null) : null],
                (int) $row->id, null, (int) $row->current_value_cents, null, null, null, $isAddition,
            );
        }
    }

    private function listDuplicates(AssetIndex $index, ExceptionSink $sink): void
    {
        foreach ($index->duplicateNumbers as $ids) {
            $numbers = array_map(fn (int $id) => $index->numbers[$id] ?? (string) $id, array_slice($ids, 0, 10));
            $sink->add(ReconClass::DuplicateNumber, $numbers[0], ['side' => 'register', 'numbers' => $numbers, 'note' => 'These register numbers differ only by capitals or spaces.'], $ids[0]);
        }

        foreach ($index->duplicateSerials as $serial => $ids) {
            $numbers = array_map(fn (int $id) => $index->numbers[$id] ?? (string) $id, array_slice($ids, 0, 10));
            $sink->add(ReconClass::DuplicateSerial, $numbers[0], ['serial' => $serial, 'numbers' => $numbers, 'note' => 'More than one asset has this serial number.'], $ids[0]);
        }
    }

    /**
     * The verification results of the chosen project, set against finance.
     *
     * @param  array<int, int>  $matched
     * @param  list<array<string, mixed>>  $unmatchedLines
     * @param  array<string, true>  $emitted
     * @return array{project: string|null, not_verified: int, unregistered: int, recorded: array<int, true>}
     */
    private function verification(ReconciliationRun $run, array $matched, array $unmatchedLines, ExceptionSink $sink, array &$emitted, callable $progress): array
    {
        $none = ['project' => null, 'not_verified' => 0, 'unregistered' => 0, 'recorded' => []];

        if ($run->verification_project_id === null) {
            return $none;
        }

        $project = VerificationProject::query()->forOrganisation($run->organisation_id)->find($run->verification_project_id);

        if ($project === null) {
            return $none;
        }

        $progress('Setting verification against finance', 0, 0);

        /** @var array<int, string> $outcomes */
        $outcomes = VerificationRecord::query()->forOrganisation($run->organisation_id)->where('project_id', $project->getKey())->where('is_current', true)->whereNotNull('asset_id')->pluck('outcome', 'asset_id')
            ->map(fn ($o) => $o instanceof VerificationOutcome ? $o->value : (string) $o)->all();
        $recorded = array_fill_keys(array_keys($outcomes), true);

        $notVerified = 0;
        $financeActive = $this->activeFinanceAssets($run, $matched);

        foreach ($this->scope->assets($project)->select(['id', 'asset_number', 'current_value_cents'])->orderBy('id')->toBase()->cursor() as $row) {
            $id = (int) $row->id;

            if (! isset($matched[$id]) || ! isset($financeActive[$id])) {
                continue;
            }

            if (! isset($outcomes[$id])) {
                $notVerified++;
                $sink->add(ReconClass::NotVerified, (string) $row->asset_number, ['project' => $project->name], $id, $matched[$id], (int) $row->current_value_cents);

                continue;
            }

            if ($outcomes[$id] === VerificationOutcome::NotFound->value && ! isset($emitted[ReconClass::MissingButFinanciallyActive->value.':'.$id])) {
                $emitted[ReconClass::MissingButFinanciallyActive->value.':'.$id] = true;
                $sink->add(ReconClass::MissingButFinanciallyActive, (string) $row->asset_number, ['source' => 'verification', 'project' => $project->name], $id, $matched[$id], (int) $row->current_value_cents);
            }
        }

        $unregistered = 0;

        foreach (VerificationRecord::query()->forOrganisation($run->organisation_id)->where('project_id', $project->getKey())->where('is_current', true)->where('outcome', VerificationOutcome::Unregistered->value)->orderBy('id')->toBase()->cursor() as $record) {
            $unregistered++;
            $sink->add(ReconClass::Unregistered, (string) $record->scanned_code, ['project' => $project->name, 'notes' => $record->notes], null, null);
        }

        return ['project' => $project->name, 'not_verified' => $notVerified, 'unregistered' => $unregistered, 'recorded' => $recorded];
    }

    /**
     * The matched assets whose finance line is not disposed.
     *
     * @param  array<int, int>  $matched
     * @return array<int, true>
     */
    private function activeFinanceAssets(ReconciliationRun $run, array $matched): array
    {
        $active = [];
        $lineToAsset = array_flip($matched);

        foreach (DB::table('financial_register_lines')->where('organisation_id', $run->organisation_id)->where('batch_id', $run->financial_batch_id)->where('disposed', false)->select('id')->orderBy('id')->cursor() as $line) {
            if (isset($lineToAsset[(int) $line->id])) {
                $active[$lineToAsset[(int) $line->id]] = true;
            }
        }

        return $active;
    }
}
