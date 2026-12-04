<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What kind of difference an exception records (spec section 12). Each is one trackable case. `severity` orders the work (crit before warn before info);
 * `action` is the first step written on the case ("Investigate" unless the class says better).
 */
enum ReconClass: string
{
    case MissingInFinance = 'missing_in_finance';
    case MissingInRegister = 'missing_in_register';
    case CostDifference = 'cost_difference';
    case ValueDifference = 'value_difference';
    case CostCentreDifference = 'cost_centre_difference';
    case DescriptionDifference = 'description_difference';
    case DateDifference = 'date_difference';
    case DuplicateNumber = 'duplicate_number';
    case DuplicateSerial = 'duplicate_serial';
    case DisposedButPresent = 'disposed_but_present';
    case RetiredButFinanciallyActive = 'retired_but_financially_active';
    case MissingButFinanciallyActive = 'missing_but_financially_active';
    case NotVerified = 'not_verified';
    case Unregistered = 'unregistered';
    case PossibleMatch = 'possible_match';
    case Invalid = 'invalid';
    case AdditionNotInFinance = 'addition_not_in_finance';
    case AdditionDuplicate = 'addition_duplicate';
    case AdditionsTotalDifference = 'additions_total_difference';
    case RollForwardVariance = 'rollforward_variance';
    case LedgerDifference = 'ledger_difference';
    case ContinuityBreak = 'continuity_break';

    public function label(): string
    {
        return match ($this) {
            self::MissingInFinance => 'In the register, not in the financial register',
            self::MissingInRegister => 'In the financial register, not in the register',
            self::CostDifference => 'Cost differs',
            self::ValueDifference => 'Carrying value differs',
            self::CostCentreDifference => 'Cost centre differs',
            self::DescriptionDifference => 'Description differs',
            self::DateDifference => 'Acquisition date differs',
            self::DuplicateNumber => 'Duplicate asset number',
            self::DuplicateSerial => 'Duplicate serial number',
            self::DisposedButPresent => 'Disposed in finance, still in the register',
            self::RetiredButFinanciallyActive => 'Retired or disposed in the register, still active in finance',
            self::MissingButFinanciallyActive => 'Physically missing, still active in finance',
            self::NotVerified => 'In the financial register, not verified',
            self::Unregistered => 'Found, not in the register',
            self::PossibleMatch => 'Possible match to confirm',
            self::Invalid => 'Invalid line',
            self::AdditionNotInFinance => 'New acquisition missing from the financial register',
            self::AdditionDuplicate => 'Duplicate new acquisition',
            self::AdditionsTotalDifference => 'Additions: ledger and register totals differ',
            self::RollForwardVariance => 'Ledger roll-forward does not add up',
            self::LedgerDifference => 'Ledger and financial register totals differ',
            self::ContinuityBreak => 'Statement closing does not carry into the ledger opening',
        };
    }

    /** @return 'crit'|'warn'|'info' */
    public function severity(): string
    {
        return match ($this) {
            self::MissingInFinance, self::MissingInRegister, self::MissingButFinanciallyActive, self::DisposedButPresent, self::RetiredButFinanciallyActive,
            self::DuplicateNumber, self::Unregistered, self::AdditionNotInFinance, self::RollForwardVariance, self::AdditionsTotalDifference, self::ContinuityBreak => 'crit',
            self::CostDifference, self::ValueDifference, self::CostCentreDifference, self::DuplicateSerial, self::AdditionDuplicate, self::LedgerDifference, self::Invalid => 'warn',
            self::DescriptionDifference, self::DateDifference, self::NotVerified, self::PossibleMatch => 'info',
        };
    }

    /** What the person who picks the case up should do first. */
    public function action(): string
    {
        return match ($this) {
            self::MissingInFinance => 'Find the finance record, or register the asset in finance',
            self::MissingInRegister => 'Find the asset, or add it to the register',
            self::MissingButFinanciallyActive => 'Find the asset, or write it off',
            self::DisposedButPresent => 'Confirm the disposal or correct finance',
            self::RetiredButFinanciallyActive => 'Dispose of it in finance, or correct the register',
            self::DuplicateNumber, self::DuplicateSerial, self::AdditionDuplicate => 'Decide which record is right',
            self::PossibleMatch => 'Confirm or reject the match',
            self::NotVerified => 'Verify the asset',
            self::Unregistered => 'Register the asset',
            self::RollForwardVariance, self::LedgerDifference, self::AdditionsTotalDifference, self::ContinuityBreak => 'Explain the difference',
            default => 'Investigate',
        };
    }

    /** The resolutions that make sense for this class (the form offers these first; any resolution is still checked when it is proposed). @return list<ResolutionKind> */
    public function resolutions(): array
    {
        return match ($this) {
            self::MissingInFinance, self::NotVerified, self::AdditionNotInFinance => [ResolutionKind::FlagFinance, ResolutionKind::AcceptVariance, ResolutionKind::WriteOff],
            self::MissingInRegister, self::Unregistered => [ResolutionKind::NewAsset, ResolutionKind::FlagFinance, ResolutionKind::AcceptVariance],
            self::CostDifference, self::ValueDifference, self::CostCentreDifference, self::DescriptionDifference, self::DateDifference => [ResolutionKind::UpdateRegister, ResolutionKind::FlagFinance, ResolutionKind::AcceptVariance],
            self::MissingButFinanciallyActive, self::DisposedButPresent => [ResolutionKind::WriteOff, ResolutionKind::FlagFinance, ResolutionKind::AcceptVariance],
            self::PossibleMatch => [ResolutionKind::LinkMatch, ResolutionKind::AcceptVariance],
            default => [ResolutionKind::FlagFinance, ResolutionKind::AcceptVariance],
        };
    }

    /** Is this one of the classes that is about the ledger as a whole rather than one asset? */
    public function isLedgerLevel(): bool
    {
        return in_array($this, [self::RollForwardVariance, self::LedgerDifference, self::AdditionsTotalDifference, self::ContinuityBreak], true);
    }
}
