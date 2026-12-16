<?php

namespace App\Support;

/**
 * The categories the dashboard chart stacks its bars by, read from the
 * account number of the Swiss SME chart of accounts.
 *
 * Revenue: services and jobs (34xx), material and resale (30xx to 33xx),
 * everything else. Expenses: wages and social costs (5xxx), rent and
 * ancillary costs (6000 to 6019), everything else. The rest of 60xx holds
 * operating costs such as software and fees, so it is not rent.
 */
final class ChartCategory
{
    public const REVENUE = ['jobs', 'material', 'other'];

    public const EXPENSES = ['wages', 'rent', 'other'];

    /** Expected expense sources that are wages whatever their account. */
    private const WAGE_SOURCES = ['salary', 'social'];

    public static function revenue(?string $code): string
    {
        $code = (string) $code;

        if (str_starts_with($code, '34')) {
            return 'jobs';
        }

        if (preg_match('/^3[0-3]/', $code) === 1) {
            return 'material';
        }

        return 'other';
    }

    public static function expense(?string $code, ?string $source = null): string
    {
        if (in_array($source, self::WAGE_SOURCES, true)) {
            return 'wages';
        }

        $code = (string) $code;

        if (str_starts_with($code, '5')) {
            return 'wages';
        }

        if (preg_match('/^60[01]/', $code) === 1) {
            return 'rent';
        }

        return 'other';
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function zero(array $keys): array
    {
        return array_fill_keys($keys, '0.00');
    }
}
