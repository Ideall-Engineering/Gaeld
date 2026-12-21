<?php

namespace App\Support;

/**
 * The categories the dashboard chart stacks its bars by, read from the
 * account number of Ideall's chart of accounts.
 *
 * Revenue: jobs (30xx and 31xx: invoices are booked to 3000, services paid
 * by bank to 3100), everything else such as financial income (32xx) and
 * other revenue (34xx). Ideall sells no goods, so there is no material. Expenses: wages and social costs (5xxx), rent and
 * ancillary costs (6000 to 6019), IT and software (6030 to 6039), office
 * supplies (6040 and 6500), everything else.
 */
final class ChartCategory
{
    public const REVENUE = ['jobs', 'other'];

    public const EXPENSES = ['wages', 'rent', 'it', 'office', 'other'];

    /** Expected expense sources that are wages whatever their account. */
    private const WAGE_SOURCES = ['salary', 'social'];

    public static function revenue(?string $code): string
    {
        $code = (string) $code;

        if (preg_match('/^3[01]/', $code) === 1) {
            return 'jobs';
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

        if (str_starts_with($code, '603')) {
            return 'it';
        }

        if (str_starts_with($code, '6040') || str_starts_with($code, '6500')) {
            return 'office';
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
