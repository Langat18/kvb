<?php

declare(strict_types=1);

namespace VetBoard;

/** Keeps a spreadsheet from running text as a formula when a downloaded file is opened. */
final class CsvCell
{
    public static function safe(string|int|float $value): string
    {
        $text = (string) $value;

        return $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false ? "'" . $text : $text;
    }
}
