<?php

use App\Models\EmployeeSalary;
use App\Models\SalaryComponent;
use App\Services\ActualTimePay;

/**
 * Hourly and daily employees are paid on the hours or days actually worked in
 * each payroll run (entered on the run's hours sheet). The salary holds the
 * agreed basic salary for a month and the expected hours or days; the rate is
 * worked out from them. When nothing is entered, the expected units are paid,
 * which is the full basic salary.
 */

test('the rate is the basic salary over the expected hours', function () {
    $base = ActualTimePay::resolveBase('hourly', 8000, 160, ['base' => 160], 22, 8);

    expect($base['rate'])->toBe(50.0)
        ->and($base['amount'])->toBe(8000.0)
        ->and($base['units'])->toBe(160.0)
        ->and($base['expected_units'])->toBe(160.0)
        ->and($base['unit'])->toBe('hours')
        ->and($base['from_sheet'])->toBeTrue();
});

test('hourly pay is the share of the basic salary for the hours worked', function () {
    $base = ActualTimePay::resolveBase('hourly', 8000, 176, ['base' => 170], 22, 8);

    // 8000 x 170 / 176, not 170 x a rounded rate of 45.45
    expect($base['amount'])->toBe(7727.27)
        ->and(round($base['rate'], 4))->toBe(45.4545);
});

test('daily pay is the share of the basic salary for the days worked', function () {
    $base = ActualTimePay::resolveBase('daily', 8800, 22, ['base' => 20], 22, 8);

    expect($base['amount'])->toBe(8000.0)
        ->and($base['rate'])->toBe(400.0)
        ->and($base['unit'])->toBe('days');
});

test('working more than the expected hours pays more than the basic salary', function () {
    $base = ActualTimePay::resolveBase('hourly', 8000, 160, ['base' => 180], 22, 8);

    expect($base['amount'])->toBe(9000.0);
});

test('with nothing entered, the full basic salary is paid', function () {
    $hourly = ActualTimePay::resolveBase('hourly', 8000, null, [], 22, 7.5);
    $daily  = ActualTimePay::resolveBase('daily', 8000, 20, [], 26, 8);

    expect($hourly['amount'])->toBe(8000.0)
        ->and($hourly['units'])->toBe(165.0)
        ->and($hourly['from_sheet'])->toBeFalse()
        ->and($daily['amount'])->toBe(8000.0)
        ->and($daily['units'])->toBe(20.0)
        ->and($daily['from_sheet'])->toBeFalse();
});

test('without expected units on the salary the company schedule is used', function () {
    $hourly = ActualTimePay::resolveBase('hourly', 8800, null, ['base' => 88], 22, 8);
    $zero   = ActualTimePay::resolveBase('daily', 8800, 0, ['base' => 11], 22, 8);

    expect($hourly['expected_units'])->toBe(176.0)
        ->and($hourly['amount'])->toBe(4400.0)
        ->and($zero['expected_units'])->toBe(22.0)
        ->and($zero['amount'])->toBe(4400.0);
});

test('an entered zero is paid as zero, not replaced by the default', function () {
    $base = ActualTimePay::resolveBase('daily', 8800, 22, ['base' => 0], 22, 8);

    expect($base['amount'])->toBe(0.0)
        ->and($base['from_sheet'])->toBeTrue();
});

test('monthly, weekly and fortnightly salaries are not affected', function () {
    foreach (['monthly', 'weekly', 'fortnightly', null] as $type) {
        expect(ActualTimePay::resolveBase($type, 12000, null, ['base' => 160], 22, 8))->toBeNull();
    }
});

test('overtime and leave rates of an hourly salary come from the basic salary and expected hours', function () {
    $salary = new EmployeeSalary(['basic_salary' => 8000, 'rate_type' => 'hourly', 'expected_units' => 160]);
    $rates  = $salary->rateBreakdown(8, 5, 22);

    expect($rates['hourly_rate'])->toBe(50.0)
        ->and($rates['daily_rate'])->toBe(400.0)
        ->and($rates['configured_rate'])->toBe(50.0)
        ->and($rates['monthly_rate'])->toBe(8000.0)
        ->and($rates['expected_units'])->toBe(160.0);
});

test('the daily rate of a daily salary is the basic salary over the expected days', function () {
    $salary = new EmployeeSalary(['basic_salary' => 8000, 'rate_type' => 'daily', 'expected_units' => 20]);
    $rates  = $salary->rateBreakdown(8, 5, 22);

    expect($rates['daily_rate'])->toBe(400.0)
        ->and($rates['hourly_rate'])->toBe(50.0)
        ->and($rates['notional_pay'])->toBe(8000.0);
});

test('component quantities come only from component lines of the sheet', function () {
    $quantities = ActualTimePay::componentQuantities([
        'base' => 160,
        'component:7' => 12.5,
        'component:9' => 0,
        'component:x' => 3,
    ]);

    expect($quantities)->toBe([7 => 12.5, 9 => 0.0]);
});

test('an hourly component uses the entered quantity instead of its stored one', function () {
    $component = new SalaryComponent();
    $component->setRawAttributes(['calculation_type' => 'hourly', 'default_amount' => 10]);

    expect($component->calculateAmount(10000, 50.0, 400.0))->toBe(500.0)
        ->and($component->calculateAmount(10000, 50.0, 400.0, 30.0))->toBe(1500.0);
});

test('a daily component uses the entered quantity instead of its stored one', function () {
    $component = new SalaryComponent();
    $component->setRawAttributes(['calculation_type' => 'daily', 'default_amount' => 2]);

    expect($component->calculateAmount(10000, 50.0, 400.0, 5.0))->toBe(2000.0);
});

test('the unit for each rate type', function () {
    expect(ActualTimePay::unitFor('hourly'))->toBe('hours')
        ->and(ActualTimePay::unitFor('daily'))->toBe('days')
        ->and(ActualTimePay::unitFor('monthly'))->toBeNull()
        ->and(ActualTimePay::componentKey(12))->toBe('component:12');
});
