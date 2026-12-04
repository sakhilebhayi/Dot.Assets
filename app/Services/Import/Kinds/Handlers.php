<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Enums\ImportKind;

/** The handler of each import kind. A new kind is a new case in ImportKind and a line here. */
final class Handlers
{
    public static function for(ImportKind $kind): KindHandler
    {
        return match ($kind) {
            ImportKind::AssetRegister => new AssetRegisterHandler,
            ImportKind::FinancialRegister => new FinancialRegisterHandler,
            ImportKind::GeneralLedger, ImportKind::AnnualFinancialStatement => new LedgerHandler($kind),
            default => new StructureHandler($kind),
        };
    }
}
