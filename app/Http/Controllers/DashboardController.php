<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ApprovalStatus;
use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\OrganisationBootstrap;
use App\Support\CurrentOrganisation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The signed-in overview. It counts only what exists and only what the person may see: the assets in their scope, the requests that wait for their decision, the
 * ones they made that still wait, and the people in the company. A person with no role, or in a personal workspace, sees no register figures at all.
 *
 * Sign-in lands here, so the company owner's first visit is where they become System Administrator (OrganisationBootstrap, the same step the register
 * pages run). Without it the owner saw no register links and had no way in.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, AccessResolver $access, ApprovalGuard $guard, OrganisationBootstrap $bootstrap): View
    {
        $user = $request->user();

        if ($user instanceof User && ($company = CurrentOrganisation::forUser($user)) !== null) {
            $bootstrap->ensureOwnerIsAdministrator($user, $company);
        }
        /** @var Team|null $team */
        $team = $user?->currentTeam;
        // The headcount is a fact about the whole company: a role narrowed to a department is not shown it.
        $wholeCompany = $user instanceof User && ($team === null || $team->personal_team || $access->canAcrossOrganisation($user, Permission::AssetsView) || ! $access->assignments($user)->isNotEmpty() || CurrentOrganisation::id() === null);
        $people = $team && $wholeCompany ? 1 + (int) DB::table('team_user')->where('team_id', $team->getKey())->count() : null;

        $register = null;

        if ($user instanceof User && CurrentOrganisation::id() !== null && $access->can($user, Permission::AssetsView)) {
            $waiting = ApprovalRequest::query()->with('asset')->where('status', ApprovalStatus::Pending->value)->where('proposed_by', '!=', $user->getKey())
                ->whereIn('asset_id', Asset::query()->visibleTo($user)->select('assets.id'))->limit(200)->get()
                ->filter(fn (ApprovalRequest $r) => $guard->canDecide($user, $r))->count();

            $register = [
                'assets' => Asset::query()->visibleTo($user)->notArchived()->where('pending_approval', false)->count(),
                'forDecision' => $waiting,
                'mine' => ApprovalRequest::query()->where('status', ApprovalStatus::Pending->value)->where('proposed_by', $user->getKey())->count(),
            ];
        }

        return view('dashboard', [
            'user' => $user, 'team' => $team, 'people' => $people, 'signedInAt' => $user?->infodot_signed_in_at, 'register' => $register,
            'hasRole' => $user instanceof User && CurrentOrganisation::id() !== null && $access->assignments($user)->isNotEmpty(),
        ]);
    }
}
