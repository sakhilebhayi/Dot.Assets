<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Role;
use App\Models\User;
use App\Services\Access\AccessResolver;

/**
 * The role-aware dashboards (spec section 15). Every figure is a grouped run of a catalogue report, so a dashboard can only ever show what the same person
 * could open as a report: the same permission, organisation and department or cost-centre scope apply, and a widget the person may not run is simply not
 * there. A dashboard is "for" the roles listed, but anyone allowed to run enough of its reports may open it.
 */
class ReportDashboards
{
    public function __construct(private readonly ReportCatalogue $catalogue, private readonly ReportRunner $runner, private readonly AccessResolver $access) {}

    /**
     * @return array<string, array{label: string, lead: string, roles: list<Role>, widgets: list<array<string, mixed>>}>
     */
    public function definitions(): array
    {
        return [
            'executive' => [
                'label' => 'Executive',
                'lead' => 'Where the estate and the service stand, counted from the records.',
                'roles' => [Role::Executive],
                'widgets' => [
                    ['title' => 'Assets by condition', 'report' => 'assets', 'group' => 'condition'],
                    ['title' => 'Open reconciliation cases by difference', 'report' => 'exceptions', 'group' => 'class', 'filters' => ['status' => 'open']],
                    ['title' => 'Verification results', 'report' => 'verification', 'group' => 'outcome'],
                    ['title' => 'Support calls by state', 'report' => 'support', 'group' => 'status'],
                    ['title' => 'Changes by outcome', 'report' => 'changes', 'group' => 'outcome'],
                ],
            ],
            'asset-manager' => [
                'label' => 'Asset manager',
                'lead' => 'The register, what is moving and what is leaving it.',
                'roles' => [Role::AssetManager, Role::DepartmentManager, Role::CostCentreManager, Role::SystemAdministrator],
                'widgets' => [
                    ['title' => 'Assets by status', 'report' => 'assets', 'group' => 'status'],
                    ['title' => 'Assets by department', 'report' => 'assets', 'group' => 'department'],
                    ['title' => 'Assets by category', 'report' => 'assets', 'group' => 'category'],
                    ['title' => 'Assets by lifecycle stage', 'report' => 'assets', 'group' => 'lifecycle'],
                    ['title' => 'Movements by state', 'report' => 'movements', 'group' => 'status'],
                    ['title' => 'Disposals by state', 'report' => 'disposals', 'group' => 'status'],
                    ['title' => 'Assets with no custodian', 'report' => 'quality', 'group' => 'no_custodian'],
                ],
            ],
            'finance' => [
                'label' => 'Finance',
                'lead' => 'What the register is worth, where it disagrees with the books, and what disposals brought in.',
                'roles' => [Role::FinanceManager, Role::Auditor],
                'widgets' => [
                    ['title' => 'Cost of assets by category', 'report' => 'assets', 'group' => 'category', 'sum' => 'acquisition_cost'],
                    ['title' => 'Current value by department', 'report' => 'assets', 'group' => 'department', 'sum' => 'current_value'],
                    ['title' => 'Reconciliation cases by difference', 'report' => 'exceptions', 'group' => 'class'],
                    ['title' => 'Reconciliation cases by state', 'report' => 'exceptions', 'group' => 'status'],
                    ['title' => 'Disposal proceeds by method', 'report' => 'disposals', 'group' => 'method', 'sum' => 'proceeds'],
                ],
            ],
            'verification' => [
                'label' => 'Verification',
                'lead' => 'What the field work found, and what is left to decide.',
                'roles' => [Role::VerificationOfficer],
                'widgets' => [
                    ['title' => 'Results by outcome', 'report' => 'verification', 'group' => 'outcome'],
                    ['title' => 'Results by project', 'report' => 'verification', 'group' => 'project'],
                    ['title' => 'Discrepancies by kind', 'report' => 'discrepancies', 'group' => 'type'],
                    ['title' => 'Discrepancies by state', 'report' => 'discrepancies', 'group' => 'status'],
                    ['title' => 'Assets never verified', 'report' => 'quality', 'group' => 'never_verified'],
                ],
            ],
            'support' => [
                'label' => 'Support',
                'lead' => 'The calls, the targets and the time spent.',
                'roles' => [Role::ServiceDesk, Role::ServiceConsultant, Role::ServiceEngineer],
                'widgets' => [
                    ['title' => 'Calls by state', 'report' => 'support', 'group' => 'status'],
                    ['title' => 'Calls by priority', 'report' => 'support', 'group' => 'priority'],
                    ['title' => 'Calls by category', 'report' => 'support', 'group' => 'category'],
                    ['title' => 'Calls that missed the answer target', 'report' => 'support', 'group' => 'response_missed'],
                    ['title' => 'Calls that missed the fix target', 'report' => 'support', 'group' => 'resolution_missed'],
                    ['title' => 'Hours recorded by activity', 'report' => 'timesheets', 'group' => 'activity', 'sum' => 'hours'],
                ],
            ],
        ];
    }

    /**
     * The dashboards this person may open: those with at least one widget they can run. The ones made for a role they hold come first.
     *
     * @return list<array{key: string, label: string, lead: string, mine: bool, widgets: int}>
     */
    public function availableTo(User $user): array
    {
        $held = $this->access->assignments($user)->map(fn ($a) => $a->role->value)->all();
        $out = [];

        foreach ($this->definitions() as $key => $dashboard) {
            $runnable = count(array_filter($dashboard['widgets'], fn (array $w) => $this->runnable($user, $w)));

            if ($runnable > 0) {
                $out[] = ['key' => $key, 'label' => $dashboard['label'], 'lead' => $dashboard['lead'], 'mine' => count(array_intersect(array_map(fn (Role $r) => $r->value, $dashboard['roles']), $held)) > 0, 'widgets' => $runnable];
            }
        }

        usort($out, fn ($a, $b) => [$b['mine'], $a['label']] <=> [$a['mine'], $b['label']]);

        return $out;
    }

    /**
     * The widgets of one dashboard with their data, for a person (null when the dashboard does not exist or none of it is theirs).
     *
     * @return array{key: string, label: string, lead: string, widgets: list<array<string, mixed>>}|null
     */
    public function build(string $key, User $user): ?array
    {
        $dashboard = $this->definitions()[$key] ?? null;

        if ($dashboard === null) {
            return null;
        }

        $widgets = [];

        foreach ($dashboard['widgets'] as $widget) {
            if ($this->runnable($user, $widget)) {
                $widgets[] = $this->widget($user, $widget);
            }
        }

        return $widgets === [] ? null : ['key' => $key, 'label' => $dashboard['label'], 'lead' => $dashboard['lead'], 'widgets' => $widgets];
    }

    /** @param  array<string, mixed>  $widget */
    private function runnable(User $user, array $widget): bool
    {
        $definition = $this->catalogue->find((string) $widget['report']);

        return $definition !== null && $this->runner->canRun($user, $definition);
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    private function widget(User $user, array $widget): array
    {
        $definition = $this->catalogue->find((string) $widget['report']);
        $sum = isset($widget['sum']) ? (string) $widget['sum'] : null;
        $columns = array_values(array_filter([(string) $widget['group'], $sum]));
        $spec = ReportSpec::fromInput($definition, ['group' => $widget['group'], 'columns' => $columns, 'filters' => $widget['filters'] ?? []]);
        $result = $this->runner->grouped($definition, $spec, $user);
        $rows = [];

        foreach ($result['rows'] as $row) {
            $rows[] = [
                'label' => $row['label'],
                'value' => $sum !== null ? (float) ($row['numbers'][0] ?? 0) : (float) $row['count'],
                'shown' => $sum !== null ? (string) ($row['sums'][0] ?? '') : number_format($row['count'], 0, '.', ' '),
                'count' => $row['count'],
            ];
        }

        return [
            'title' => (string) $widget['title'],
            'unit' => $sum !== null ? (string) $definition->column($sum)?->label : 'Rows',
            'group' => $result['label'],
            'rows' => $rows,
            'truncated' => $result['truncated'],
            'report' => $definition->key(),
            'query' => $spec->toQuery(),
            'reportLabel' => $definition->label(),
        ];
    }
}
