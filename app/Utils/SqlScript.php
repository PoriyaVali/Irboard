<?php

namespace App\Utils;

/**
 * Splits database/install.sql and database/update.sql into statements.
 *
 * A plain explode on ";" cuts a statement in half as soon as a semicolon
 * appears inside a quoted string - a COLUMN COMMENT containing one is
 * enough - and a "--" comment line glued to the statement after it hides
 * that whole statement. Both used to be swallowed by a silent catch, so a
 * command reported success while tables or columns were never created.
 * Quotes and comments are tracked here, so a semicolon inside them is
 * treated as text and comments never reach the server.
 */
final class SqlScript
{
    /**
     * The statements in $sql, trimmed, without comments and without empty ones.
     *
     * @return array<int,string>
     */
    public static function statements(string $sql): array
    {
        $statements = [];
        $current = '';
        $quote = null;          // ' or " while inside a string
        $lineComment = false;   // -- or # to end of line
        $blockComment = false;  /* ... */
        $len = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($lineComment) {
                if ($c === "\n") $lineComment = false;
                continue;
            }
            if ($blockComment) {
                if ($c === '*' && $next === '/') { $blockComment = false; $i++; }
                continue;
            }
            if ($quote !== null) {
                $current .= $c;
                if ($c === '\\' && $next !== '') { $current .= $next; $i++; continue; }
                if ($c === $quote) $quote = null;
                continue;
            }
            if ($c === '-' && $next === '-') { $lineComment = true; $i++; continue; }
            if ($c === '#') { $lineComment = true; continue; }
            if ($c === '/' && $next === '*') { $blockComment = true; $i++; continue; }
            if ($c === "'" || $c === '"') { $quote = $c; $current .= $c; continue; }
            if ($c === ';') { $statements[] = $current; $current = ''; continue; }
            $current .= $c;
        }
        $statements[] = $current;

        return array_values(array_filter(array_map('trim', $statements), function ($s) {
            return $s !== '';
        }));
    }
}
