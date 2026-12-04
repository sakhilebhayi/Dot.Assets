<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Models\ReconciliationRule;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The matching rules and tolerances an organisation reconciles by (spec section 11: "allow administrators to configure matching rules"). A run takes a COPY of the
 * rules when it starts (ReconciliationRun::$rules), so changing them later never changes what an earlier run found.
 */
class ReconciliationRules
{
    /** @var array<string, int|bool> */
    public const DEFAULTS = [
        'cost_tolerance_cents' => 100, 'cost_tolerance_bp' => 0, 'value_tolerance_cents' => 100, 'value_tolerance_bp' => 0, 'date_tolerance_days' => 31,
        'rollforward_tolerance_cents' => 100, 'match_asset_number' => true, 'match_financial_reference' => true, 'match_barcode' => true, 'match_rfid' => true,
        'match_serial' => true, 'match_fuzzy' => true, 'possible_threshold' => 70, 'high_threshold' => 90, 'auto_link_threshold' => 0, 'due_days' => 30,
    ];

    public function __construct(private readonly AuditLog $audit) {}

    /** @return array<string, int|bool> the rules in force for the current organisation */
    public function current(): array
    {
        $row = ReconciliationRule::query()->first();

        if ($row === null) {
            return self::DEFAULTS;
        }

        $out = [];

        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = is_bool($default) ? (bool) $row->getAttribute($key) : (int) $row->getAttribute($key);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, int|bool>
     *
     * @throws ValidationException
     */
    public function save(User $actor, array $input): array
    {
        $values = [];
        $errors = [];

        foreach (self::DEFAULTS as $key => $default) {
            if (is_bool($default)) {
                $values[$key] = filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOL);

                continue;
            }

            $raw = $input[$key] ?? $default;

            if (! is_numeric($raw) || (int) $raw < 0 || (string) (int) $raw !== (string) (int) $raw) {
                $errors[$key] = 'Use a whole number, zero or more.';

                continue;
            }

            $values[$key] = (int) $raw;
        }

        foreach (['possible_threshold' => [1, 100], 'high_threshold' => [1, 100], 'auto_link_threshold' => [0, 100]] as $key => [$min, $max]) {
            if (isset($values[$key]) && ($values[$key] < $min || $values[$key] > $max)) {
                $errors[$key] = "Use a number from {$min} to {$max}.";
            }
        }

        if ($errors === [] && $values['possible_threshold'] > $values['high_threshold']) {
            $errors['possible_threshold'] = 'A possible match cannot need more than a high-confidence one.';
        }

        if ($errors === [] && $values['auto_link_threshold'] !== 0 && $values['auto_link_threshold'] < $values['high_threshold']) {
            $errors['auto_link_threshold'] = 'Linking without a person has to need at least as much as high confidence, or be 0 (never).';
        }

        foreach (['cost_tolerance_bp', 'value_tolerance_bp'] as $key) {
            if (isset($values[$key]) && $values[$key] > 10000) {
                $errors[$key] = 'That is more than 100%.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = $this->current();

        DB::transaction(function () use ($actor, $values, $before): void {
            ReconciliationRule::query()->updateOrCreate(['organisation_id' => CurrentOrganisation::id()], $values + ['updated_by' => $actor->getKey()]);

            $this->audit->record('reconciliation.rules_changed', ['subject_type' => 'reconciliation_rule', 'subject_id' => CurrentOrganisation::id(), 'actor' => $actor, 'before' => $before, 'after' => $values, 'reason' => 'Matching rules changed']);
        });

        return $values;
    }

    /** Does a difference of $difference (cents, either sign) fall inside the tolerance for an amount of $base? */
    public static function within(int $difference, int $base, int $absoluteCents, int $basisPoints): bool
    {
        $allowed = max($absoluteCents, (int) round(abs($base) * $basisPoints / 10000));

        return abs($difference) <= $allowed;
    }
}
