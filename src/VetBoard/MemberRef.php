<?php

declare(strict_types=1);

namespace VetBoard;

/** Turns a member number as typed in a provider sheet into the numbers it could stand for. */
final class MemberRef
{
    /**
     * Registration numbers the text may mean, best first. Empty when it cannot be a number at all.
     *
     * @return list<string>
     */
    public static function candidates(string $ref): array
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $ref));

        if (preg_match('/^\d{4,5}$/', $clean)) {
            return [$clean];
        }

        if (!preg_match('/^VT([ABC])(\d{4,5})$/', $clean, $m)) {
            return [];
        }

        $found = [];
        foreach (['VT' . $m[1] . str_pad($m[2], 5, '0', STR_PAD_LEFT), $clean] as $candidate) {
            if (RegNo::isValid($candidate) && !in_array($candidate, $found, true)) {
                $found[] = $candidate;
            }
        }

        return $found;
    }

    /** The numeric part of a prefixed number, without leading zeros, or null when there is none. */
    public static function digits(string $ref): ?string
    {
        if (!preg_match('/(\d{3,5})$/', strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $ref)), $m)) {
            return null;
        }

        return ltrim($m[1], '0') === '' ? null : ltrim($m[1], '0');
    }
}
