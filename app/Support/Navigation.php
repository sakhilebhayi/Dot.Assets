<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Throwable;

/**
 * The navigation as data. Each item names the route it wants (`route`), the icon, and which route names mark it as the current page
 * (`match`). The layouts render these through Shell::first(), so an unregistered route gives href="#" and data-pending-route, never an exception.
 */
final class Navigation
{
    /** @return list<array{label: string, route: string, alt?: list<string>, icon: string, match: list<string>}> */
    public static function desk(): array
    {
        $items = [['label' => 'Overview', 'route' => 'dashboard', 'icon' => 'home', 'match' => ['dashboard']]];

        foreach (self::register() as $item) {
            $items[] = $item;
        }

        $items[] = ['label' => 'Your notices', 'route' => 'account.notifications', 'icon' => 'bell', 'match' => ['account.notifications*']];
        $items[] = ['label' => 'Profile and security', 'route' => 'profile.show', 'icon' => 'user', 'match' => ['profile.*', 'teams.*', 'api-tokens.*']];

        return self::grouped($items);
    }

    /** The rail's sections, in order (EA round 2: a flat list of thirty destinations is hard to scan). The label is what a screen reader hears too. */
    public const GROUPS = [
        'Overview' => ['Overview'],
        'Register' => ['Search', 'Asset register', 'Approvals', 'Verification', 'Reconciliation', 'Movements', 'Condition', 'Disposals', 'Documents', 'Imports', 'Data quality', 'Structure'],
        'Service' => ['Support', 'Incidents', 'Problems', 'Maintenance'],
        'Governance' => ['Governance', 'Changes', 'Releases', 'Contracts', 'Timesheets', 'SLA reviews'],
        'Insight' => ['Reports', 'Dashboards'],
        'Administration' => ['Automation', 'Integrations', 'Operations', 'Access', 'Audit trail'],
        'You' => ['Your notices', 'Profile and security'],
    ];

    /**
     * Put each item in its section and the sections in order; an item no section names keeps its place at the end of the last one (a new page is never lost).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function grouped(array $items): array
    {
        $byLabel = [];

        foreach (self::GROUPS as $group => $labels) {
            foreach ($labels as $label) {
                $byLabel[$label] = $group;
            }
        }

        $out = [];

        foreach (array_keys(self::GROUPS) as $group) {
            foreach ($items as $item) {
                if (($byLabel[$item['label']] ?? 'Administration') === $group) {
                    $out[] = $item + ['group' => $group];
                }
            }
        }

        return $out;
    }

    /**
     * The register's pages this person may open (their role decides). Empty for a signed-out visitor, for a personal workspace and when the database cannot be reached,
     * so the shell always renders.
     *
     * @return list<array{label: string, route: string, icon: string, match: list<string>}>
     */
    public static function register(): array
    {
        try {
            $user = request()->user();

            if (! $user instanceof User || CurrentOrganisation::id() === null) {
                return [];
            }

            $access = app(AccessResolver::class);
            $can = fn (Permission $p) => $access->can($user, $p);
            $items = [];

            if ($can(Permission::SearchUse)) {
                $items[] = ['label' => 'Search', 'route' => 'search.index', 'icon' => 'search', 'match' => ['search.*']];
            }

            if ($can(Permission::AssetsView)) {
                $items[] = ['label' => 'Asset register', 'route' => 'assets.index', 'icon' => 'box', 'match' => ['assets.*']];
                $items[] = ['label' => 'Approvals', 'route' => 'approvals.index', 'icon' => 'check-circle', 'match' => ['approvals.*']];
            }

            if ($can(Permission::VerificationView)) {
                $items[] = ['label' => 'Verification', 'route' => 'verification.index', 'icon' => 'scan', 'match' => ['verification.*']];
            }

            if ($can(Permission::ReconciliationView)) {
                $items[] = ['label' => 'Reconciliation', 'route' => 'reconciliation.index', 'icon' => 'receipt', 'match' => ['reconciliation.*']];
            }

            if ($can(Permission::MovementsView)) {
                $items[] = ['label' => 'Movements', 'route' => 'movements.index', 'icon' => 'truck', 'match' => ['movements.*']];
            }

            if ($can(Permission::ConditionsView)) {
                $items[] = ['label' => 'Condition', 'route' => 'conditions.index', 'icon' => 'sliders', 'match' => ['conditions.*']];
            }

            if ($can(Permission::DisposalsView)) {
                $items[] = ['label' => 'Disposals', 'route' => 'disposals.index', 'icon' => 'return', 'match' => ['disposals.*']];
            }

            if ($can(Permission::SupportAccess)) {
                $items[] = ['label' => 'Support', 'route' => 'support.index', 'icon' => 'help', 'match' => ['support.*']];
            }

            if ($can(Permission::SupportView)) {
                $items[] = ['label' => 'Incidents', 'route' => 'incidents.index', 'icon' => 'alert-triangle', 'match' => ['incidents.*']];
            }

            if ($can(Permission::ProblemsView)) {
                $items[] = ['label' => 'Problems', 'route' => 'problems.index', 'icon' => 'flag', 'match' => ['problems.*']];
            }

            if ($can(Permission::GovernanceView)) {
                $items[] = ['label' => 'Governance', 'route' => 'governance.index', 'icon' => 'star', 'match' => ['governance.*']];
            }

            if ($can(Permission::ChangesView)) {
                $items[] = ['label' => 'Changes', 'route' => 'changes.index', 'icon' => 'edit', 'match' => ['changes.*']];
            }

            if ($can(Permission::ReleasesView)) {
                $items[] = ['label' => 'Releases', 'route' => 'releases.index', 'icon' => 'package-check', 'match' => ['releases.*']];
            }

            if ($can(Permission::ContractsView)) {
                $items[] = ['label' => 'Contracts', 'route' => 'contracts.index', 'icon' => 'card', 'match' => ['contracts.*']];
            }

            if ($can(Permission::TimesheetsSubmit)) {
                $items[] = ['label' => 'Timesheets', 'route' => 'timesheets.index', 'icon' => 'hourglass', 'match' => ['timesheets.*']];
            } elseif ($can(Permission::TimesheetsView)) {
                $items[] = ['label' => 'Timesheets', 'route' => 'timesheets.team', 'icon' => 'hourglass', 'match' => ['timesheets.*']];
            }

            if ($can(Permission::ReviewsView)) {
                $items[] = ['label' => 'SLA reviews', 'route' => 'reviews.index', 'icon' => 'calendar', 'match' => ['reviews.*']];
            }

            if ($can(Permission::ReportsView)) {
                $items[] = ['label' => 'Reports', 'route' => 'reports.index', 'icon' => 'list', 'match' => ['reports.*']];
                $items[] = ['label' => 'Dashboards', 'route' => 'dashboards.index', 'icon' => 'chart', 'match' => ['dashboards.*']];
            }

            if ($can(Permission::DocumentsView)) {
                $items[] = ['label' => 'Documents', 'route' => 'documents.index', 'icon' => 'list', 'match' => ['documents.*']];
            }

            if ($can(Permission::AutomationView)) {
                $items[] = ['label' => 'Automation', 'route' => 'automation.index', 'icon' => 'hourglass', 'match' => ['automation.*']];
            }

            if ($can(Permission::IntegrationsView)) {
                $items[] = ['label' => 'Integrations', 'route' => 'integrations.index', 'icon' => 'sliders', 'match' => ['integrations.*', 'webhooks.*', 'sources.*']];
            }

            if ($can(Permission::MaintenanceView)) {
                $items[] = ['label' => 'Maintenance', 'route' => 'maintenance.index', 'icon' => 'sliders', 'match' => ['maintenance.*']];
            }

            if ($can(Permission::OperationsView)) {
                $items[] = ['label' => 'Operations', 'route' => 'operations.index', 'icon' => 'shield-check', 'match' => ['operations.*']];
            }

            if ($can(Permission::ImportsView)) {
                $items[] = ['label' => 'Imports', 'route' => 'imports.index', 'icon' => 'upload', 'match' => ['imports.*']];
            }

            if ($can(Permission::QualityView)) {
                $items[] = ['label' => 'Data quality', 'route' => 'quality.index', 'icon' => 'chart', 'match' => ['quality.*']];
            }

            if ($can(Permission::StructureView)) {
                $items[] = ['label' => 'Structure', 'route' => 'structure.home', 'icon' => 'building', 'match' => ['structure.*']];
            }

            if ($can(Permission::AccessView)) {
                $items[] = ['label' => 'Access', 'route' => 'access.index', 'icon' => 'shield-check', 'match' => ['access.*']];
            }

            if ($can(Permission::AuditView)) {
                $items[] = ['label' => 'Audit trail', 'route' => 'audit.index', 'icon' => 'clock', 'match' => ['audit.*']];
            }

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Footer columns: the real legal routes.
     *
     * @return list<array{title: string, links: list<array{label: string, route: string, alt?: list<string>}>}>
     */
    public static function footer(): array
    {
        return [
            ['title' => 'Legal', 'links' => [
                ['label' => 'Privacy policy', 'route' => 'policy.show'],
                ['label' => 'Terms of service', 'route' => 'terms.show'],
                ['label' => 'Cookie policy', 'route' => 'cookies'],
            ]],
        ];
    }

    /**
     * The InfoDot uuid of the company the platform switcher is drawn for: the signed-in person's current company, resolved the way the
     * entitlement check resolves it. A personal workspace, a team InfoDot does not know, and any failure give null.
     */
    public static function switcherCompany(?object $user = null): ?string
    {
        try {
            $user ??= request()->user();
            $team = $user?->currentTeam;

            if (! $team || $team->personal_team || blank($team->infodot_team_uuid)) {
                return null;
            }

            return (string) $team->infodot_team_uuid;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The signed-in user, for the account menu. Safe when the database is down.
     *
     * @return array{user: ?object}
     */
    public static function viewer(): array
    {
        $user = null;

        try {
            $user = request()->user();
        } catch (Throwable) {
            // The shell must render with the session or database down.
        }

        return ['user' => $user];
    }
}
