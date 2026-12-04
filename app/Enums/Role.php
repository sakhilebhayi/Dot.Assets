<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The roles of spec section 4. A role is a fixed set of permissions plus the kind of scope it needs when it is given to a person:
 * `organisation` roles see the whole company (and may be narrowed to one department or cost centre when assigned), `department` roles must be
 * given a department and `cost_centre` roles a cost centre; they never see anything outside it. The support roles hold no register permission
 * until P6; they now hold the support permissions (supportPermissions()) and still nothing in the register.
 */
enum Role: string
{
    case SystemAdministrator = 'system_administrator';
    case AssetManager = 'asset_manager';
    case FinanceManager = 'finance_manager';
    case Auditor = 'auditor';
    case VerificationOfficer = 'verification_officer';
    case DepartmentManager = 'department_manager';
    case CostCentreManager = 'cost_centre_manager';
    case ServiceDesk = 'service_desk';
    case ServiceConsultant = 'service_consultant';
    case ServiceEngineer = 'service_engineer';
    case Executive = 'executive';
    case ReadOnly = 'read_only';

    public function label(): string
    {
        return match ($this) {
            self::SystemAdministrator => 'System Administrator',
            self::AssetManager => 'Asset Manager',
            self::FinanceManager => 'Finance Manager',
            self::Auditor => 'Auditor',
            self::VerificationOfficer => 'Verification Officer',
            self::DepartmentManager => 'Department / User Unit Manager',
            self::CostCentreManager => 'Cost Centre Manager',
            self::ServiceDesk => 'ICT Service Desk',
            self::ServiceConsultant => 'Service Provider Consultant',
            self::ServiceEngineer => 'Service Provider Engineer',
            self::Executive => 'Executive User',
            self::ReadOnly => 'Read-only User',
        };
    }

    /** @return 'organisation'|'department'|'cost_centre' */
    public function scopeKind(): string
    {
        return match ($this) {
            self::DepartmentManager => 'department',
            self::CostCentreManager => 'cost_centre',
            default => 'organisation',
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        if ($this === self::SystemAdministrator) {
            return Permission::cases();
        }

        return [...$this->registerPermissions(), Permission::SupportAccess, ...$this->supportPermissions(), ...$this->governancePermissions(), ...$this->reportPermissions(), ...$this->operationsPermissions(), ...$this->findingPermissions(), ...$this->integrationPermissions()];
    }

    /**
     * Support (P6). Everyone who holds a role can open the support area and see the calls they logged (`support.access`); most can log one. The three support
     * roles are the lines: the service desk (line 1, and it runs the desk, so it also assigns), the consultant (line 2) and the engineer (line 3).
     *
     * @return list<Permission>
     */
    private function supportPermissions(): array
    {
        $work = [Permission::SupportCreate, Permission::SupportView, Permission::SupportWork, Permission::SupportEscalate, Permission::SupportExport, Permission::IncidentsManage, Permission::ProblemsView, Permission::ProblemsManage];

        return match ($this) {
            self::SystemAdministrator => [],
            self::ServiceDesk => [...$work, Permission::SupportAssign],
            self::ServiceConsultant, self::ServiceEngineer => $work,
            self::AssetManager => [Permission::SupportCreate, Permission::SupportView, Permission::SupportExport, Permission::ProblemsView],
            self::Executive => [Permission::SupportCreate, Permission::SupportView, Permission::SupportExport, Permission::ProblemsView],
            self::Auditor => [Permission::SupportView, Permission::SupportExport, Permission::ProblemsView],
            self::FinanceManager, self::VerificationOfficer, self::DepartmentManager, self::CostCentreManager, self::ReadOnly => [Permission::SupportCreate],
        };
    }

    /**
     * Governance (P7): change, release, contracts, timesheets, the quarterly review and the executive dashboard. Who approves a type of change is set per
     * organisation (ChangePolicy); these are only who may be asked. The people who manage and test a release are never the ones who sign it off.
     *
     * @return list<Permission>
     */
    private function governancePermissions(): array
    {
        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager => [
                Permission::ChangesView, Permission::ChangesRequest, Permission::ChangesApprove, Permission::ChangesImplement, Permission::ChangesConfigure,
                Permission::ReleasesView, Permission::ReleasesManage, Permission::ReleasesTest, Permission::ReleasesDeploy,
                Permission::ContractsView, Permission::ContractsManage, Permission::TimesheetsView, Permission::TimesheetsApprove, Permission::TimesheetsExport,
                Permission::ReviewsView, Permission::ReviewsGenerate, Permission::GovernanceView,
            ],
            self::FinanceManager => [
                Permission::ChangesView, Permission::ChangesApprove, Permission::ReleasesView, Permission::ReleasesSignoff, Permission::ContractsView, Permission::ContractsManage,
                Permission::TimesheetsView, Permission::ReviewsView, Permission::GovernanceView,
            ],
            self::Auditor => [
                Permission::ChangesView, Permission::ReleasesView, Permission::ContractsView, Permission::TimesheetsView, Permission::TimesheetsExport,
                Permission::ReviewsView, Permission::GovernanceView,
            ],
            self::Executive => [
                Permission::ChangesView, Permission::ChangesApprove, Permission::ReleasesView, Permission::ReleasesSignoff, Permission::ReleasesDeploy,
                Permission::ContractsView, Permission::TimesheetsView, Permission::ReviewsView, Permission::ReviewsSignoff, Permission::GovernanceView,
            ],
            self::ServiceDesk => [
                Permission::ChangesView, Permission::ChangesRequest, Permission::ReleasesView, Permission::ReleasesTest, Permission::TimesheetsSubmit,
            ],
            self::ServiceConsultant, self::ServiceEngineer => [
                Permission::ChangesView, Permission::ChangesRequest, Permission::ChangesImplement, Permission::ReleasesView, Permission::ReleasesTest,
                Permission::ContractsView, Permission::TimesheetsSubmit,
            ],
            self::DepartmentManager => [Permission::ChangesView, Permission::ChangesRequest, Permission::ReleasesView, Permission::ReleasesTest],
            self::CostCentreManager => [Permission::ChangesView, Permission::ChangesApprove, Permission::ReleasesView],
            self::VerificationOfficer, self::ReadOnly => [Permission::ChangesView],
        };
    }

    /**
     * Reports and dashboards (P8). Everyone with a role can open them; what a report shows is decided by the permission and scope of the data behind it,
     * not by this one (a report names the permission it needs, and a person confined to a department sees only that department's rows).
     *
     * @return list<Permission>
     */
    private function reportPermissions(): array
    {
        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager, self::FinanceManager, self::Auditor => [Permission::ReportsView, Permission::ReportsBuild, Permission::ReportsExport],
            self::Executive => [Permission::ReportsView, Permission::ReportsBuild],
            self::DepartmentManager, self::CostCentreManager => [Permission::ReportsView, Permission::ReportsBuild, Permission::ReportsExport],
            self::VerificationOfficer, self::ServiceDesk, self::ServiceConsultant, self::ServiceEngineer, self::ReadOnly => [Permission::ReportsView],
        };
    }

    /**
     * Operations (P9): maintenance, availability, storage, capacity, backups, notification settings and the security log.
     *
     * @return list<Permission>
     */
    private function operationsPermissions(): array
    {
        $see = [Permission::OperationsView];

        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager => [Permission::MaintenanceView, Permission::MaintenanceManage, Permission::MaintenanceWork, ...$see],
            self::ServiceDesk => [Permission::MaintenanceView, Permission::MaintenanceManage, ...$see],
            self::ServiceConsultant, self::ServiceEngineer => [Permission::MaintenanceView, Permission::MaintenanceWork, ...$see],
            self::Auditor => [Permission::MaintenanceView, Permission::SecurityView, ...$see],
            self::FinanceManager, self::Executive => [Permission::MaintenanceView, ...$see],
            self::DepartmentManager, self::CostCentreManager, self::VerificationOfficer, self::ReadOnly => [Permission::MaintenanceView],
        };
    }

    /**
     * Integration (P11). A token can only ever carry permissions its owner already holds, so making tokens is open to the roles that read or write the register through
     * other systems. Webhooks and scheduled imports send data out and pull files in, so setting them up (integrations.manage) stays with the System Administrator.
     *
     * @return list<Permission>
     */
    private function integrationPermissions(): array
    {
        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager, self::FinanceManager, self::Auditor => [Permission::IntegrationsView, Permission::IntegrationsTokens],
            self::Executive => [Permission::IntegrationsView],
            default => [],
        };
    }

    /**
     * Search, documents and automation (P10). Everyone with a role may search and open the document library, but what they find is cut down by what they may see: a
     * document is as visible as the thing it is attached to, and a search result is only shown for areas the person's role covers.
     *
     * @return list<Permission>
     */
    private function findingPermissions(): array
    {
        $see = [Permission::SearchUse, Permission::DocumentsView];

        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager => [...$see, Permission::DocumentsUpload, Permission::DocumentsManage, Permission::AutomationView, Permission::AutomationManage],
            self::ServiceDesk => [...$see, Permission::DocumentsUpload, Permission::DocumentsManage, Permission::AutomationView],
            self::ServiceConsultant, self::ServiceEngineer, self::VerificationOfficer, self::FinanceManager => [...$see, Permission::DocumentsUpload],
            self::Auditor, self::Executive => [...$see, Permission::AutomationView],
            self::DepartmentManager, self::CostCentreManager, self::ReadOnly => $see,
        };
    }

    /** @return list<Permission> */
    private function registerPermissions(): array
    {
        return match ($this) {
            self::SystemAdministrator => [],
            self::AssetManager => [
                Permission::AssetsView, Permission::AssetsCreate, Permission::AssetsUpdate, Permission::AssetsArchive, Permission::AssetsTransition,
                Permission::AssetsApprove, Permission::AssetsExport, Permission::ApprovalsView, Permission::StructureView, Permission::StructureManage,
                Permission::ImportsView, Permission::ImportsUpload, Permission::ImportsApprove, Permission::ImportsRollback, Permission::QualityView,
                Permission::VerificationView, Permission::VerificationManage, Permission::VerificationReview, Permission::VerificationReport,
                Permission::ReconciliationView, Permission::ReconciliationRun, Permission::ReconciliationWork, Permission::ReconciliationDecide, Permission::ReconciliationExport,
                Permission::MovementsView, Permission::MovementsRequest, Permission::MovementsApprove, Permission::MovementsReceive, Permission::MovementsExport, Permission::ConditionsView, Permission::ConditionsAssess, Permission::ConditionsConfigure, Permission::DisposalsView, Permission::DisposalsRequest, Permission::DisposalsApprove, Permission::DisposalsComplete, Permission::DisposalsExport,
            ],
            self::FinanceManager => [
                Permission::AssetsView, Permission::AssetsApprove, Permission::AssetsExport, Permission::ApprovalsView, Permission::StructureView,
                Permission::ImportsView, Permission::ImportsApprove, Permission::QualityView, Permission::VerificationView, Permission::VerificationReport,
                Permission::ReconciliationView, Permission::ReconciliationRun, Permission::ReconciliationWork, Permission::ReconciliationDecide, Permission::ReconciliationExport, Permission::ReconciliationSignoff, Permission::ReconciliationConfigure,
                Permission::MovementsView, Permission::ConditionsView, Permission::DisposalsView, Permission::DisposalsApproveFinance, Permission::DisposalsExport,
            ],
            self::Auditor => [
                Permission::AssetsView, Permission::AssetsExport, Permission::ApprovalsView, Permission::StructureView,
                Permission::AuditView, Permission::AuditExport, Permission::AuditVerify, Permission::AccessView, Permission::ImportsView, Permission::QualityView,
                Permission::VerificationView, Permission::VerificationReport, Permission::ReconciliationView, Permission::ReconciliationExport,
                Permission::MovementsView, Permission::MovementsExport, Permission::ConditionsView, Permission::DisposalsView, Permission::DisposalsExport,
            ],
            self::VerificationOfficer => [Permission::AssetsView, Permission::StructureView, Permission::VerificationView, Permission::VerificationPerform, Permission::MovementsView, Permission::MovementsReceive, Permission::ConditionsView, Permission::ConditionsAssess],
            self::DepartmentManager => [
                Permission::AssetsView, Permission::AssetsUpdate, Permission::AssetsTransition, Permission::AssetsExport, Permission::StructureView,
                Permission::MovementsView, Permission::MovementsRequest, Permission::MovementsReceive, Permission::ConditionsView, Permission::ConditionsAssess, Permission::DisposalsView, Permission::DisposalsRequest,
            ],
            self::CostCentreManager => [
                Permission::AssetsView, Permission::AssetsApprove, Permission::AssetsExport, Permission::ApprovalsView, Permission::StructureView,
                Permission::MovementsView, Permission::MovementsApprove, Permission::ConditionsView, Permission::DisposalsView, Permission::DisposalsApprove,
            ],
            self::Executive => [Permission::AssetsView, Permission::AssetsExport, Permission::StructureView, Permission::QualityView, Permission::VerificationView, Permission::VerificationReport, Permission::ReconciliationView, Permission::MovementsView, Permission::ConditionsView, Permission::DisposalsView],
            self::ReadOnly => [Permission::AssetsView, Permission::StructureView, Permission::MovementsView, Permission::ConditionsView, Permission::DisposalsView],
            self::ServiceDesk, self::ServiceConsultant, self::ServiceEngineer => [],
        };
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
