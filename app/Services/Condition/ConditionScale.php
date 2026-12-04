<?php

declare(strict_types=1);

namespace App\Services\Condition;

use App\Enums\AssetCondition;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Register\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The condition scale an organisation uses (spec section 17): the values are fixed in code, but the organisation chooses which it offers and what it calls them,
 * how many steps down is a deterioration, and how often assets are assessed. A value cannot be switched off while a live asset holds it.
 */
class ConditionScale
{
    public const GRADE_PREFIX = 'grade:';

    public const MAX_GRADES = 6;

    public function __construct(private readonly Settings $settings, private readonly AuditLog $audit) {}

    public function label(AssetCondition $condition): string
    {
        $labels = $this->settings->current()->condition_labels ?? [];

        return isset($labels[$condition->value]) && $labels[$condition->value] !== '' ? $labels[$condition->value] : $condition->label();
    }

    public function enabled(AssetCondition $condition): bool
    {
        return ! in_array($condition->value, $this->settings->current()->condition_disabled ?? [], true);
    }

    /**
     * What an assessment may choose, best to worst, in the organisation's own words.
     *
     * @return array<string, string> value => label
     */
    public function options(): array
    {
        $out = [];

        foreach (AssetCondition::cases() as $condition) {
            if ($this->enabled($condition)) {
                $out[$condition->value] = $this->label($condition);
            }
        }

        // The organisation's own grades (P10) come after the fixed ones. Each stands for one of the fixed conditions, which is what the register records.
        foreach ($this->grades() as $grade) {
            $base = AssetCondition::tryFrom($grade['base']);

            if ($base !== null && $this->enabled($base)) {
                $out[self::GRADE_PREFIX.$grade['key']] = $grade['label'].' (counts as '.mb_strtolower($this->label($base)).')';
            }
        }

        return $out;
    }

    /**
     * The organisation's own grades: a name, and the fixed condition it counts as.
     *
     * @return list<array{key: string, label: string, base: string}>
     */
    public function grades(): array
    {
        return $this->settings->current()->condition_grades ?? [];
    }

    /** @return array{key: string, label: string, base: string}|null */
    public function grade(string $key): ?array
    {
        foreach ($this->grades() as $grade) {
            if ($grade['key'] === $key) {
                return $grade;
            }
        }

        return null;
    }

    /** @return array<string, string> every value, offered or not, in the organisation's words */
    public function all(): array
    {
        return collect(AssetCondition::cases())->mapWithKeys(fn (AssetCondition $c) => [$c->value => $this->label($c)])->all();
    }

    /**
     * How often each category is assessed (months; empty = the organisation's default, 0 = not on a schedule). Each change is audited.
     *
     * @param  array<int|string, int|string|null>  $months  category id => months
     */
    public function setCategoryIntervals(User $actor, array $months): void
    {
        DB::transaction(function () use ($actor, $months): void {
            foreach ($months as $id => $value) {
                $category = AssetCategory::query()->whereKey((int) $id)->first();
                $new = $value === null || $value === '' ? null : max(0, min(120, (int) $value));

                if ($category === null || $category->assessment_interval_months === $new) {
                    continue;
                }

                $before = $category->assessment_interval_months;
                $category->forceFill(['assessment_interval_months' => $new])->save();
                $this->audit->record('category.assessment_interval.updated', ['subject' => $category, 'actor' => $actor, 'before' => ['months' => $before], 'after' => ['months' => $new]]);
            }
        });
    }

    /**
     * @param  array{grades?: list<array{label?: string|null, base?: string|null}>, labels?: array<string, string|null>, enabled?: list<string>, deterioration_steps?: int, default_assessment_months?: int, stale_verification_months?: int, disposal_needs_finance?: bool}  $input
     *
     * @throws ConditionRefused
     */
    public function configure(User $actor, array $input): void
    {
        DB::transaction(function () use ($actor, $input): void {
            $settings = $this->settings->current();
            $before = $settings->only(['deterioration_steps', 'default_assessment_months', 'stale_verification_months', 'disposal_needs_finance', 'condition_labels', 'condition_disabled', 'condition_grades']);

            $labels = [];

            foreach (AssetCondition::cases() as $condition) {
                $text = trim((string) ($input['labels'][$condition->value] ?? ''));

                if ($text !== '' && $text !== $condition->label()) {
                    $labels[$condition->value] = mb_substr($text, 0, 40);
                }
            }

            $enabled = array_key_exists('enabled', $input) ? $input['enabled'] : array_map(fn (AssetCondition $c) => $c->value, array_filter(AssetCondition::cases(), fn (AssetCondition $c) => $this->enabled($c)));
            $disabled = array_values(array_diff(array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases()), $enabled));

            if (count($disabled) === count(AssetCondition::cases())) {
                throw new ConditionRefused('At least one condition has to be offered.');
            }

            foreach ($disabled as $value) {
                $held = Asset::query()->notArchived()->where('condition', $value)->count();

                if ($held > 0 && ! in_array($value, $settings->condition_disabled ?? [], true)) {
                    throw new ConditionRefused("{$held} asset".($held === 1 ? ' is' : 's are').' recorded as '.mb_strtolower($this->label(AssetCondition::from($value))).'. Assess them again before switching that condition off.');
                }
            }

            $steps = (int) ($input['deterioration_steps'] ?? $settings->deterioration_steps);
            $assess = (int) ($input['default_assessment_months'] ?? $settings->default_assessment_months);
            $stale = (int) ($input['stale_verification_months'] ?? $settings->stale_verification_months);

            if ($steps < 0 || $steps > 8 || $assess < 0 || $assess > 120 || $stale < 1 || $stale > 120) {
                throw new ConditionRefused('One of the numbers is outside what makes sense: steps 0 to 8, months to assess 0 to 120, months before a verification is stale 1 to 120.');
            }

            $grades = array_key_exists('grades', $input) ? $this->cleanGrades((array) $input['grades'], $disabled) : ($settings->condition_grades ?? []);

            $settings->forceFill([
                'condition_grades' => $grades === [] ? null : $grades,
                'deterioration_steps' => $steps, 'default_assessment_months' => $assess, 'stale_verification_months' => $stale,
                'disposal_needs_finance' => (bool) ($input['disposal_needs_finance'] ?? $settings->disposal_needs_finance),
                'condition_labels' => $labels === [] ? null : $labels, 'condition_disabled' => $disabled === [] ? null : $disabled,
            ])->save();

            $this->audit->record('settings.register.updated', [
                'subject_type' => 'register_setting', 'subject_id' => (int) $settings->getKey(), 'actor' => $actor, 'before' => $before,
                'after' => $settings->only(['deterioration_steps', 'default_assessment_months', 'stale_verification_months', 'disposal_needs_finance', 'condition_labels', 'condition_disabled', 'condition_grades']),
            ]);
        });
    }

    /**
     * @param  list<array{label?: string|null, base?: string|null}>  $rows
     * @param  list<string>  $disabled
     * @return list<array{key: string, label: string, base: string}>
     *
     * @throws ConditionRefused
     */
    private function cleanGrades(array $rows, array $disabled): array
    {
        $taken = array_map(fn (AssetCondition $c) => mb_strtolower($this->label($c)), AssetCondition::cases());
        $out = [];

        foreach ($rows as $row) {
            $label = trim((string) ($row['label'] ?? ''));

            if ($label === '') {
                continue;
            }

            $label = mb_substr($label, 0, 40);
            $base = AssetCondition::tryFrom((string) ($row['base'] ?? ''));

            if ($base === null || in_array($base->value, $disabled, true)) {
                throw new ConditionRefused("Choose which of the offered conditions \"{$label}\" counts as.");
            }

            if (in_array(mb_strtolower($label), $taken, true)) {
                throw new ConditionRefused("\"{$label}\" is already the name of a condition.");
            }

            $key = trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($label)), '-');

            if ($key === '') {
                throw new ConditionRefused("\"{$label}\" needs some letters or digits in it.");
            }

            $taken[] = mb_strtolower($label);
            $out[] = ['key' => mb_substr($key, 0, 40), 'label' => $label, 'base' => $base->value];
        }

        if (count($out) > self::MAX_GRADES) {
            throw new ConditionRefused('At most '.self::MAX_GRADES.' grades of your own can be used.');
        }

        return $out;
    }
}
