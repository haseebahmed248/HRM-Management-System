<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeGratuity;
use App\Models\EmployeeGratuityRate;
use App\Models\GratuityTransaction;
use App\Support\GratuityLedger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Gratuity: an agreed percentage of basic pay built up with every payroll
 * (PayrollRun::recordGratuityAccrual) and paid out later with Pay Now, in
 * full or in part. This controller manages the settings, opening balances,
 * payments, history and the balances report.
 *
 * Only employees the user may see in payroll are listed or touched: the
 * company's employees, within the user's senior/junior payroll tiers.
 */
class GratuityController extends Controller
{
    public function index(Request $request)
    {
        if (! Auth::user()->can('manage-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        [$from, $to] = $this->period($request);

        $query = $this->employeesQuery()
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->select('employees.*')
            ->orderBy('users.name');

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', $search)->orWhere('employees.employee_id', 'like', $search);
            });
        }

        $accountEmployeeIds = EmployeeGratuity::whereIn('created_by', getCompanyAndUsersId())->pluck('employee_id');
        $show = $request->get('show', 'all');
        if ($show === 'with') {
            $query->whereIn('employees.user_id', $accountEmployeeIds);
        } elseif ($show === 'without') {
            $query->whereNotIn('employees.user_id', $accountEmployeeIds);
        }

        $employees = $query->paginate($request->per_page ?? 25)->withQueryString();
        $rows = $this->rowsFor(collect($employees->items()), $from, $to);
        $employees->setCollection(collect($rows));

        return Inertia::render('hr/gratuity/index', [
            'employees' => $employees,
            'summary'   => $this->summary($from, $to),
            'filters'   => array_merge(
                $request->all(['search', 'show', 'per_page']),
                ['from' => $from, 'to' => $to]
            ),
        ]);
    }

    /** Settings history and ledger of one employee, for the history dialog. */
    public function history($employeeId)
    {
        if (! Auth::user()->can('manage-gratuity')) {
            return response()->json(['message' => __('Permission Denied.')], 403);
        }

        $employee = $this->findEmployee((int) $employeeId);
        if (! $employee) {
            return response()->json(['message' => __('Employee not found.')], 404);
        }

        $account = EmployeeGratuity::where('employee_id', $employee->user_id)
            ->with(['rates.setBy:id,name', 'transactions.payrollRun:id,title', 'transactions.processedBy:id,name', 'transactions.reversal:id,reverses_id'])
            ->first();

        if (! $account) {
            return response()->json(['rates' => [], 'transactions' => [], 'totals' => ['accrued' => 0, 'paid' => 0, 'balance' => 0]]);
        }

        $byId = $account->transactions->keyBy('id');
        $ledger = GratuityLedger::withRunningBalance($account->transactions->map(fn (GratuityTransaction $t) => [
            'id'               => $t->id,
            'type'             => $t->type,
            'amount'           => (float) $t->amount,
            'transaction_date' => $t->transaction_date?->toDateString(),
        ])->all());

        $transactions = collect($ledger)->reverse()->values()->map(function (array $row) use ($byId) {
            /** @var GratuityTransaction $t */
            $t = $byId[$row['id']];

            return [
                'id'            => $t->id,
                'type'          => $t->type,
                'type_label'    => __(GratuityTransaction::TYPES[$t->type] ?? $t->type),
                'amount'        => round((float) $t->amount, 2),
                'rate'          => $t->rate !== null ? (float) $t->rate : null,
                'base_amount'   => $t->base_amount !== null ? (float) $t->base_amount : null,
                'date'          => $t->transaction_date?->toDateString(),
                'source'        => $t->type === 'accrual' ? ($t->payrollRun?->title ?? __('Payroll')) : ($t->reference ?: null),
                'notes'         => $t->notes,
                'processed_by'  => $t->processedBy?->name,
                'balance_after' => $row['balance_after'],
                'reversed'      => $t->type === 'payment' && $t->reversal !== null,
                'can_reverse'   => $t->type === 'payment' && $t->reversal === null,
            ];
        });

        $rates = $account->rates->sortByDesc(fn ($r) => [$r->effective_from?->toDateString(), $r->id])->values()
            ->map(fn (EmployeeGratuityRate $r) => [
                'id'             => $r->id,
                'is_enabled'     => (bool) $r->is_enabled,
                'rate'           => (float) $r->rate,
                'effective_from' => $r->effective_from?->toDateString(),
                'notes'          => $r->notes,
                'set_by'         => $r->setBy?->name,
                'set_at'         => $r->created_at?->toDateTimeString(),
            ]);

        return response()->json([
            'rates'        => $rates,
            'transactions' => $transactions,
            'totals'       => GratuityLedger::totals($ledger),
        ]);
    }

    /** Switch gratuity on or off, or change the percentage, from a date. */
    public function saveSettings(Request $request, $employeeId)
    {
        if (! Auth::user()->can('edit-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        $employee = $this->findEmployee((int) $employeeId);
        if (! $employee) {
            return redirect()->back()->with('error', __('Employee not found.'));
        }

        $validated = $request->validate([
            'is_enabled'     => 'required|boolean',
            'rate'           => 'required_if:is_enabled,true,1|nullable|numeric|min:0.01|max:100',
            'effective_from' => 'required|date',
            'notes'          => 'nullable|string|max:255',
        ]);

        $account = EmployeeGratuity::firstOrCreate(
            ['employee_id' => $employee->user_id],
            ['created_by' => creatorId()]
        );

        $enabled = (bool) $validated['is_enabled'];
        $previous = $account->rateOn(Carbon::parse($validated['effective_from'])->toDateString());
        $rate = $enabled
            ? round((float) $validated['rate'], 2)
            : (float) ($previous['rate'] ?? 0);

        EmployeeGratuityRate::create([
            'employee_gratuity_id' => $account->id,
            'is_enabled'           => $enabled,
            'rate'                 => $rate,
            'effective_from'       => Carbon::parse($validated['effective_from'])->toDateString(),
            'notes'                => $validated['notes'] ?? null,
            'set_by'               => Auth::id(),
        ]);

        AuditLog::record(
            'employee',
            'updated',
            $employee->user?->name,
            $enabled
                ? __('Gratuity set to :rate% from :date.', ['rate' => $rate, 'date' => $validated['effective_from']])
                : __('Gratuity switched off from :date.', ['date' => $validated['effective_from']]),
            ['gratuity' => [
                'old' => $previous ? ($previous['is_enabled'] ? $previous['rate'] . '%' : 'off') : null,
                'new' => $enabled ? $rate . '%' : 'off',
            ]],
            $account
        );

        return redirect()->back()->with('success', $enabled
            ? __('Gratuity saved. Payroll runs processed from now on use :rate%. Runs already processed keep their figures unless unlocked and processed again.', ['rate' => $rate])
            : __('Gratuity switched off. Payroll runs processed from now on will not build it up.'));
    }

    /** Gratuity already owed before the system was used. One per employee. */
    public function storeOpening(Request $request, $employeeId)
    {
        if (! Auth::user()->can('edit-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        $employee = $this->findEmployee((int) $employeeId);
        if (! $employee) {
            return redirect()->back()->with('error', __('Employee not found.'));
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'date'   => 'required|date',
            'notes'  => 'nullable|string|max:255',
        ]);

        $created = DB::transaction(function () use ($employee, $validated) {
            $account = EmployeeGratuity::firstOrCreate(
                ['employee_id' => $employee->user_id],
                ['created_by' => creatorId()]
            );
            $account = EmployeeGratuity::whereKey($account->id)->lockForUpdate()->first();

            if ($account->transactions()->where('type', 'opening')->exists()) {
                return null;
            }

            return GratuityTransaction::create([
                'employee_gratuity_id' => $account->id,
                'employee_id'          => $employee->user_id,
                'type'                 => 'opening',
                'amount'               => round((float) $validated['amount'], 2),
                'transaction_date'     => Carbon::parse($validated['date'])->toDateString(),
                'notes'                => $validated['notes'] ?? null,
                'processed_by'         => Auth::id(),
                'created_by'           => creatorId(),
            ]);
        });

        if (! $created) {
            return redirect()->back()->with('error', __('This employee already has an opening balance.'));
        }

        AuditLog::record('employee', 'updated', $employee->user?->name,
            __('Gratuity opening balance of :amount recorded.', ['amount' => number_format((float) $created->amount, 2)]),
            null, $created);

        return redirect()->back()->with('success', __('Opening balance recorded.'));
    }

    /** Pay Now: pay out part or all of the open balance. */
    public function pay(Request $request, $employeeId)
    {
        if (! Auth::user()->can('pay-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        $employee = $this->findEmployee((int) $employeeId);
        if (! $employee) {
            return redirect()->back()->with('error', __('Employee not found.'));
        }

        $validated = $request->validate([
            'amount'      => 'required|numeric|min:0.01',
            'paid_on'     => 'required|date',
            'reference'   => 'nullable|string|max:100',
            'notes'       => 'nullable|string|max:255',
            'request_key' => 'required|string|max:64',
        ]);

        $amount = round((float) $validated['amount'], 2);

        // The account row is locked while the balance is checked and the payment
        // saved, so two payments at once can never take more than the balance.
        // A repeated request (double click, retried request) carries the same
        // key and is recorded once.
        $result = DB::transaction(function () use ($employee, $validated, $amount) {
            $account = EmployeeGratuity::where('employee_id', $employee->user_id)->lockForUpdate()->first();
            if (! $account) {
                return ['error' => __('This employee has no gratuity balance.')];
            }

            if (GratuityTransaction::where('request_key', $validated['request_key'])->exists()) {
                return ['duplicate' => true];
            }

            $balance = GratuityLedger::balance(
                $account->transactions()->get(['type', 'amount'])->map(fn ($t) => ['type' => $t->type, 'amount' => $t->amount])->all()
            );
            if ($amount > $balance + 0.004) {
                return ['error' => __('Amount cannot be more than the open balance of :balance.', ['balance' => number_format($balance, 2)])];
            }

            $payment = GratuityTransaction::create([
                'employee_gratuity_id' => $account->id,
                'employee_id'          => $employee->user_id,
                'type'                 => 'payment',
                'amount'               => $amount,
                'transaction_date'     => Carbon::parse($validated['paid_on'])->toDateString(),
                'reference'            => $validated['reference'] ?? null,
                'notes'                => $validated['notes'] ?? null,
                'request_key'          => $validated['request_key'],
                'processed_by'         => Auth::id(),
                'created_by'           => creatorId(),
            ]);

            return ['payment' => $payment, 'balance_after' => round($balance - $amount, 2)];
        });

        if (isset($result['error'])) {
            return redirect()->back()->with('error', $result['error']);
        }
        if (isset($result['duplicate'])) {
            return redirect()->back()->with('success', __('This payment was already recorded.'));
        }

        AuditLog::record('employee', 'updated', $employee->user?->name,
            __('Gratuity of :amount paid out. Balance left :balance.', [
                'amount'  => number_format($amount, 2),
                'balance' => number_format($result['balance_after'], 2),
            ]),
            null, $result['payment']);

        return redirect()->back()->with('success', __('Payment of :amount recorded. Balance left :balance.', [
            'amount'  => number_format($amount, 2),
            'balance' => number_format($result['balance_after'], 2),
        ]));
    }

    /** Take back a payment made by mistake. The payment stays in the history. */
    public function reversePayment(Request $request, $employeeId, $transactionId)
    {
        if (! Auth::user()->can('pay-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        $employee = $this->findEmployee((int) $employeeId);
        if (! $employee) {
            return redirect()->back()->with('error', __('Employee not found.'));
        }

        $validated = $request->validate(['reason' => 'required|string|max:255']);

        $reversal = DB::transaction(function () use ($employee, $transactionId, $validated) {
            $account = EmployeeGratuity::where('employee_id', $employee->user_id)->lockForUpdate()->first();
            $payment = $account?->transactions()->where('id', (int) $transactionId)->where('type', 'payment')->first();
            if (! $payment || GratuityTransaction::where('reverses_id', $payment->id)->exists()) {
                return null;
            }

            return GratuityTransaction::create([
                'employee_gratuity_id' => $account->id,
                'employee_id'          => $employee->user_id,
                'type'                 => 'reversal',
                'amount'               => $payment->amount,
                'transaction_date'     => now()->toDateString(),
                'reverses_id'          => $payment->id,
                'reference'            => $payment->reference,
                'notes'                => $validated['reason'],
                'processed_by'         => Auth::id(),
                'created_by'           => creatorId(),
            ]);
        });

        if (! $reversal) {
            return redirect()->back()->with('error', __('Payment not found or already reversed.'));
        }

        AuditLog::record('employee', 'updated', $employee->user?->name,
            __('Gratuity payment of :amount reversed: :reason', [
                'amount' => number_format((float) $reversal->amount, 2),
                'reason' => $validated['reason'],
            ]),
            null, $reversal);

        return redirect()->back()->with('success', __('Payment reversed. The amount is back in the open balance.'));
    }

    /** Gratuity balances report (CSV / Excel / PDF), in the standard report frame. */
    public function export(Request $request)
    {
        if (! Auth::user()->can('manage-gratuity')) {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        [$from, $to] = $this->period($request);

        $employees = $this->employeesQuery()
            ->whereIn('employees.user_id', EmployeeGratuity::whereIn('created_by', getCompanyAndUsersId())->pluck('employee_id'))
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->select('employees.*')
            ->orderBy('users.name')
            ->get();

        $rows = collect($this->rowsFor($employees, $from, $to));
        $fmt = fn ($v) => number_format((float) $v, 2, '.', ',');

        $tableRows = $rows->map(fn ($r) => [
            $r['name'],
            $r['employee_code'],
            $r['enabled'] ? __('On') : __('Off'),
            $r['rate'] !== null ? $r['rate'] . '%' : '',
            $fmt($r['period_accrued']),
            $fmt($r['period_paid']),
            $fmt($r['accrued']),
            $fmt($r['paid']),
            $fmt($r['balance']),
        ])->all();
        $tableRows[] = [__('TOTALS'), '', '', '',
            $fmt($rows->sum('period_accrued')), $fmt($rows->sum('period_paid')),
            $fmt($rows->sum('accrued')), $fmt($rows->sum('paid')), $fmt($rows->sum('balance'))];

        $sections = [
            ['type' => 'title', 'content' => 'Gratuity Balances'],
            ['type' => 'info', 'rows' => [
                ['Period', Carbon::parse($from)->format('d M Y') . ' to ' . Carbon::parse($to)->format('d M Y')],
                ['As At', now()->format('d M Y')],
                ['Employees Listed', $rows->count()],
                ['Total Gratuity Owed', $fmt($rows->sum('balance'))],
            ]],
            ['type' => 'blank'],
            ['type' => 'table', 'title' => 'Gratuity by Employee', 'headers' => [
                'Employee', 'Employee ID', 'Gratuity', 'Rate',
                'Built Up in Period', 'Paid in Period', 'Built Up to Date', 'Paid to Date', 'Balance Owed',
            ], 'rows' => $tableRows],
        ];

        $format = in_array($request->get('format'), ['csv', 'excel', 'pdf'], true) ? $request->get('format') : 'csv';

        return app(ZambiaReportController::class)->exportSections($format, 'Gratuity_' . now()->format('Y_m_d'), $sections);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /** Employees the user may see in payroll: the company's, within the payroll tiers. */
    private function employeesQuery()
    {
        $query = Employee::query()->with(['user:id,name'])->forCurrentPayrollTiers();

        if (Auth::user()->can('manage-any-gratuity')) {
            $query->whereIn('employees.created_by', getCompanyAndUsersId());
        } elseif (Auth::user()->can('manage-own-gratuity')) {
            $query->where('employees.created_by', Auth::id());
        } else {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function findEmployee(int $userId): ?Employee
    {
        return $this->employeesQuery()->where('employees.user_id', $userId)->first();
    }

    /** Report period, defaulting to this calendar year so far. */
    private function period(Request $request): array
    {
        try {
            $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfYear()->toDateString();
            $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();
        } catch (\Throwable $e) {
            $from = now()->startOfYear()->toDateString();
            $to = now()->toDateString();
        }

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /**
     * One row per employee: the setting in force today, totals to date and
     * totals within the period. Two grouped queries for the whole page.
     */
    private function rowsFor($employees, string $from, string $to): array
    {
        $userIds = $employees->pluck('user_id')->all();
        $accounts = EmployeeGratuity::whereIn('employee_id', $userIds)->with('rates')->get()->keyBy('employee_id');
        $accountIds = $accounts->pluck('id')->all();

        $allTime = $this->sumsByAccount($accountIds);
        $inPeriod = $this->sumsByAccount($accountIds, $from, $to);
        $hasOpening = GratuityTransaction::whereIn('employee_gratuity_id', $accountIds)->where('type', 'opening')
            ->pluck('employee_gratuity_id')->flip();
        $today = now()->toDateString();

        return $employees->map(function (Employee $employee) use ($accounts, $allTime, $inPeriod, $hasOpening, $today) {
            $account = $accounts->get($employee->user_id);
            $setting = $account?->rateOn($today);
            $totals = GratuityLedger::totals($account ? ($allTime[$account->id] ?? []) : []);
            $period = GratuityLedger::totals($account ? ($inPeriod[$account->id] ?? []) : []);

            return [
                'employee_id'     => $employee->user_id,
                'name'            => $employee->user?->name ?? '',
                'employee_code'   => $employee->employee_id ?? '',
                'employee_status' => $employee->employee_status,
                'has_account'     => $account !== null,
                'enabled'         => (bool) ($setting['is_enabled'] ?? false),
                'rate'            => $setting ? (float) $setting['rate'] : null,
                'effective_from'  => $setting['effective_from'] ?? null,
                'has_opening'     => $account ? $hasOpening->has($account->id) : false,
                'accrued'         => $totals['accrued'],
                'paid'            => $totals['paid'],
                'balance'         => $totals['balance'],
                'period_accrued'  => $period['accrued'],
                'period_paid'     => $period['paid'],
            ];
        })->values()->all();
    }

    /** @return array<int, array<int, array{type: string, amount: float}>> */
    private function sumsByAccount(array $accountIds, ?string $from = null, ?string $to = null): array
    {
        if (empty($accountIds)) {
            return [];
        }

        $query = GratuityTransaction::whereIn('employee_gratuity_id', $accountIds)
            ->select('employee_gratuity_id', 'type', DB::raw('SUM(amount) as amount'))
            ->groupBy('employee_gratuity_id', 'type');
        if ($from && $to) {
            $query->whereBetween('transaction_date', [$from, $to]);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $out[$row->employee_gratuity_id][] = ['type' => $row->type, 'amount' => (float) $row->amount];
        }

        return $out;
    }

    /** Totals across every employee the user may see, not just this page. */
    private function summary(string $from, string $to): array
    {
        $userIds = $this->employeesQuery()->pluck('employees.user_id')->all();
        $accounts = EmployeeGratuity::whereIn('employee_id', $userIds)->with('rates')->get();
        $accountIds = $accounts->pluck('id')->all();

        $allTime = GratuityLedger::totals(array_merge([], ...array_values($this->sumsByAccount($accountIds))));
        $period = GratuityLedger::totals(array_merge([], ...array_values($this->sumsByAccount($accountIds, $from, $to))));
        $today = now()->toDateString();

        return [
            'owed'           => $allTime['balance'],
            'period_accrued' => $period['accrued'],
            'period_paid'    => $period['paid'],
            'enabled_count'  => $accounts->filter(fn (EmployeeGratuity $a) => (bool) ($a->rateOn($today)['is_enabled'] ?? false))->count(),
        ];
    }
}
