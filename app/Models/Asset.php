<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Models\Concerns\BelongsToOrganisation;
use App\Services\Access\AccessResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The register row. Never changed except through App\Services\Register\AssetChanges (the only writer), which records every field change.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $asset_number
 * @property string|null $barcode
 * @property string|null $rfid_tag
 * @property string|null $serial_number
 * @property string $description
 * @property int|null $category_id
 * @property string|null $manufacturer
 * @property string|null $model
 * @property Carbon|null $acquisition_date
 * @property int $acquisition_cost_cents
 * @property int $current_value_cents
 * @property string $depreciation_method
 * @property int|null $useful_life_months
 * @property int $salvage_value_cents
 * @property string|null $financial_reference
 * @property string|null $gl_account
 * @property int|null $department_id
 * @property int|null $cost_centre_id
 * @property int|null $location_id
 * @property int|null $previous_location_id
 * @property int|null $custodian_id
 * @property int|null $previous_custodian_id
 * @property AssetStatus $status
 * @property AssetCondition $condition
 * @property AssetOwnership $ownership
 * @property AssetLifecycle $lifecycle
 * @property string|null $supplier
 * @property string|null $purchase_order
 * @property string|null $invoice_reference
 * @property Carbon|null $warranty_expires_on
 * @property string|null $notes
 * @property bool $pending_approval
 * @property int $created_by
 * @property Carbon|null $archived_at
 * @property Carbon|null $last_assessed_on
 * @property Carbon|null $last_verified_at
 */
class Asset extends Model
{
    use BelongsToOrganisation;

    /** Fields a form may set; the service decides which of them need a second person. */
    public const FIELDS = [
        'asset_number', 'barcode', 'rfid_tag', 'serial_number', 'description', 'category_id', 'manufacturer', 'model', 'acquisition_date',
        'acquisition_cost_cents', 'current_value_cents', 'depreciation_method', 'useful_life_months', 'salvage_value_cents', 'financial_reference',
        'gl_account', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id', 'status', 'condition', 'ownership', 'supplier',
        'purchase_order', 'invoice_reference', 'warranty_expires_on', 'notes',
    ];

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'warranty_expires_on' => 'date',
            'acquisition_cost_cents' => 'integer',
            'current_value_cents' => 'integer',
            'salvage_value_cents' => 'integer',
            'status' => AssetStatus::class,
            'condition' => AssetCondition::class,
            'ownership' => AssetOwnership::class,
            'lifecycle' => AssetLifecycle::class,
            'pending_approval' => 'boolean',
            'archived_at' => 'datetime',
            'last_assessed_on' => 'date:Y-m-d',
            'last_verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AssetCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<CostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Custodian, $this> */
    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class);
    }

    /** @return BelongsTo<Custodian, $this> */
    public function previousCustodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class, 'previous_custodian_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function previousLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'previous_location_id');
    }

    /** @return HasMany<AssetChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(AssetChange::class)->orderByDesc('id');
    }

    /** @return HasMany<ApprovalRequest, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class)->orderByDesc('id');
    }

    /**
     * The assets this person may see: the organisation scope (already applied) narrowed to the departments and cost centres their roles cover.
     *
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(AccessResolver::class)->limitAssets($query, $user);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('archived_at'));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
