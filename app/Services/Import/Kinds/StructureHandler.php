<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Enums\ImportKind;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\Location;
use App\Models\User;
use App\Services\Import\Normaliser;
use App\Services\Import\RefIndex;
use App\Services\Import\RowOutcome;
use App\Services\Import\ValueRejected;
use App\Services\Register\StructureService;
use App\Support\StructureKinds;
use Illuminate\Database\Eloquent\Model;

/**
 * Departments, cost centres, locations, asset categories and custodians from a file. One handler serves the five (as one service writes them): the kind
 * says which columns exist, which one is the key, and which one points at another structure. Known keys are updated, new keys created, through StructureService.
 */
class StructureHandler implements KindHandler
{
    private bool $createOnly = false;

    private RefIndex $own;

    /** @var array<string, RefIndex> */
    private array $refs = [];

    /** @var array<string, int> key => row, for duplicates inside the file */
    private array $seen = [];

    /** @var array<int, int|null> location id => parent id (the existing tree, then the rows of this file) */
    private array $parents = [];

    /** @var array<int, int> location id => depth */
    private array $depths = [];

    /** @var array<string, int> location code => the depth a row of this file will give it (rows not yet written have no id) */
    private array $pendingDepth = [];

    /** @var array<int, array<string, mixed>> the existing rows by id */
    private array $byKey = [];

    /** @var array<string, int> code => the id a created row received (apply time) */
    private array $created = [];

    public function __construct(private readonly ImportKind $kind) {}

    public function fields(): array
    {
        $f = fn (string $label, string $hint, array $aliases = [], bool $required = false) => ['label' => $label, 'required' => $required, 'hint' => $hint, 'aliases' => $aliases];

        return match ($this->kind) {
            ImportKind::Departments => [
                'code' => $f('Code', 'Short and unique. It is the key: a known code updates that department.', ['department code', 'dept code'], true),
                'name' => $f('Name', 'The department\'s name.', ['department', 'department name', 'dept'], true),
            ],
            ImportKind::CostCentres => [
                'code' => $f('Code', 'Unique. It is the key.', ['cost centre code', 'cost center code', 'cc code', 'cost centre', 'cost center'], true),
                'name' => $f('Name', 'The cost centre\'s name.', ['cost centre name', 'description'], true),
                'department' => $f('Department', 'The department code or name, which must already exist.', ['dept', 'department code']),
            ],
            ImportKind::Locations => [
                'code' => $f('Code', 'Unique. It is the key.', ['location code', 'site code', 'room code'], true),
                'name' => $f('Name', 'The place\'s name.', ['location', 'location name', 'site', 'room'], true),
                'parent' => $f('Inside', 'The code of the place this one is inside. It must exist, or appear earlier in the file.', ['parent', 'parent code', 'parent location', 'inside']),
            ],
            ImportKind::Categories => [
                'code' => $f('Code', 'Unique. It is the key.', ['category code'], true),
                'name' => $f('Name', 'The category\'s name.', ['category', 'category name'], true),
                'asset_class' => $f('Asset class', 'For example Computer equipment.', ['class']),
                'useful_life_months' => $f('Useful life (months)', 'Whole months.', ['useful life', 'life']),
            ],
            ImportKind::Custodians => [
                'name' => $f('Name', 'The person\'s name.', ['full name', 'custodian', 'employee name'], true),
                'employee_number' => $f('Employee number', 'It is the first key used to match a known person.', ['employee no', 'staff number', 'persal', 'persal number', 'employee id']),
                'email' => $f('E-mail', 'The second key.', ['email', 'e-mail address', 'email address']),
                'department' => $f('Department', 'The department code or name, which must already exist.', ['dept']),
            ],
            default => [],
        };
    }

    public function example(): array
    {
        return match ($this->kind) {
            ImportKind::Departments => ['code' => 'FIN', 'name' => 'Finance'],
            ImportKind::CostCentres => ['code' => 'CC1', 'name' => 'Head office', 'department' => 'FIN'],
            ImportKind::Locations => ['code' => 'HQ-2F', 'name' => 'Second floor', 'parent' => 'HQ'],
            ImportKind::Categories => ['code' => 'IT', 'name' => 'IT equipment', 'asset_class' => 'Computer equipment', 'useful_life_months' => '48'],
            ImportKind::Custodians => ['name' => 'Pat Custodian', 'employee_number' => 'E1001', 'email' => 'pat@example.org', 'department' => 'FIN'],
            default => [],
        };
    }

    public function begin(ImportBatch $batch): void
    {
        $this->createOnly = $batch->option('mode') === 'create_only';
        $meta = StructureKinds::find((string) $this->kind->structureKey());
        /** @var class-string<Model> $model */
        $model = $meta['model'];

        $keyColumns = $this->kind === ImportKind::Custodians ? ['employee_number', 'email', 'name'] : ['code'];
        $select = array_values(array_unique(array_merge(['id', 'archived_at'], array_keys($meta['fields']), $keyColumns)));

        $this->own = new RefIndex($keyColumns);

        foreach ($model::query()->select($select)->toBase()->cursor() as $row) {
            $row = (array) $row;
            $this->own->add($row);
            $this->byKey[(int) $row['id']] = $row;

            if ($this->kind === ImportKind::Locations) {
                $this->parents[(int) $row['id']] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
            }
        }

        if ($this->kind === ImportKind::Locations) {
            $this->depths = Location::query()->toBase()->pluck('depth', 'id')->map(fn ($d) => (int) $d)->all();
        }

        $this->refs['department'] = RefIndex::build(Department::query()->select(['id', 'code', 'name', 'archived_at'])->toBase()->cursor(), ['code', 'name']);
    }

    public function check(int $row, array $cells): RowOutcome
    {
        $o = new RowOutcome($row);
        $values = [];
        $fields = $this->fields();

        $name = Normaliser::text($cells['name'] ?? '');

        if ($name === '') {
            $o->error('missing_name', 'name', 'The name is empty.');
        } elseif (mb_strlen($name) > 160) {
            $o->error('too_long', 'name', 'is longer than 160 characters.', $name);
        } else {
            $values['name'] = $name;
        }

        $code = '';

        if (isset($fields['code'])) {
            $code = Normaliser::text($cells['code'] ?? '');

            if ($code === '') {
                $o->error('missing_code', 'code', 'The code is empty. It is the key of the row.');
            } elseif (mb_strlen($code) > 32) {
                $o->error('too_long', 'code', 'is longer than 32 characters.', $code);
            } else {
                $values['code'] = $code;
            }
        }

        $matchCell = $this->kind === ImportKind::Custodians ? $this->custodianKey($cells) : $code;
        $slot = Normaliser::key($matchCell);

        if ($slot !== '') {
            if (isset($this->seen[$slot])) {
                $o->error('duplicate_in_file', null, 'is repeated: the same key appeared on row '.$this->seen[$slot].' of this file.', $matchCell);
            } else {
                $this->seen[$slot] = $row;
            }
        }

        foreach (['asset_class' => 80, 'employee_number' => 40, 'email' => 190] as $field => $max) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '' || ! isset($fields[$field])) {
                continue;
            }

            if (mb_strlen($cell) > $max) {
                $o->error('too_long', $field, "is longer than {$max} characters.", $cell);
            } elseif ($field === 'email' && filter_var($cell, FILTER_VALIDATE_EMAIL) === false) {
                $o->error('bad_email', 'email', 'is not an e-mail address.', $cell);
            } else {
                $values[$field] = $cell;
            }
        }

        $life = Normaliser::text($cells['useful_life_months'] ?? '');

        if ($life !== '' && isset($fields['useful_life_months'])) {
            try {
                $values['useful_life_months'] = Normaliser::wholeNumber($life, 1, 1200);
            } catch (ValueRejected $e) {
                $o->error('bad_number', 'useful_life_months', $e->getMessage(), $life);
            }
        }

        $department = Normaliser::text($cells['department'] ?? '');

        if ($department !== '' && isset($fields['department'])) {
            [$state, $id] = $this->refs['department']->find($department);

            if ($state === 'ok') {
                $values['department_id'] = $id;
            } else {
                $o->error($state.'_reference', 'department', $state === 'ambiguous' ? 'matches more than one department. Use the code.' : ($state === 'archived' ? 'is archived.' : 'is not a department. Import departments first, or correct the spelling.'), $department);
            }
        }

        $existingId = null;

        // A custodian is matched on employee number, then e-mail, then name: the first of those the file gives that the register knows.
        $candidates = $this->kind === ImportKind::Custodians ? $this->custodianKeys($cells) : array_filter([$code]);
        $state = 'unknown';

        foreach ($candidates as $candidate) {
            [$state, $existingId] = $this->own->find($candidate);

            if ($state !== 'unknown') {
                $matchCell = $candidate;

                break;
            }
        }

        if ($state !== 'unknown') {
            if ($state === 'ambiguous') {
                $o->error('ambiguous_match', null, 'matches more than one existing row. Use the employee number or e-mail.', $matchCell);
            } elseif ($state === 'archived') {
                $o->error('not_editable', null, 'is archived, so it cannot be updated. Restore it first.', $matchCell);
            }
        }

        if ($this->kind === ImportKind::Locations) {
            $this->checkParent($o, $cells, $values, $code, $existingId);
        }

        if ($o->failed()) {
            return $o;
        }

        if ($existingId === null) {
            $o->action = RowOutcome::CREATE;
            $o->values = $values;

            return $o;
        }

        $o->existingId = $existingId;

        if ($this->createOnly) {
            $o->error('already_exists', null, 'already exists and this import only creates new rows.', $matchCell);

            return $o;
        }

        /** @var array<string, mixed> $current */
        $current = $this->byKey[$existingId] ?? [];
        $changed = [];
        $before = [];

        foreach ($values as $field => $value) {
            if ((string) ($current[$field] ?? '') !== (string) $value) {
                $changed[$field] = $value;
                $before[$field] = $current[$field] ?? null;
            }
        }

        $o->values = $changed;
        $o->before = $before;
        $o->action = $changed === [] ? RowOutcome::UNCHANGED : RowOutcome::UPDATE;

        return $o;
    }

    public function apply(RowOutcome $outcome, ImportBatch $batch, User $actor, User $approver): ?array
    {
        $service = app(StructureService::class);
        $key = (string) $this->kind->structureKey();
        $data = $outcome->values;

        // A place inside another place created earlier in this same file: its id is known now.
        if (isset($data['parent_code'])) {
            $data['parent_id'] = $this->created[Normaliser::key((string) $data['parent_code'])] ?? $data['parent_id'] ?? null;
            unset($data['parent_code']);
        }

        if ($outcome->action === RowOutcome::CREATE) {
            $model = $service->create($actor, $key, $data);

            if (isset($data['code'])) {
                $this->created[Normaliser::key((string) $data['code'])] = (int) $model->getKey();
            }

            return ['subject_type' => $key, 'subject_id' => (int) $model->getKey(), 'action' => 'created', 'before' => null, 'after' => $this->stringify($data)];
        }

        if ($outcome->action === RowOutcome::UPDATE && $outcome->existingId !== null) {
            $class = StructureKinds::all()[$key]['model'];
            $model = $class::query()->whereKey($outcome->existingId)->lockForUpdate()->firstOrFail();
            $service->update($actor, $model, $data);

            return ['subject_type' => $key, 'subject_id' => (int) $model->getKey(), 'action' => 'updated', 'before' => $this->stringify($outcome->before), 'after' => $this->stringify($data)];
        }

        return null;
    }

    public function finish(ImportBatch $batch, User $actor): void {}

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, mixed>  $values
     */
    private function checkParent(RowOutcome $o, array $cells, array &$values, string $code, ?int $existingId): void
    {
        $parentCell = Normaliser::text($cells['parent'] ?? '');
        $key = Normaliser::key($code);

        if ($parentCell === '') {
            $this->pendingDepth[$key] = $existingId !== null && ! array_key_exists('parent', $cells) ? ($this->depths[$existingId] ?? 0) : 0;

            return;
        }

        $parentKey = Normaliser::key($parentCell);

        if ($parentKey === $key) {
            $o->error('cycle', 'parent', 'A place cannot be inside itself.', $parentCell);

            return;
        }

        [$state, $parentId] = $this->own->find($parentCell);

        if ($state === 'ok' && $parentId !== null) {
            if ($existingId !== null && $this->isInside($parentId, $existingId)) {
                $o->error('cycle', 'parent', 'A place cannot be inside a place within it.', $parentCell);

                return;
            }

            $values['parent_id'] = $parentId;
            $depth = ($this->depths[$parentId] ?? 0) + 1;
        } elseif ($state === 'archived') {
            $o->error('archived_reference', 'parent', 'is archived.', $parentCell);

            return;
        } elseif (isset($this->pendingDepth[$parentKey])) {
            // A place this file creates earlier: its id exists only once it is written, so the row carries its code until then.
            $values['parent_code'] = $parentCell;
            $depth = $this->pendingDepth[$parentKey] + 1;
        } else {
            $o->error('unknown_reference', 'parent', 'is not a known place, and it does not appear earlier in the file. Parents must come first.', $parentCell);

            return;
        }

        if ($depth > Location::MAX_DEPTH) {
            $o->error('too_deep', 'parent', 'Places can be nested '.Location::MAX_DEPTH.' levels deep at most.', $parentCell);

            return;
        }

        $this->pendingDepth[$key] = $depth;
    }

    private function isInside(int $candidate, int $of): bool
    {
        $cursor = $candidate;
        $guard = 0;

        while ($cursor !== null && $guard++ <= Location::MAX_DEPTH + 2) {
            if ($cursor === $of) {
                return true;
            }

            $cursor = $this->parents[$cursor] ?? null;
        }

        return false;
    }

    /** @param  array<string, string>  $cells */
    private function custodianKey(array $cells): string
    {
        return $this->custodianKeys($cells)[0] ?? '';
    }

    /**
     * @param  array<string, string>  $cells
     * @return list<string>
     */
    private function custodianKeys(array $cells): array
    {
        $keys = [];

        foreach (['employee_number', 'email', 'name'] as $field) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell !== '') {
                $keys[] = $cell;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|null>
     */
    private function stringify(array $values): array
    {
        return array_map(fn ($v) => $v === null ? null : (string) $v, $values);
    }
}
