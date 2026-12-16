<?php

use App\Support\GratuityLedger;

/**
 * Gratuity builds up with every payroll at the employee's agreed percentage
 * of the basic pay earned in the period, and is paid out in full or in part
 * with Pay Now. Every accrual and payment is a ledger row; the balance is
 * never stored, it is worked out from the rows.
 */

test('the accrual is the agreed percentage of the basic pay earned', function () {
    expect(GratuityLedger::accrualAmount(10000, 15))->toBe(1500.0)
        ->and(GratuityLedger::accrualAmount(8333.33, 25))->toBe(2083.33)
        ->and(GratuityLedger::accrualAmount(-50, 15))->toBe(0.0)
        ->and(GratuityLedger::accrualAmount(10000, 0))->toBe(0.0);
});

test('twelve months at 15% of K10,000 build up K18,000', function () {
    $rows = [];
    for ($m = 1; $m <= 12; $m++) {
        $rows[] = ['id' => $m, 'type' => 'accrual', 'amount' => GratuityLedger::accrualAmount(10000, 15), 'transaction_date' => sprintf('2026-%02d-28', $m)];
    }

    expect(GratuityLedger::balance($rows))->toBe(18000.0);
});

test('the rate in force on a date is the latest one that started on or before it', function () {
    $rates = [
        ['id' => 1, 'rate' => 10, 'is_enabled' => true, 'effective_from' => '2026-01-01'],
        ['id' => 2, 'rate' => 15, 'is_enabled' => true, 'effective_from' => '2026-07-01'],
        ['id' => 3, 'rate' => 15, 'is_enabled' => false, 'effective_from' => '2026-11-01'],
    ];

    expect(GratuityLedger::rateOn($rates, '2025-12-31'))->toBeNull()
        ->and(GratuityLedger::rateOn($rates, '2026-03-31')['rate'])->toEqual(10)
        ->and(GratuityLedger::rateOn($rates, '2026-07-31')['rate'])->toEqual(15)
        ->and(GratuityLedger::rateOn($rates, '2026-11-30')['is_enabled'])->toBeFalse();
});

test('two changes with the same start date: the later one wins', function () {
    $rates = [
        ['id' => 4, 'rate' => 20, 'is_enabled' => true, 'effective_from' => '2026-05-01'],
        ['id' => 3, 'rate' => 12, 'is_enabled' => true, 'effective_from' => '2026-05-01'],
    ];

    expect(GratuityLedger::rateOn($rates, '2026-05-31')['rate'])->toEqual(20);
});

test('the balance counts accruals, opening balances and reversals in, payments out', function () {
    $rows = [
        ['id' => 1, 'type' => 'opening', 'amount' => 5000, 'transaction_date' => '2026-01-01'],
        ['id' => 2, 'type' => 'accrual', 'amount' => 1500, 'transaction_date' => '2026-01-31'],
        ['id' => 3, 'type' => 'payment', 'amount' => 2000, 'transaction_date' => '2026-02-10'],
        ['id' => 4, 'type' => 'reversal', 'amount' => 2000, 'transaction_date' => '2026-02-11'],
        ['id' => 5, 'type' => 'payment', 'amount' => 6500, 'transaction_date' => '2026-02-12'],
    ];

    expect(GratuityLedger::balance($rows))->toBe(0.0);
});

test('history shows the balance after each transaction in date order', function () {
    $rows = [
        ['id' => 9, 'type' => 'payment', 'amount' => 1000, 'transaction_date' => '2026-03-15'],
        ['id' => 2, 'type' => 'accrual', 'amount' => 1500, 'transaction_date' => '2026-01-31'],
        ['id' => 5, 'type' => 'accrual', 'amount' => 1500, 'transaction_date' => '2026-02-28'],
    ];

    $history = GratuityLedger::withRunningBalance($rows);

    expect(array_column($history, 'id'))->toBe([2, 5, 9])
        ->and(array_column($history, 'balance_after'))->toBe([1500.0, 3000.0, 2000.0]);
});

test('totals split what was built up and what was paid', function () {
    $rows = [
        ['id' => 1, 'type' => 'opening', 'amount' => 300, 'transaction_date' => '2026-01-01'],
        ['id' => 2, 'type' => 'accrual', 'amount' => 1500, 'transaction_date' => '2026-01-31'],
        ['id' => 3, 'type' => 'payment', 'amount' => 800, 'transaction_date' => '2026-02-10'],
        ['id' => 4, 'type' => 'reversal', 'amount' => 800, 'transaction_date' => '2026-02-11'],
        ['id' => 5, 'type' => 'payment', 'amount' => 500, 'transaction_date' => '2026-02-12'],
    ];

    expect(GratuityLedger::totals($rows))->toBe([
        'accrued' => 1800.0,
        'paid' => 500.0,
        'balance' => 1300.0,
    ]);
});
