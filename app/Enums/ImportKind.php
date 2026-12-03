<?php

namespace App\Enums;

/** What a file contains. The structure kinds reuse StructureKinds (one service writes them); the asset register and the financial register are the two big ones. */
enum ImportKind: string
{
    case AssetRegister = 'asset_register';
    case FinancialRegister = 'financial_register';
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

    /** Only the asset register and the structure update what is already there; a financial register is always a new snapshot. */
    public function updatesExisting(): bool
    {
        return $this !== self::FinancialRegister;
    }
}
