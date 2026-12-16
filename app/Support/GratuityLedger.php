<?php

namespace App\Support;

/**
 * Gratuity maths, kept free of the database so it can be tested on its own.
 *
 * Ledger rows (gratuity_transactions) have a type and a positive amount:
 *   accrual   built up by a payroll entry (in)
 *   opening   balance brought in from before the system (in)
 *   payment   paid out with Pay Now (out)
 *   reversal  a payment taken back after a mistake (in)
 * The balance is never stored; it is always worked out from the rows.
 */
class GratuityLedger
{
    public const IN_TYPES  = ['accrual', 'opening', 'reversal'];
    public const OUT_TYPES = ['payment'];

    /** Agreed percentage of the basic pay earned in the period. */
    public static function accrualAmount(float $earnedBasic, float $rate): float
    {
        if ($earnedBasic <= 0 || $rate <= 0) {
            return 0.0;
        }

        return round($earnedBasic * $rate / 100, 2);
    }

    /**
     * The rate row in force on a date: the latest effective_from on or before
     * it, the highest id winning a tie. Null when none has started yet.
     *
     * @param  iterable<array{id:int, rate:float|int|string, is_enabled:bool|int, effective_from:string}>  $rates
     */
    public static function rateOn(iterable $rates, string $date): ?array
    {
        $best = null;
        foreach ($rates as $row) {
            $row = (array) $row;
            $from = substr((string) $row['effective_from'], 0, 10);
            if ($from > substr($date, 0, 10)) {
                continue;
            }
            if ($best === null
                || $from > $best['_from']
                || ($from === $best['_from'] && (int) $row['id'] > (int) $best['id'])) {
                $best = $row + ['_from' => $from];
            }
        }

        if ($best === null) {
            return null;
        }
        unset($best['_from']);
        $best['is_enabled'] = (bool) $best['is_enabled'];

        return $best;
    }

    /** Signed amount of one ledger row: positive in, negative out. */
    public static function signed(array $row): float
    {
        $amount = round((float) $row['amount'], 2);

        return in_array($row['type'], self::OUT_TYPES, true) ? -$amount : $amount;
    }

    public static function balance(iterable $rows): float
    {
        return static::totals($rows)['balance'];
    }

    /**
     * What was built up (accruals and opening balances), what was paid
     * (payments less reversals) and the balance.
     *
     * @return array{accrued: float, paid: float, balance: float}
     */
    public static function totals(iterable $rows): array
    {
        $accrued = 0.0;
        $paid = 0.0;
        foreach ($rows as $row) {
            $row = (array) $row;
            $amount = round((float) $row['amount'], 2);
            match ($row['type']) {
                'accrual', 'opening' => $accrued += $amount,
                'payment'            => $paid += $amount,
                'reversal'           => $paid -= $amount,
                default              => null,
            };
        }

        return [
            'accrued' => round($accrued, 2),
            'paid'    => round($paid, 2),
            'balance' => round($accrued - $paid, 2),
        ];
    }

    /**
     * Rows in date order (then id), each with the balance after it.
     *
     * @return array<int, array>
     */
    public static function withRunningBalance(iterable $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $list[] = (array) $row;
        }

        usort($list, fn ($a, $b) => [substr((string) $a['transaction_date'], 0, 10), (int) $a['id']]
            <=> [substr((string) $b['transaction_date'], 0, 10), (int) $b['id']]);

        $balance = 0.0;
        foreach ($list as $i => $row) {
            $balance = round($balance + static::signed($row), 2);
            $list[$i]['balance_after'] = $balance;
        }

        return $list;
    }
}
