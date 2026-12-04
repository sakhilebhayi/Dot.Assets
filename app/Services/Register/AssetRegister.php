<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetStatus;
use App\Models\Asset;
use App\Models\User;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** What the register list shows and exports: one place for the filters, the sort and the CSV rows, so the page and the file can never disagree. */
class AssetRegister
{
    public const SORTS = ['asset_number' => 'asset_number', 'description' => 'description', 'acquired' => 'acquisition_date', 'value' => 'current_value_cents', 'updated' => 'updated_at'];

    /** @return array<string, string> filter name => the value the request holds (empty ones removed) */
    public function filters(Request $request): array
    {
        $keys = ['q', 'lifecycle', 'status', 'condition', 'category_id', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id', 'archived', 'pending'];

        return array_filter($request->only($keys), fn ($v) => is_string($v) && $v !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Asset>
     */
    public function query(User $user, array $filters, string $sort = 'asset_number', string $direction = 'asc'): Builder
    {
        $query = Asset::query()->visibleTo($user);

        if (($filters['archived'] ?? '') === '1') {
            $query->whereNotNull('assets.archived_at');
        } else {
            $query->whereNull('assets.archived_at');
        }

        if (($filters['pending'] ?? '') === '1') {
            $query->where('assets.pending_approval', true);
        }

        if (isset($filters['q'])) {
            // Case-insensitive on both engines, with the escape named (SQLite has none by default, PostgreSQL's is a backslash).
            $like = '%'.addcslashes(mb_strtolower(mb_substr($filters['q'], 0, 80)), '\\%_').'%';
            $query->where(function (Builder $q) use ($like): void {
                foreach (['asset_number', 'barcode', 'rfid_tag', 'serial_number', 'description'] as $column) {
                    $q->orWhereRaw('lower(assets.'.$column.") like ? escape '\\'", [$like]);
                }
            });
        }

        if (isset($filters['lifecycle']) && AssetLifecycle::tryFrom($filters['lifecycle'])) {
            $query->where('assets.lifecycle', $filters['lifecycle']);
        }

        if (isset($filters['status']) && AssetStatus::tryFrom($filters['status'])) {
            $query->where('assets.status', $filters['status']);
        }

        if (isset($filters['condition']) && AssetCondition::tryFrom($filters['condition'])) {
            $query->where('assets.condition', $filters['condition']);
        }

        foreach (['category_id', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id'] as $column) {
            if (isset($filters[$column]) && ctype_digit($filters[$column])) {
                $query->where('assets.'.$column, (int) $filters[$column]);
            }
        }

        $column = self::SORTS[$sort] ?? 'asset_number';

        return $query->orderBy('assets.'.$column, $direction === 'desc' ? 'desc' : 'asc')->orderBy('assets.id');
    }

    /** @return list<string> */
    public function csvHeader(): array
    {
        return ['Asset number', 'Barcode', 'RFID tag', 'Serial number', 'Description', 'Category', 'Manufacturer', 'Model', 'Acquired', 'Cost', 'Current value',
            'Department', 'Cost centre', 'Location', 'Custodian', 'Lifecycle', 'Status', 'Condition', 'Ownership', 'Awaiting approval'];
    }

    /** @return list<string> */
    public function csvRow(Asset $asset): array
    {
        return array_map([$this, 'guard'], [
            $asset->asset_number, (string) $asset->barcode, (string) $asset->rfid_tag, (string) $asset->serial_number, $asset->description,
            (string) $asset->category?->name, (string) $asset->manufacturer, (string) $asset->model, (string) $asset->acquisition_date?->toDateString(),
            Cents::plain($asset->acquisition_cost_cents), Cents::plain($asset->current_value_cents),
            (string) $asset->department?->name, (string) $asset->costCentre?->name, (string) $asset->location?->name, (string) $asset->custodian?->name,
            $asset->lifecycle->label(), $asset->status->label(), $asset->condition->label(), $asset->ownership->label(), $asset->pending_approval ? 'Yes' : 'No',
        ]);
    }

    /** A cell a spreadsheet would read as a formula (starts with = + - @ tab or CR) gets an apostrophe in front, unless it is a plain number. */
    public function guard(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($cell)) {
            return "'".$cell;
        }

        return $cell;
    }
}
