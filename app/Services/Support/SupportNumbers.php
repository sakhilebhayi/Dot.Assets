<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Support\CurrentOrganisation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reference numbers (CALL-000123, INC-000007, PRB-000002), one sequence per organisation and kind. The number is taken inside the transaction that creates the
 * record, with the sequence row locked (SQLite serialises writers; PostgreSQL takes the row lock), so two requests never receive the same number and a record
 * that is rolled back gives its number back: there are no gaps. The unique index on (organisation, reference) is the backstop.
 */
class SupportNumbers
{
    public const CALL = ['call', 'CALL'];

    public const INCIDENT = ['incident', 'INC'];

    public const PROBLEM = ['problem', 'PRB'];

    public const CHANGE = ['change', 'RFC'];

    public const RELEASE = ['release', 'REL'];

    public const CONTRACT = ['contract', 'CON'];

    public const REVIEW = ['review', 'SLR'];

    public const WORK_ORDER = ['work_order', 'WO'];

    /**
     * Must be called inside a transaction that also creates the record.
     *
     * @param  array{0: string, 1: string}  $kind
     */
    public function next(array $kind): string
    {
        $organisation = CurrentOrganisation::id() ?? throw new LogicException('A reference needs an organisation.');

        if (DB::transactionLevel() === 0) {
            throw new LogicException('A reference number must be taken inside the transaction that creates the record.');
        }

        DB::table('support_sequences')->insertOrIgnore(['organisation_id' => $organisation, 'kind' => $kind[0], 'last_number' => 0]);

        $row = DB::table('support_sequences')->where('organisation_id', $organisation)->where('kind', $kind[0])->lockForUpdate()->first();
        $next = ((int) $row->last_number) + 1;
        DB::table('support_sequences')->where('organisation_id', $organisation)->where('kind', $kind[0])->update(['last_number' => $next]);

        return sprintf('%s-%06d', $kind[1], $next);
    }
}
