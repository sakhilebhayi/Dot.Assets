<?php

declare(strict_types=1);

namespace App\Enums;

/** How soon a call must be answered and fixed. Worked out from impact and urgency (matrix()), never typed in. */
enum SupportPriority: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function rank(): int
    {
        return match ($this) {
            self::Critical => 1,
            self::High => 2,
            self::Medium => 3,
            self::Low => 4,
        };
    }

    /** Impact 1 = the whole organisation or many people, 2 = a department or team, 3 = one person. Urgency 1 = work has stopped, 2 = work is slowed, 3 = it can wait. */
    public static function fromMatrix(int $impact, int $urgency): self
    {
        return match ([$impact, $urgency]) {
            [1, 1] => self::Critical,
            [1, 2], [2, 1] => self::High,
            [1, 3], [2, 2], [3, 1] => self::Medium,
            default => self::Low,
        };
    }
}
