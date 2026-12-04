<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\RoleAssignments;
use App\Support\CurrentOrganisation;
use App\Support\RegisterOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Who holds which role in this company. InfoDot decides who is in the company; this page decides what they may do in the register. */
class AccessController extends Controller
{
    public function __construct(private readonly RoleAssignments $assignments) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', RoleAssignment::class);

        $team = Team::query()->findOrFail(CurrentOrganisation::id());
        $people = $team->allUsers()->sortBy('name')->values();
        $held = RoleAssignment::query()->with(['department:id,name', 'costCentre:id,code,name'])->orderBy('id')->get()->groupBy('user_id');

        return view('register.access.index', [
            'people' => $people, 'held' => $held, 'roles' => Role::cases(), 'departments' => RegisterOptions::departments(), 'costCentres' => RegisterOptions::costCentres(),
            'canManage' => $request->user()->can('create', RoleAssignment::class),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', RoleAssignment::class);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['required', Rule::enum(Role::class)],
            'department_id' => ['nullable', 'integer'],
            'cost_centre_id' => ['nullable', 'integer'],
        ]);

        $this->assignments->assign(
            $request->user(), User::query()->findOrFail($data['user_id']), Role::from($data['role']),
            isset($data['department_id']) ? (int) $data['department_id'] : null, isset($data['cost_centre_id']) ? (int) $data['cost_centre_id'] : null,
        );

        return redirect()->route('access.index')->with('status', 'Role given.');
    }

    public function destroy(Request $request, int $assignment): RedirectResponse
    {
        $model = RoleAssignment::query()->findOrFail($assignment);
        Gate::authorize('delete', $model);

        $this->assignments->revoke($request->user(), $model);

        return redirect()->route('access.index')->with('status', 'Role taken away.');
    }
}
