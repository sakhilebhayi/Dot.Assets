<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The signed-in overview. It shows only what exists: the people in the company the person is working in and when they last signed in through
 * InfoDot. The register's own counts arrive with the register (docs/ROADMAP.md, P1); until then the page says so instead of printing zeros as if they were results.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $team = $user?->currentTeam;

        $people = $team ? 1 + (int) DB::table('team_user')->where('team_id', $team->getKey())->count() : 0;

        return view('dashboard', [
            'user' => $user,
            'team' => $team,
            'people' => $people,
            'signedInAt' => $user?->infodot_signed_in_at,
        ]);
    }
}
