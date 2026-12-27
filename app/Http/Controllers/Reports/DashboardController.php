<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Reports\ReportDashboards;
use App\Services\Reports\Trends;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The role-aware dashboards (spec section 15). A dashboard is built only from reports the person may run. */
class DashboardController extends Controller
{
    public function __construct(private readonly ReportDashboards $dashboards, private readonly Trends $trends) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return view('reports.dashboards', ['dashboards' => $this->dashboards->availableTo($user)]);
    }

    public function show(Request $request, string $dashboard): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $built = $this->dashboards->build($dashboard, $user);
        abort_if($built === null, 404);

        return view('reports.dashboard', ['d' => $built, 'trends' => in_array($dashboard, ['executive', 'asset-manager', 'support'], true) ? $this->trends->for($user) : [], 'canGovernance' => app(AccessResolver::class)->can($user, Permission::GovernanceView)]);
    }
}
