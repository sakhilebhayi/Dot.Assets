<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\AssetCondition;
use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\VerificationOutcome;
use App\Models\Asset;
use App\Models\Location;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The numbers of a verification project, always counted from the records and discrepancies (nothing is stored but the size of the scope at the start and the
 * end). The close-out report is these counts plus one line per current record and per assets never scanned.
 */
class VerificationReport
{
    public function __construct(private readonly ProjectScope $scope) {}

    /**
     * @return array{expected: int, verified: int, not_found: int, unregistered: int, not_scanned: int, moved: int, percent: int, conditions: array<string, int>, discrepancies: array<string, int>, verifiers: list<array{name: string, count: int}>}
     */
    public function counts(VerificationProject $project): array
    {
        $expected = $project->expected_count ?? $this->scope->assets($project)->count();
        $current = DB::table('verification_records')->where('project_id', $project->getKey())->where('is_current', true);

        $byOutcome = (clone $current)->selectRaw('outcome, count(*) as n')->groupBy('outcome')->pluck('n', 'outcome')->map(fn ($n) => (int) $n)->all();
        $verified = $byOutcome[VerificationOutcome::Present->value] ?? 0;

        $inScopeSeen = (clone $current)->whereNotNull('asset_id')->whereIn('asset_id', $this->scope->assets($project)->select('assets.id'))->distinct()->count('asset_id');

        $conditions = (clone $current)->where('outcome', VerificationOutcome::Present->value)->whereNotNull('observed_condition')->selectRaw('observed_condition, count(*) as n')
            ->groupBy('observed_condition')->pluck('n', 'observed_condition')->map(fn ($n) => (int) $n)->all();

        $discrepancies = DB::table('verification_discrepancies')->where('project_id', $project->getKey())->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        $moved = DB::table('verification_discrepancies')->where('project_id', $project->getKey())->where('type', DiscrepancyType::LocationMismatch->value)->count();

        $notScanned = $project->status->value === 'closed'
            ? DB::table('verification_discrepancies')->where('project_id', $project->getKey())->where('type', DiscrepancyType::NotScanned->value)->count()
            : max(0, $expected - $inScopeSeen);

        $verifiers = DB::table('verification_records')->join('users', 'users.id', '=', 'verification_records.verified_by')->where('verification_records.project_id', $project->getKey())
            ->where('verification_records.is_current', true)->selectRaw('users.name as name, count(*) as n')->groupBy('users.id', 'users.name')->orderByDesc('n')->limit(50)->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'count' => (int) $r->n])->all();

        return [
            'expected' => $expected,
            'verified' => $verified,
            'not_found' => $byOutcome[VerificationOutcome::NotFound->value] ?? 0,
            'unregistered' => $byOutcome[VerificationOutcome::Unregistered->value] ?? 0,
            'not_scanned' => $notScanned,
            'moved' => $moved,
            'percent' => $expected > 0 ? (int) floor(100 * min($inScopeSeen, $expected) / $expected) : 0,
            'conditions' => array_replace(array_fill_keys(array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases()), 0), $conditions),
            'discrepancies' => array_replace(array_fill_keys(array_map(fn (DiscrepancyStatus $s) => $s->value, DiscrepancyStatus::cases()), 0), $discrepancies),
            'verifiers' => $verifiers,
        ];
    }

    /**
     * One line per current record, then one per asset that was never scanned, for the CSV.
     *
     * @return LazyCollection<int, list<string>>
     */
    public function lines(VerificationProject $project): LazyCollection
    {
        return LazyCollection::make(function () use ($project) {
            $records = VerificationRecord::query()->where('project_id', $project->getKey())->where('is_current', true)
                ->with(['asset:id,asset_number,description,location_id,condition', 'asset.location:id,name', 'location:id,name', 'verifier:id,name', 'discrepancies:id,record_id,type,status'])
                ->orderBy('id');

            foreach ($records->lazyById(500, 'id') as $record) {
                /** @var Asset|null $asset */
                $asset = $record->asset;
                /** @var Location|null $found */
                $found = $record->location;

                yield [
                    $asset->asset_number ?? '', $asset->description ?? '', $record->scanned_code, $record->outcome->label(),
                    data_get($asset, 'location.name', ''), $found->name ?? '', $asset?->condition->label() ?? '', $record->observed_condition?->label() ?? '',
                    $record->verifier->name ?? '', $record->verified_at->utc()->format('Y-m-d H:i'),
                    $record->discrepancies->map(fn ($d) => $d->type->label().' ('.$d->status->value.')')->implode('; '),
                ];
            }

            $missing = DB::table('verification_discrepancies')->join('assets', 'assets.id', '=', 'verification_discrepancies.asset_id')
                ->where('verification_discrepancies.project_id', $project->getKey())->where('verification_discrepancies.type', DiscrepancyType::NotScanned->value)
                ->orderBy('verification_discrepancies.id')->select('assets.asset_number', 'assets.description', 'verification_discrepancies.status');

            foreach ($missing->lazyById(500, 'verification_discrepancies.id', 'id') as $row) {
                yield [$row->asset_number, $row->description, '', 'Never scanned', '', '', '', '', '', '', 'Never scanned ('.$row->status.')'];
            }
        });
    }

    /** @return list<string> */
    public function header(): array
    {
        return ['Asset number', 'Description', 'Code scanned', 'Result', 'Registered location', 'Location found', 'Registered condition', 'Condition found', 'Verified by', 'When (UTC)', 'Discrepancies'];
    }
}
