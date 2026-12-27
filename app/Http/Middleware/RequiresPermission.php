<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `permission:assets.view` on a route: the person must hold a role in the current organisation that grants it. The per-record check (department and
 * cost-centre scope) is the policy's job inside the controller; `permission:x,organisation` additionally needs a role that covers the whole company (not one narrowed to a department or cost centre); this is the front door, and the permission-matrix test pins which door each route has.
 */
class RequiresPermission
{
    public function __construct(private readonly AccessResolver $access) {}

    public function handle(Request $request, Closure $next, string $permission, string $scope = ''): Response
    {
        $user = $request->user();
        $required = Permission::tryFrom($permission);

        if (! ($user instanceof User && $required !== null && ($scope === 'organisation' ? $this->access->canAcrossOrganisation($user, $required) : $this->access->can($user, $required)))) {
            abort(403, $user instanceof User && $required !== null ? $this->words($required, $scope === 'organisation' || $required->isOrganisationWide()) : '');
        }

        return $next($request);
    }

    /** Plain words for the refusal page: what the page needs and which roles carry it, so the person knows what to ask for (EA round 2). */
    private function words(Permission $required, bool $wholeCompany): string
    {
        $roles = collect(Role::cases())->filter(fn (Role $role) => $role->grants($required) && ($role->scopeKind() === 'organisation'))->map(fn (Role $role) => $role->label())->values();
        $needs = 'This page needs the permission "'.$required->label().'"'.($wholeCompany ? ', held for the whole company (not for one department or cost centre)' : '').'.';

        return $needs.($roles->isEmpty() ? '' : ' Roles that carry it: '.$roles->implode(', ').'.').' Ask a System Administrator of your company.';
    }
}
