<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Access\OrganisationBootstrap;
use App\Support\CurrentOrganisation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The register works for a company. A person in a personal workspace has no register: they are told to switch to a company. On a company's first visit its
 * InfoDot owner becomes System Administrator (OrganisationBootstrap); anyone else sees the register only once an administrator gives them a role.
 */
class EnsureOrganisation
{
    public function __construct(private readonly OrganisationBootstrap $bootstrap) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $team = CurrentOrganisation::forUser($user);

        if ($team === null) {
            return response()->view('register.no-company', [], 403);
        }

        $this->bootstrap->ensureOwnerIsAdministrator($user, $team);

        return $next($request);
    }
}
