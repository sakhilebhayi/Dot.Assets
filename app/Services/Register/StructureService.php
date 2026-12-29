<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Models\Location;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\BusinessTurn;
use App\Support\StructureKinds;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creates, edits and archives the structure, and writes each change to the audit chain (configuration changes are on the spec's list). */
class StructureService
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, string $kind, array $data): Model
    {
        $class = StructureKinds::all()[$kind]['model'];

        return DB::transaction(function () use ($actor, $class, $data): Model {
            $model = new $class($this->clean($class, $data));

            if ($model instanceof Location) {
                $model->depth = $this->depthFor($model->parent_id);
            }

            $model->save();

            $this->audit->record('structure.created', ['subject' => $model, 'actor' => $actor, 'after' => $this->values($model)]);

            return $model;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, Model $model, array $data): Model
    {
        return BusinessTurn::fresh($model, function () use ($actor, $model, $data): Model {
            $before = $this->values($model);

            $model->fill($this->clean($model::class, $data));

            if ($model instanceof Location) {
                $this->assertNotInsideItself($model);
                $model->depth = $this->depthFor($model->parent_id);
            }

            if ($model->isDirty()) {
                $model->save();

                if ($model instanceof Location) {
                    $this->refreshDepths($model);
                }

                $this->audit->record('structure.updated', ['subject' => $model, 'actor' => $actor, 'before' => $before, 'after' => $this->values($model)]);
            }

            return $model;
        });
    }

    public function archive(User $actor, Model $model, bool $archive = true): void
    {
        BusinessTurn::fresh($model, function () use ($actor, $model, $archive): void {
            if ($archive && $model instanceof Location && Location::query()->where('parent_id', $model->getKey())->whereNull('archived_at')->exists()) {
                throw ValidationException::withMessages(['archive' => 'Archive the places inside it first.']);
            }

            $model->forceFill(['archived_at' => $archive ? now() : null])->save();
            $this->audit->record($archive ? 'structure.archived' : 'structure.restored', ['subject' => $model, 'actor' => $actor, 'after' => ['archived' => $archive ? '1' : '0']]);
        });
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(string $class, array $data): array
    {
        $kind = collect(StructureKinds::all())->first(fn ($k) => $k['model'] === $class);

        return collect(array_intersect_key($data, $kind['fields']))->map(fn ($v) => $v === '' ? null : $v)->all();
    }

    /** @return array<string, string|null> */
    private function values(Model $model): array
    {
        return collect($model->getAttributes())->only(array_keys(collect(StructureKinds::all())->first(fn ($k) => $k['model'] === $model::class)['fields']))->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    private function depthFor(?int $parentId): int
    {
        if ($parentId === null) {
            return 0;
        }

        $depth = (int) Location::query()->whereKey($parentId)->value('depth') + 1;

        if ($depth > Location::MAX_DEPTH) {
            throw ValidationException::withMessages(['parent_id' => 'Places can be nested '.Location::MAX_DEPTH.' levels deep at most.']);
        }

        return $depth;
    }

    private function assertNotInsideItself(Location $location): void
    {
        $cursor = $location->parent_id;
        $guard = 0;

        while ($cursor !== null && $guard++ <= Location::MAX_DEPTH + 1) {
            if ($cursor === $location->getKey()) {
                throw ValidationException::withMessages(['parent_id' => 'A place cannot be inside itself or inside a place within it.']);
            }

            $cursor = Location::query()->whereKey($cursor)->value('parent_id');
        }
    }

    private function refreshDepths(Location $location): void
    {
        foreach (Location::query()->where('parent_id', $location->getKey())->get() as $child) {
            $child->depth = $location->depth + 1;
            $child->save();
            $this->refreshDepths($child);
        }
    }
}
