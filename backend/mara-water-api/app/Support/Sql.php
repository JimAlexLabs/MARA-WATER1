<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * SQL that stays the same on the live MySQL database and on the SQLite demo copy.
 */
class Sql
{
    public static function sqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** Larger of an expression and zero. */
    public static function atLeastZero(string $expr): string
    {
        return self::sqlite()
            ? "CASE WHEN ({$expr}) > 0 THEN ({$expr}) ELSE 0 END"
            : "GREATEST({$expr}, 0)";
    }

    public static function month(string $column): string
    {
        return self::sqlite()
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    public static function week(string $column): string
    {
        return self::sqlite()
            ? "strftime('%Y-%W', {$column})"
            : "YEARWEEK({$column})";
    }

    /** Days from the given date expression until today. */
    public static function daysSince(string $dateExpr): string
    {
        return self::sqlite()
            ? "CAST(julianday(date('now')) - julianday({$dateExpr}) AS INTEGER)"
            : "DATEDIFF(CURDATE(), {$dateExpr})";
    }
}
