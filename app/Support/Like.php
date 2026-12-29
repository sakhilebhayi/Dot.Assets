<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The pattern for "contains these letters", for a query that ends in `like ? escape '!'`. The escape is named because SQLite has none by default, and it
 * is an exclamation mark because a backslash inside a quoted word means something different in every database.
 */
final class Like
{
    public static function contains(string $words): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($words)).'%';
    }
}
