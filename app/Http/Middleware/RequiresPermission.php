<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `permission:assets.view` on a route: the person must hold a role in the current organisation that grants it. The per-record check (department and
 * cost-centre scope) is the policy's job inside the controller; this is the front door, and the permission-matrix test pins which door each route has.
 */
class RequiresPermission
{
    public function __construct(private readonly AccessResolver $access) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $required = Permission::tryFrom($permission);

        abort_unless($user instanceof User && $required !== null && $this->access->can($user, $required), 403);

        return $next($request);
    }
}
