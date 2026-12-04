<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Department;
use App\Models\Incident;
use App\Models\Location;
use App\Models\Movement;
use App\Models\MovementItem;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationProject;
use App\Services\Access\AccessResolver;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the read API offers (spec section 31), and nothing else. Every resource is a fixed entry: its model, the permission that opens it, the fields it shows, the
 * fields a request may filter or sort by, and the columns a search looks in. A request can only name things in these lists; a field that is not listed (a note
 * about a person, a stored path, a secret) can never be asked for. Rows are cut down by the same rules as the screens: assets by the departments and cost centres
 * the person's roles cover, movements by the assets they carry, and the organisation-wide registers only for a role that covers the whole organisation.
 */
class ApiResources
{
    /** The permissions a token may carry. Anything else is refused when the token is made. */
    public const TOKEN_PERMISSIONS = [
        Permission::AssetsView, Permission::AssetsCreate, Permission::AssetsUpdate, Permission::StructureView, Permission::AccessView, Permission::VerificationView,
        Permission::MovementsView, Permission::ReconciliationView, Permission::SupportView, Permission::ReportsView, Permission::IntegrationsTokens,
    ];

    /**
     * @return array<string, array{model: class-string<Model>, permission: Permission, fields: list<string>, filters: list<string>, sorts: list<string>, search: list<string>, default_sort: string, whole_organisation?: bool, summary: string}>
     */
    public static function all(): array
    {
        return [
            'assets' => ['model' => Asset::class, 'permission' => Permission::AssetsView, 'summary' => 'The asset register, limited to the departments and cost centres your role covers.',
                'fields' => ['id', 'asset_number', 'barcode', 'rfid_tag', 'serial_number', 'description', 'category_id', 'manufacturer', 'model', 'acquisition_date', 'acquisition_cost_cents', 'current_value_cents', 'depreciation_method', 'useful_life_months', 'salvage_value_cents', 'financial_reference', 'gl_account', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id', 'status', 'condition', 'ownership', 'lifecycle', 'supplier', 'purchase_order', 'invoice_reference', 'warranty_expires_on', 'pending_approval', 'archived_at', 'last_verified_at'],
                'filters' => ['asset_number', 'barcode', 'rfid_tag', 'serial_number', 'category_id', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id', 'status', 'condition', 'lifecycle'],
                'sorts' => ['id', 'asset_number', 'acquisition_date', 'current_value_cents'], 'search' => ['asset_number', 'barcode', 'serial_number', 'description'], 'default_sort' => 'id'],
            'locations' => ['model' => Location::class, 'permission' => Permission::StructureView, 'summary' => 'Places, each optionally inside another place.',
                'fields' => ['id', 'code', 'name', 'parent_id', 'depth', 'archived_at'], 'filters' => ['code', 'parent_id'], 'sorts' => ['id', 'code', 'name'], 'search' => ['code', 'name'], 'default_sort' => 'code'],
            'departments' => ['model' => Department::class, 'permission' => Permission::StructureView, 'summary' => 'Departments.',
                'fields' => ['id', 'code', 'name', 'archived_at'], 'filters' => ['code'], 'sorts' => ['id', 'code', 'name'], 'search' => ['code', 'name'], 'default_sort' => 'code'],
            'cost-centres' => ['model' => CostCentre::class, 'permission' => Permission::StructureView, 'summary' => 'Cost centres, each optionally inside a department.',
                'fields' => ['id', 'code', 'name', 'department_id', 'archived_at'], 'filters' => ['code', 'department_id'], 'sorts' => ['id', 'code', 'name'], 'search' => ['code', 'name'], 'default_sort' => 'code'],
            'users' => ['model' => User::class, 'permission' => Permission::AccessView, 'summary' => 'People who hold a role in the organisation (name and roles only; no e-mail address).',
                'fields' => ['id', 'name'], 'filters' => [], 'sorts' => ['id', 'name'], 'search' => ['name'], 'default_sort' => 'name', 'whole_organisation' => true],
            'verification-projects' => ['model' => VerificationProject::class, 'permission' => Permission::VerificationView, 'whole_organisation' => true, 'summary' => 'Verification projects and where they stand.',
                'fields' => ['id', 'name', 'status', 'period_start', 'period_end', 'department_id', 'cost_centre_id', 'location_id', 'expected_count', 'activated_at', 'closed_at', 'reviewed_at'],
                'filters' => ['status', 'department_id', 'cost_centre_id', 'location_id'], 'sorts' => ['id', 'period_start', 'name'], 'search' => ['name'], 'default_sort' => 'id'],
            'movements' => ['model' => Movement::class, 'permission' => Permission::MovementsView, 'summary' => 'Movements of assets, limited to the ones that carry assets your role covers.',
                'fields' => ['id', 'reference', 'status', 'reason', 'planned_on', 'expected_arrival_on', 'to_department_id', 'to_cost_centre_id', 'to_location_id', 'to_custodian_id', 'decided_at', 'dispatched_at', 'received_at', 'closed_at'],
                'filters' => ['reference', 'status'], 'sorts' => ['id', 'planned_on'], 'search' => ['reference'], 'default_sort' => 'id'],
            'reconciliation-runs' => ['model' => ReconciliationRun::class, 'permission' => Permission::ReconciliationView, 'whole_organisation' => true, 'summary' => 'Reconciliation runs.',
                'fields' => ['id', 'series_key', 'version', 'status', 'period_start', 'period_end', 'department_id', 'cost_centre_id', 'started_at', 'completed_at', 'approved_at'],
                'filters' => ['status', 'series_key'], 'sorts' => ['id', 'period_end'], 'search' => ['series_key'], 'default_sort' => 'id'],
            'exceptions' => ['model' => ReconciliationException::class, 'permission' => Permission::ReconciliationView, 'whole_organisation' => true, 'summary' => 'Reconciliation exceptions (cases).',
                'fields' => ['id', 'run_id', 'number', 'class', 'status', 'asset_id', 'asset_number', 'match_layer', 'register_cents', 'finance_cents', 'difference_cents', 'is_addition', 'owner_id', 'due_on', 'resolution'],
                'filters' => ['run_id', 'status', 'class', 'asset_id', 'owner_id'], 'sorts' => ['id', 'due_on', 'difference_cents'], 'search' => ['asset_number'], 'default_sort' => 'id'],
            'incidents' => ['model' => Incident::class, 'permission' => Permission::SupportView, 'whole_organisation' => true, 'summary' => 'Major incidents.',
                'fields' => ['id', 'reference', 'title', 'severity', 'status', 'summary', 'impact', 'declared_at', 'mitigated_at', 'resolved_at', 'closed_at'],
                'filters' => ['reference', 'severity', 'status'], 'sorts' => ['id', 'declared_at'], 'search' => ['reference', 'title'], 'default_sort' => 'id'],
        ];
    }

    /** @return array{model: class-string<Model>, permission: Permission, fields: list<string>, filters: list<string>, sorts: list<string>, search: list<string>, default_sort: string, whole_organisation?: bool, summary: string}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * The rows this person may read, for the organisation in place (the middleware has set it).
     *
     * @param  array{model: class-string<Model>, permission: Permission, ...}  $resource
     * @return Builder<*>
     */
    public function query(string $key, array $resource, User $user): Builder
    {
        $access = app(AccessResolver::class);
        $query = $resource['model']::query();

        if (($resource['whole_organisation'] ?? false) && ! $access->canAcrossOrganisation($user, $resource['permission'])) {
            // A person whose role covers one department sees none of the organisation-wide registers through the API either.
            return $query->whereRaw('1 = 0');
        }

        if ($key === 'assets') {
            /** @var Builder<Asset> $assets */
            $assets = Asset::query();

            return $access->limitAssets($assets, $user);
        }

        if ($key === 'users') {
            return $query->whereIn('id', RoleAssignment::query()->select('user_id'));
        }

        if ($key === 'movements' && ! $access->canAcrossOrganisation($user, Permission::MovementsView)) {
            return $query->whereIn('id', MovementItem::query()->select('movement_id')->whereIn('asset_id', $access->limitAssets(Asset::query(), $user, Permission::MovementsView)->select('assets.id')));
        }

        return $query;
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function present(Model $model, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            $value = $model->getAttribute($field);
            $cast = (string) ($model->getCasts()[$field] ?? '');
            $out[$field] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $value->format($cast === 'date' || str_starts_with($cast, 'date:') ? 'Y-m-d' : DATE_ATOM),
                default => $value,
            };
        }

        if ($model instanceof User) {
            $out['roles'] = RoleAssignment::query()->where('user_id', $model->getKey())->get()->map(fn (RoleAssignment $a) => $a->role->value)->unique()->values()->all();
        }

        return $out;
    }
}
