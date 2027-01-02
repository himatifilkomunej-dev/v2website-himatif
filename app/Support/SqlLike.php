<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class SqlLike
{
    /**
     * Cross-driver LIKE escape character safe on MySQL 8, SQLite, and PostgreSQL.
     * Avoids backslash because MySQL parses ESCAPE '\' as an unterminated quote.
     */
    public const string ESCAPE_CHAR = '!';

    /**
     * Escape the escape character and LIKE wildcards (% and _) for literal matching.
     */
    public static function escape(string $value): string
    {
        return str_replace(
            [self::ESCAPE_CHAR, '%', '_'],
            [self::ESCAPE_CHAR.self::ESCAPE_CHAR, self::ESCAPE_CHAR.'%', self::ESCAPE_CHAR.'_'],
            $value
        );
    }

    /**
     * Strip LIKE wildcards and escape characters (e.g. for minimum search-length checks).
     */
    public static function stripWildcards(string $value): string
    {
        return str_replace(['%', '_', '\\', self::ESCAPE_CHAR], '', $value);
    }

    /**
     * Build a substring-matching LIKE pattern with escaped wildcards.
     */
    public static function containsPattern(string $term): string
    {
        return '%'.self::escape($term).'%';
    }

    /**
     * Apply a case-insensitive/collation substring LIKE filter using ESCAPE '!'.
     */
    public static function whereContains(Builder $query, string $column, string $term): Builder
    {
        return $query->whereRaw("{$column} LIKE ? ESCAPE '!'", [self::containsPattern($term)]);
    }

    /**
     * Apply an OR substring LIKE filter using ESCAPE '!'.
     */
    public static function orWhereContains(Builder $query, string $column, string $term): Builder
    {
        return $query->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [self::containsPattern($term)]);
    }
}
