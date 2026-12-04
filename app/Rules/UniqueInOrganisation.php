<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Asset;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An asset number, barcode or RFID tag is unique inside the company WITHOUT regard to letters' case: "ABC-1" and "abc-1" are the same tag, because scans,
 * imports, disposal lookups and reconciliation all compare them case-insensitively (round 4 review). The refusal can be made plain, so a person who cannot see
 * the other asset is not told it exists.
 */
final class UniqueInOrganisation implements ValidationRule
{
    public function __construct(private readonly string $column, private readonly int $organisation, private readonly ?int $ignore, private readonly ?string $plainMessage = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $taken = Asset::query()->withoutGlobalScopes()->where('organisation_id', $this->organisation)
            ->whereRaw('lower('.$this->column.') = ?', [mb_strtolower(trim($value))])
            ->when($this->ignore !== null, fn ($q) => $q->where('id', '<>', $this->ignore))
            ->exists();

        if ($taken) {
            $this->plainMessage !== null ? $fail($this->plainMessage) : $fail('validation.unique')->translate();
        }
    }
}
