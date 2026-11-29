<?php

declare(strict_types=1);

namespace VetBoard;

/**
 * Registration numbers, in one place. The rules differ on purpose:
 *  - isValid:    what the system accepts for a lookup or sign-in. Must equal the database rule chk_reg_no_format.
 *  - isValidNew: stricter, for a brand-new registration (VT-prefixed numbers have 5 digits from now on).
 *  - split:      loose reading used only to build the other spellings PMS may hold (1 to 5 digits).
 */
final class RegNo
{
    /** Same text as the database constraint chk_reg_no_format; a test keeps the two equal. */
    public const ANY = '^(\d{4,5}|VT[ABC]\d{4,5})$';
    public const NEW = '^(\d{4,5}|VT[ABC]\d{5})$';

    /** Upper case, no surrounding spaces. */
    public static function normalise(string $regNo): string
    {
        return strtoupper(trim($regNo));
    }

    public static function isValid(string $regNo): bool
    {
        return (bool) preg_match('/' . self::ANY . '/', $regNo);
    }

    public static function isValidNew(string $regNo): bool
    {
        return (bool) preg_match('/' . self::NEW . '/', $regNo);
    }

    /**
     * The prefix ('VTA', 'VTB', 'VTC' or '') and the digits, or null when it is not a number at all.
     * @return array{prefix: string, digits: string}|null
     */
    public static function split(string $regNo): ?array
    {
        if (!preg_match('/^(VT[ABC])?(\d{1,5})$/', self::normalise($regNo), $m)) {
            return null;
        }

        return ['prefix' => $m[1], 'digits' => $m[2]];
    }

    /** 'A', 'B' or 'C' for a VT number (degree, diploma, certificate), null for a plain number. */
    public static function level(string $regNo): ?string
    {
        return preg_match('/^VT([ABC])/', self::normalise($regNo), $m) ? $m[1] : null;
    }
}
