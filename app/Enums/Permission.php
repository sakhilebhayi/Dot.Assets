<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The fixed catalogue of what a person can be allowed to do (spec section 4). Roles are sets of these (Role::permissions()); nothing else grants
 * access. Adding a case here means classifying it in a role and in tests/Feature/Access/PermissionMatrixTest.php (the golden file), or the suite fails.
 */
enum Permission: string
{
    case AssetsView = 'assets.view';
    case AssetsCreate = 'assets.create';
    case AssetsUpdate = 'assets.update';
    case AssetsArchive = 'assets.archive';
    case AssetsTransition = 'assets.transition';
    case AssetsApprove = 'assets.approve';
    case AssetsExport = 'assets.export';
    case ApprovalsView = 'approvals.view';
    case StructureView = 'structure.view';
    case StructureManage = 'structure.manage';
    case AccessView = 'access.view';
    case AccessManage = 'access.manage';
    case AuditView = 'audit.view';
    case AuditExport = 'audit.export';
    case AuditVerify = 'audit.verify';
    case ImportsView = 'imports.view';
    case ImportsUpload = 'imports.upload';
    case ImportsApprove = 'imports.approve';
    case ImportsRollback = 'imports.rollback';
    case QualityView = 'quality.view';
    case VerificationView = 'verification.view';
    case VerificationManage = 'verification.manage';
    case VerificationPerform = 'verification.perform';
    case VerificationReview = 'verification.review';
    case VerificationReport = 'verification.report';
    case ReconciliationView = 'reconciliation.view';
    case ReconciliationRun = 'reconciliation.run';
    case ReconciliationWork = 'reconciliation.work';
    case ReconciliationDecide = 'reconciliation.decide';
    case ReconciliationSignoff = 'reconciliation.signoff';
    case ReconciliationConfigure = 'reconciliation.configure';
    case ReconciliationExport = 'reconciliation.export';
    case MovementsView = 'movements.view';
    case MovementsRequest = 'movements.request';
    case MovementsApprove = 'movements.approve';
    case MovementsReceive = 'movements.receive';
    case MovementsExport = 'movements.export';
    case ConditionsView = 'conditions.view';
    case ConditionsAssess = 'conditions.assess';
    case ConditionsConfigure = 'conditions.configure';
    case DisposalsView = 'disposals.view';
    case DisposalsRequest = 'disposals.request';
    case DisposalsApprove = 'disposals.approve';
    case DisposalsApproveFinance = 'disposals.approve_finance';
    case DisposalsComplete = 'disposals.complete';
    case DisposalsExport = 'disposals.export';
    case SupportAccess = 'support.access';
    case SupportCreate = 'support.create';
    case SupportView = 'support.view';
    case SupportWork = 'support.work';
    case SupportAssign = 'support.assign';
    case SupportEscalate = 'support.escalate';
    case SupportExport = 'support.export';
    case SupportConfigure = 'support.configure';
    case IncidentsManage = 'incidents.manage';
    case ProblemsView = 'problems.view';
    case ProblemsManage = 'problems.manage';
    case ChangesView = 'changes.view';
    case ChangesRequest = 'changes.request';
    case ChangesApprove = 'changes.approve';
    case ChangesImplement = 'changes.implement';
    case ChangesConfigure = 'changes.configure';
    case ReleasesView = 'releases.view';
    case ReleasesManage = 'releases.manage';
    case ReleasesTest = 'releases.test';
    case ReleasesSignoff = 'releases.signoff';
    case ReleasesDeploy = 'releases.deploy';
    case ContractsView = 'contracts.view';
    case ContractsManage = 'contracts.manage';
    case TimesheetsView = 'timesheets.view';
    case TimesheetsSubmit = 'timesheets.submit';
    case TimesheetsApprove = 'timesheets.approve';
    case TimesheetsExport = 'timesheets.export';
    case ReviewsView = 'reviews.view';
    case ReviewsGenerate = 'reviews.generate';
    case ReviewsSignoff = 'reviews.signoff';
    case GovernanceView = 'governance.view';
    case ReportsView = 'reports.view';
    case ReportsBuild = 'reports.build';
    case ReportsExport = 'reports.export';
    case MaintenanceView = 'maintenance.view';
    case MaintenanceManage = 'maintenance.manage';
    case MaintenanceWork = 'maintenance.work';
    case OperationsView = 'operations.view';
    case OperationsManage = 'operations.manage';
    case BackupsManage = 'backups.manage';
    case SecurityView = 'security.view';
    case SecurityManage = 'security.manage';
    case SearchUse = 'search.use';
    case DocumentsView = 'documents.view';
    case DocumentsUpload = 'documents.upload';
    case DocumentsManage = 'documents.manage';
    case AutomationView = 'automation.view';
    case AutomationManage = 'automation.manage';
    case IntegrationsView = 'integrations.view';
    case IntegrationsTokens = 'integrations.tokens';
    case IntegrationsManage = 'integrations.manage';

    /**
     * Doors that are about the whole company, not about an asset: who holds which role, the audit trail, the company's structure, operations, security,
     * automation and integrations. A role narrowed to one department or cost centre has no such door (EA review F1/F2): AccessResolver::can() only
     * counts an unrestricted assignment for these.
     */
    public function isOrganisationWide(): bool
    {
        return match ($this) {
            self::StructureManage, self::AccessView, self::AccessManage, self::AuditView, self::AuditExport, self::AuditVerify,
            self::SupportConfigure, self::ChangesConfigure,
            // Records that gather work across assets (incidents, problems, releases, contracts, timesheets, reviews, the governance dashboard) are about the
            // whole company, not one department: a narrowed role has no door to them (round 3 review F1-F4).
            self::IncidentsManage, self::ProblemsView, self::ProblemsManage,
            self::ReleasesView, self::ReleasesManage, self::ReleasesTest, self::ReleasesSignoff, self::ReleasesDeploy,
            self::ContractsView, self::ContractsManage,
            self::TimesheetsView, self::TimesheetsApprove, self::TimesheetsExport,
            self::ReviewsView, self::ReviewsGenerate, self::ReviewsSignoff, self::GovernanceView,
            self::OperationsView, self::OperationsManage, self::BackupsManage, self::SecurityView, self::SecurityManage,
            self::AutomationView, self::AutomationManage, self::IntegrationsManage => true,
            default => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::AssetsView => 'View assets',
            self::AssetsCreate => 'Register assets',
            self::AssetsUpdate => 'Edit assets',
            self::AssetsArchive => 'Archive assets',
            self::AssetsTransition => 'Move assets through their lifecycle',
            self::AssetsApprove => 'Approve or reject requests',
            self::AssetsExport => 'Export the register',
            self::ApprovalsView => 'See all approval requests',
            self::StructureView => 'View departments, cost centres and locations',
            self::StructureManage => 'Manage departments, cost centres, locations and categories',
            self::AccessView => 'See who has which role',
            self::AccessManage => 'Give and take away roles',
            self::AuditView => 'Read the audit trail',
            self::AuditExport => 'Export the audit trail',
            self::AuditVerify => 'Verify the audit chain',
            self::ImportsView => 'See imports and their reports',
            self::ImportsUpload => 'Upload, map and check import files',
            self::ImportsApprove => 'Approve or reject an import',
            self::ImportsRollback => 'Roll back an applied import',
            self::QualityView => 'See the data-quality checks',
            self::VerificationView => 'See verification projects',
            self::VerificationManage => 'Create and run verification projects',
            self::VerificationPerform => 'Scan and verify assets in assigned projects',
            self::VerificationReview => 'Decide discrepancies and approve verification results',
            self::VerificationReport => 'See verification results and close-out reports',
            self::ReconciliationView => 'See reconciliation runs and exceptions',
            self::ReconciliationRun => 'Start a reconciliation run',
            self::ReconciliationWork => 'Assign exceptions and propose how to resolve them',
            self::ReconciliationDecide => 'Approve or reject a proposed resolution',
            self::ReconciliationSignoff => 'Sign off a reconciliation run',
            self::ReconciliationConfigure => 'Set the matching rules and tolerances',
            self::ReconciliationExport => 'Export reconciliation results',
            self::MovementsView => 'See asset movements',
            self::MovementsRequest => 'Request, send off and cancel asset movements',
            self::MovementsApprove => 'Approve or reject an asset movement',
            self::MovementsReceive => 'Confirm at the other end that moved assets have arrived',
            self::MovementsExport => 'Export the movement register',
            self::ConditionsView => 'See condition assessments and what is due',
            self::ConditionsAssess => 'Record a condition assessment',
            self::ConditionsConfigure => 'Set the condition scale and how often assets are assessed',
            self::DisposalsView => 'See disposals',
            self::DisposalsRequest => 'Request and cancel a disposal',
            self::DisposalsApprove => 'Approve or reject a disposal for the asset side',
            self::DisposalsApproveFinance => 'Approve or reject a disposal for finance',
            self::DisposalsComplete => 'Record that an approved disposal has been carried out',
            self::DisposalsExport => 'Export the disposal register',
            self::SupportAccess => 'Open the support area and see the calls you logged',
            self::SupportCreate => 'Log a support call',
            self::SupportView => 'See every support call, the service levels and the internal notes',
            self::SupportWork => 'Work support calls: take them, reply, add internal notes, wait, resolve',
            self::SupportAssign => 'Give a support call to someone else',
            self::SupportEscalate => 'Escalate a call to the next line of support',
            self::SupportExport => 'Export support calls',
            self::SupportConfigure => 'Set the support hours, holidays and service levels',
            self::IncidentsManage => 'Declare and run major incidents and write their reviews',
            self::ProblemsView => 'See problems and known errors',
            self::ProblemsManage => 'Raise and work problems and known errors',
            self::ChangesView => 'See change requests and the change calendar',
            self::ChangesRequest => 'Raise a change request and take it through its steps',
            self::ChangesApprove => 'Approve or reject a change request',
            self::ChangesImplement => 'Schedule, carry out and review approved changes',
            self::ChangesConfigure => 'Set who approves each type of change',
            self::ReleasesView => 'See releases, their tests and defects',
            self::ReleasesManage => 'Plan releases, bundle changes and write test cases',
            self::ReleasesTest => 'Run user acceptance tests and log defects',
            self::ReleasesSignoff => 'Sign off the user acceptance testing of a release',
            self::ReleasesDeploy => 'Approve a release for deployment and mark it deployed',
            self::ContractsView => 'See service contracts and renewals',
            self::ContractsManage => 'Record and change service contracts',
            self::TimesheetsView => "See everyone's timesheets and utilisation",
            self::TimesheetsSubmit => 'Keep and submit your own timesheet',
            self::TimesheetsApprove => 'Approve or send back a timesheet',
            self::TimesheetsExport => 'Export timesheets',
            self::ReviewsView => 'See quarterly SLA reviews',
            self::ReviewsGenerate => 'Generate a quarterly SLA review and write its narrative',
            self::ReviewsSignoff => 'Sign off a quarterly SLA review',
            self::GovernanceView => 'See the executive governance dashboard',
            self::ReportsView => 'Open reports and dashboards',
            self::ReportsBuild => 'Build, save and share reports, and schedule them',
            self::ReportsExport => 'Export reports to CSV or Excel',
            self::MaintenanceView => 'See maintenance plans and work orders',
            self::MaintenanceManage => 'Plan maintenance and raise, assign and cancel work orders',
            self::MaintenanceWork => 'Start and complete work orders',
            self::OperationsView => 'See availability, storage, capacity and notification delivery',
            self::OperationsManage => 'Record outages, set storage quotas, retention periods, notification rules and the organisation settings',
            self::BackupsManage => 'Take backups and run restore tests',
            self::SecurityView => 'See the security log and active sessions',
            self::SecurityManage => 'End other people\'s sessions',
            self::SearchUse => 'Search across the register, support, governance and documents',
            self::DocumentsView => 'Open the document library and the documents of things you may see',
            self::DocumentsUpload => 'Attach documents and new versions to things you may see',
            self::DocumentsManage => 'Remove documents',
            self::AutomationView => 'See the automation rules and what they did',
            self::AutomationManage => 'Switch automation rules on and off, set their thresholds and try them',
            self::IntegrationsView => 'See the API documentation, webhooks, scheduled import sources and delivery logs',
            self::IntegrationsTokens => 'Make and revoke your own API tokens, and set up your own SMS number',
            self::IntegrationsManage => 'Set up webhooks and scheduled import sources, rotate their secrets, and revoke anyone\'s API token',
        };
    }
}
