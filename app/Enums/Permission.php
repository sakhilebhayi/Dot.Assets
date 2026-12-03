<?php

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
        };
    }
}
