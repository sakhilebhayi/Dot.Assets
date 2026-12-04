<?php

declare(strict_types=1);

namespace App\Services\Import;

/** What checking one row found: the values it would write, what it would do, and what is wrong with it. */
final class RowOutcome
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const UNCHANGED = 'unchanged';

    public const NONE = 'none';

    /** @var list<array{code: string, field: ?string, message: string, value: ?string}> */
    public array $errors = [];

    /** @var list<array{code: string, field: ?string, message: string, value: ?string}> */
    public array $warnings = [];

    public string $action = self::NONE;

    public ?int $existingId = null;

    /** @var array<string, mixed> field => the value to write */
    public array $values = [];

    /** @var array<string, mixed> field => what it is now (for an update) */
    public array $before = [];

    public bool $duplicate = false;

    public function __construct(public readonly int $row) {}

    public function error(string $code, ?string $field, string $message, ?string $value = null): void
    {
        $this->errors[] = ['code' => $code, 'field' => $field, 'message' => $message, 'value' => $value !== null ? Normaliser::snippet($value) : null];

        if (str_starts_with($code, 'duplicate')) {
            $this->duplicate = true;
        }
    }

    public function warn(string $code, ?string $field, string $message, ?string $value = null): void
    {
        $this->warnings[] = ['code' => $code, 'field' => $field, 'message' => $message, 'value' => $value !== null ? Normaliser::snippet($value) : null];

        if (str_starts_with($code, 'duplicate')) {
            $this->duplicate = true;
        }
    }

    public function failed(): bool
    {
        return $this->errors !== [];
    }
}
