<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Services\Register\StructureService;
use App\Support\RegisterOptions;
use App\Support\StructureKinds;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Departments, cost centres, locations, categories and custodians: one controller, driven by StructureKinds. */
class StructureController extends Controller
{
    public function __construct(private readonly StructureService $service) {}

    public function index(Request $request, string $kind): View
    {
        $spec = $this->spec($kind);
        $model = $spec['model'];
        Gate::authorize('viewAny', $model);

        $archived = $request->boolean('archived');
        $rows = $model::query()->when(
            $archived,
            fn ($q) => $q->whereNotNull('archived_at'),
            fn ($q) => $q->whereNull('archived_at'),
        )->orderBy($kind === 'custodians' ? 'name' : (in_array($kind, ['categories']) ? 'name' : 'code'))->paginate((int) config('assets.per_page'))->withQueryString();

        return view('register.structure.index', ['kind' => $kind, 'spec' => $spec, 'rows' => $rows, 'archived' => $archived, 'kinds' => StructureKinds::all(), 'canManage' => $request->user()->can('create', $model)]);
    }

    public function create(string $kind): View
    {
        $spec = $this->spec($kind);
        Gate::authorize('create', $spec['model']);

        return view('register.structure.form', ['kind' => $kind, 'spec' => $spec, 'row' => new $spec['model'], 'options' => $this->options($kind)]);
    }

    public function store(Request $request, string $kind): RedirectResponse
    {
        $spec = $this->spec($kind);
        Gate::authorize('create', $spec['model']);

        $this->service->create($request->user(), $kind, $request->validate(StructureKinds::rules($kind)));

        return redirect()->route('structure.index', $kind)->with('status', $spec['singular'].' added.');
    }

    public function edit(string $kind, int $id): View
    {
        $spec = $this->spec($kind);
        $row = $this->row($spec, $id);
        Gate::authorize('update', $row);

        return view('register.structure.form', ['kind' => $kind, 'spec' => $spec, 'row' => $row, 'options' => $this->options($kind, $row)]);
    }

    public function update(Request $request, string $kind, int $id): RedirectResponse
    {
        $spec = $this->spec($kind);
        $row = $this->row($spec, $id);
        Gate::authorize('update', $row);

        $this->service->update($request->user(), $row, $request->validate(StructureKinds::rules($kind, $id)));

        return redirect()->route('structure.index', $kind)->with('status', $spec['singular'].' saved.');
    }

    public function archive(Request $request, string $kind, int $id): RedirectResponse
    {
        $spec = $this->spec($kind);
        $row = $this->row($spec, $id);
        Gate::authorize('archive', $row);

        $this->service->archive($request->user(), $row, true);

        return redirect()->route('structure.index', $kind)->with('status', $spec['singular'].' archived.');
    }

    public function restore(Request $request, string $kind, int $id): RedirectResponse
    {
        $spec = $this->spec($kind);
        $row = $this->row($spec, $id);
        Gate::authorize('archive', $row);

        $this->service->archive($request->user(), $row, false);

        return redirect()->route('structure.index', ['kind' => $kind, 'archived' => 1])->with('status', $spec['singular'].' restored.');
    }

    /** @return array{model: class-string<Model>, label: string, singular: string, icon: string, columns: array<string, string>, fields: array<string, array<string, mixed>>} */
    private function spec(string $kind): array
    {
        return StructureKinds::find($kind) ?? abort(404);
    }

    /** @param  array{model: class-string<Model>}  $spec */
    private function row(array $spec, int $id): Model
    {
        return $spec['model']::query()->findOrFail($id);
    }

    /** @return array<string, array<int, string>> */
    private function options(string $kind, ?Model $row = null): array
    {
        $options = ['departments' => RegisterOptions::departments(), 'locations' => RegisterOptions::locations()];

        if ($row instanceof Location) {
            unset($options['locations'][$row->getKey()]);
        }

        return $options;
    }
}
