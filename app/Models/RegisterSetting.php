<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * An organisation's choices for P5: the condition scale (names and which values are offered), how far a drop must be to be flagged, how often an asset is
 * assessed and verified, and whether a disposal needs finance as well. One row per organisation, made when first read.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $deterioration_steps
 * @property int $default_assessment_months
 * @property int $stale_verification_months
 * @property bool $disposal_needs_finance
 * @property array<string, string>|null $condition_labels
 * @property list<string>|null $condition_disabled
 * @property list<array{key: string, label: string, base: string}>|null $condition_grades
 */
class RegisterSetting extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['disposal_needs_finance' => 'boolean', 'condition_labels' => 'array', 'condition_disabled' => 'array', 'condition_grades' => 'array'];
    }
}
