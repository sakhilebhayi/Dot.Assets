<?php

namespace App\Enums;

/**
 * The roles of spec section 4. A role is a fixed set of permissions plus the kind of scope it needs when it is given to a person:
 * `organisation` roles see the whole company (and may be narrowed to one department or cost centre when assigned), `department` roles must be
 * given a department and `cost_centre` roles a cost centre; they never see anything outside it. The support roles hold no register permission
 * until the support module exists (P6): they can sign in and see the overview, nothing more.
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
        return match ($this) {
            self::SystemAdministrator => Permission::cases(),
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
