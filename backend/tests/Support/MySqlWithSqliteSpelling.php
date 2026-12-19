<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Query\Grammars\MySqlGrammar;

/**
 * MySQL that quotes identifiers with `"`, for the nightly MySQL run only.
 *
 * Some seventy tests find a statement by its quoted table (`from "messages"`).
 * Backticks made each of them count zero reads — or never fire its race seam.
 * ANSI_QUOTES gives the same SQL one spelling on both engines; nothing else
 * about the statement changes.
 */
final class MySqlWithSqliteSpelling extends MySqlGrammar
{
    protected function wrapValue($value): string
    {
        return $value === '*' ? $value : '"'.str_replace('"', '""', $value).'"';
    }
}
