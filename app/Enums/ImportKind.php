<?php

declare(strict_types=1);

namespace App\Enums;

/** What a file contains. The structure kinds reuse StructureKinds (one service writes them); the asset register and the financial register are the two big ones. */
enum ImportKind: string
{
    case AssetRegister = 'asset_register';
    case FinancialRegister = 'financial_register';
    case GeneralLedger = 'general_ledger';
    case AnnualFinancialStatement = 'annual_financial_statement';
    case Departments = 'departments';
    case CostCentres = 'cost_centres';
    case Locations = 'locations';
    case Categories = 'categories';
    case Custodians = 'custodians';

    public function label(): string
    {
        return match ($this) {
            self::AssetRegister => 'Asset register',
            self::FinancialRegister => 'Financial register',
            self::GeneralLedger => 'General ledger',
            self::AnnualFinancialStatement => 'Annual financial statement',
            self::Departments => 'Departments',
            self::CostCentres => 'Cost centres',
            self::Locations => 'Locations',
            self::Categories => 'Asset categories',
            self::Custodians => 'Custodians',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::AssetRegister => 'Assets with their numbers, values, places and people. New numbers are created, known numbers are updated.',
            self::FinancialRegister => 'The fixed-asset lines of the finance system as at a date, kept for reconciliation. The register is not changed.',
            self::GeneralLedger => 'The fixed-asset accounts of the general ledger for a period: opening, additions, disposals, depreciation and closing per account and asset class. Kept for reconciliation; the register is not changed.',
            self::AnnualFinancialStatement => 'The fixed-asset note of an annual financial statement: the same columns as the ledger, for the year the statement closes. Kept for reconciliation; the register is not changed.',
            self::Departments => 'Departments by code. Known codes are updated.',
            self::CostCentres => 'Cost centres by code, each optionally inside a department.',
            self::Locations => 'Places by code, each optionally inside another place. Parents must come first or already exist.',
            self::Categories => 'Asset categories by code.',
            self::Custodians => 'People who look after assets, matched by employee number, then e-mail, then name.',
        };
    }

    /** The StructureKinds key this kind writes through, if it is a structure kind. */
    public function structureKey(): ?string
    {
        return match ($this) {
            self::Departments => 'departments',
            self::CostCentres => 'cost-centres',
            self::Locations => 'locations',
            self::Categories => 'categories',
            self::Custodians => 'custodians',
            default => null,
        };
    }

    /** Only the asset register and the structure update what is already there; a financial register or a ledger is always a new snapshot. */
    public function updatesExisting(): bool
    {
        return ! $this->isSnapshot();
    }

    /** The kinds that are kept as a snapshot for reconciliation and never change the register. */
    public function isSnapshot(): bool
    {
        return in_array($this, [self::FinancialRegister, self::GeneralLedger, self::AnnualFinancialStatement], true);
    }

    public function isLedger(): bool
    {
        return $this === self::GeneralLedger || $this === self::AnnualFinancialStatement;
    }

    /** Does the file need to say the date it is as at? (The period end, for a ledger.) */
    public function needsAsAt(): bool
    {
        return $this->isSnapshot();
    }
}
