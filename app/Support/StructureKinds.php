<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * The five kinds of structure an administrator maintains (spec section 26) as data: one screen and one service serve them all, so a new kind is a new
 * entry here, not a new controller. `fields` drives the form; `columns` the list.
 */
final class StructureKinds
{
    /**
     * @return array<string, array{model: class-string<Model>, label: string, singular: string, icon: string, columns: array<string, string>, fields: array<string, array{label: string, type: string, required?: bool, options?: string, hint?: string}>}>
     */
    public static function all(): array
    {
        return [
            'departments' => [
                'model' => Department::class, 'label' => 'Departments', 'singular' => 'Department', 'icon' => 'building',
                'columns' => ['code' => 'Code', 'name' => 'Name'],
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'text', 'required' => true, 'hint' => 'Short and unique, for example FIN.'],
                    'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
                ],
            ],
            'cost-centres' => [
                'model' => CostCentre::class, 'label' => 'Cost centres', 'singular' => 'Cost centre', 'icon' => 'receipt',
                'columns' => ['code' => 'Code', 'name' => 'Name', 'department.name' => 'Department'],
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'text', 'required' => true],
                    'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
                    'department_id' => ['label' => 'Department', 'type' => 'select', 'options' => 'departments', 'hint' => 'Optional. The department that answers for this cost centre.'],
                ],
            ],
            'locations' => [
                'model' => Location::class, 'label' => 'Locations', 'singular' => 'Location', 'icon' => 'pin',
                'columns' => ['code' => 'Code', 'path' => 'Place'],
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'text', 'required' => true],
                    'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
                    'parent_id' => ['label' => 'Inside', 'type' => 'select', 'options' => 'locations', 'hint' => 'Optional. A floor is inside a building, a room inside a floor.'],
                ],
            ],
            'categories' => [
                'model' => AssetCategory::class, 'label' => 'Asset categories', 'singular' => 'Asset category', 'icon' => 'tag',
                'columns' => ['code' => 'Code', 'name' => 'Name', 'asset_class' => 'Class'],
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'text', 'required' => true],
                    'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
                    'asset_class' => ['label' => 'Asset class', 'type' => 'text', 'hint' => 'For example Computer equipment or Furniture.'],
                    'useful_life_months' => ['label' => 'Useful life in months', 'type' => 'number', 'hint' => 'Optional. Used as the default for new assets of this category.'],
                ],
            ],
            'custodians' => [
                'model' => Custodian::class, 'label' => 'Custodians', 'singular' => 'Custodian', 'icon' => 'user',
                'columns' => ['name' => 'Name', 'employee_number' => 'Employee number', 'department.name' => 'Department'],
                'fields' => [
                    'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
                    'employee_number' => ['label' => 'Employee number', 'type' => 'text'],
                    'email' => ['label' => 'E-mail', 'type' => 'email'],
                    'department_id' => ['label' => 'Department', 'type' => 'select', 'options' => 'departments'],
                ],
            ],
        ];
    }

    /** @return array{model: class-string<Model>, label: string, singular: string, icon: string, columns: array<string, string>, fields: array<string, array{label: string, type: string, required?: bool, options?: string, hint?: string}>}|null */
    public static function find(string $kind): ?array
    {
        return self::all()[$kind] ?? null;
    }

    /**
     * Validation for one kind, with every "exists" and "unique" confined to the current organisation.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $kind, ?int $ignoreId = null): array
    {
        $organisation = (int) CurrentOrganisation::id();
        $table = (new (self::all()[$kind]['model']))->getTable();
        $inOrganisation = fn (string $t) => Rule::exists($t, 'id')->where('organisation_id', $organisation)->whereNull('archived_at');

        $rules = [];

        foreach (self::all()[$kind]['fields'] as $field => $spec) {
            $r = [($spec['required'] ?? false) ? 'required' : 'nullable'];

            $r = match (true) {
                $field === 'code' => array_merge($r, ['string', 'max:32', Rule::unique($table, 'code')->where('organisation_id', $organisation)->ignore($ignoreId)]),
                $field === 'email' => array_merge($r, ['email', 'max:190']),
                $field === 'useful_life_months' => array_merge($r, ['integer', 'between:1,1200']),
                $field === 'department_id' => array_merge($r, ['integer', $inOrganisation('departments')]),
                $field === 'parent_id' => array_merge($r, ['integer', $inOrganisation('locations')]),
                default => array_merge($r, ['string', 'max:160']),
            };

            $rules[$field] = $r;
        }

        return $rules;
    }
}
