<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Import\RowOutcome;

/**
 * One kind of file (the asset register, a structure list, the financial register): what columns it knows, how a row is checked, and how a checked row is written.
 * check() never writes. apply() writes through the platform's only writers (AssetChanges, StructureService) inside the batch's one transaction.
 */
interface KindHandler
{
    /** @return array<string, array{label: string, required: bool, hint: string, aliases: list<string>}> field => its description */
    public function fields(): array;

    /** The sample row of the downloadable template (field => example). @return array<string, string> */
    public function example(): array;

    /** Load what rows are checked against (the register, the structure). Called once before the first row. */
    public function begin(ImportBatch $batch): void;

    /**
     * @param  array<string, string>  $cells  field => the cell text, for the fields that are mapped
     */
    public function check(int $row, array $cells): RowOutcome;

    /**
     * Write one checked row. Returns what to remember for a rollback, or null when nothing changed.
     *
     * @return array{subject_type: string, subject_id: int, action: string, before: array<string, mixed>|null, after: array<string, mixed>|null}|null
     */
    public function apply(RowOutcome $outcome, ImportBatch $batch, User $actor, User $approver): ?array;

    /** Called once after the last row of an applied batch (the financial register writes its lines here). */
    public function finish(ImportBatch $batch, User $actor): void;
}
