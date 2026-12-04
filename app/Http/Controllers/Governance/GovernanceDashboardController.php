<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Services\Governance\GovernanceDashboard;
use Illuminate\Contracts\View\View;

/** The executive governance dashboard (spec section 40). Reached through the `governance.view` permission on its route. */
class GovernanceDashboardController extends GovernanceController
{
    public function __invoke(GovernanceDashboard $dashboard): View
    {
        return view('governance.dashboard', ['d' => $dashboard->summary(), 'tz' => $this->timezone()]);
    }
}
