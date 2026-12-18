<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\SalaryComponent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EmployeeSalaryController extends Controller
{
    public function index(Request $request)
    {
        if (Auth::user()->can('manage-employee-salaries')) {
            // Auto-create salary records for employees who don't have one
            $companyEmployees = User::with('employee')
                ->where('type', 'employee')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')
                ->get();
            // if (Auth::user()->can('manage-any-employee-salaries')) {
            //     foreach ($companyEmployees as $employee) {
            //         $exists = EmployeeSalary::where('employee_id', $employee->id)->exists();
            //         if (!$exists) {
            //             EmployeeSalary::create([
            //                 'employee_id' => $employee->id,
            //                 'basic_salary' => $employee->employee?->base_salary ?? 0,
            //                 'components' => null,
            //                 'is_active' => true,
            //                 'created_by' => creatorId(),
            //             ]);
            //         } else {
            //             if (is_null($employee->employee->base_salary)) {
            //                 // If base salary is null in employee table then it will update the employee salary in employee table
            //                 $getEmployeeBaseSalary = EmployeeSalary::where('employee_id', $employee->employee->user_id)->first();
            //                 if ($getEmployeeBaseSalary) {
            //                     $employee->employee->base_salary = $getEmployeeBaseSalary->basic_salary;
            //                     $employee->employee->save();
            //                 }
            //             } else {
            //                 // If salary update on employee table it will automatically affect on Employee salary table
            //                 $getEmployeeBaseSalary = EmployeeSalary::where('employee_id', $employee->employee->user_id)->first();
            //                 if ($getEmployeeBaseSalary) {
            //                     $getEmployeeBaseSalary->basic_salary = $employee->employee->base_salary;
            //                     $getEmployeeBaseSalary->save();
            //                 }
            //             }
            //         }
            //     }
            // }

            if (Auth::user()->can('manage-any-employee-salaries')) {
                foreach ($companyEmployees as $employee) {

                    // Safety check: employee relation must exist
                    if (!isset($employee->employee)) {
                        continue;
                    }

                    $employeeModel = $employee->employee;

                    // Fetch the ACTIVE salary record only. Item 7c keeps retired
                    // (is_active = false) history rows, and this base-salary sync
                    // must never touch them or it would overwrite the rate history.
                    $employeeSalary = EmployeeSalary::where('employee_id', $employee->id)
                        ->where('is_active', true)
                        ->first();

                    // If salary record does not exist → create
                    if (!$employeeSalary) {

                        EmployeeSalary::create([
                            'employee_id' => $employee->id,
                            'basic_salary' => $employeeModel->base_salary ?? 0,
                            'components' => null,
                            'is_active' => true,
                            'created_by' => creatorId(),
                        ]);

                        continue;
                    }

                    // If base_salary is NULL in employee table → update employee table
                    if (is_null($employeeModel->base_salary)) {

                        if (!is_null($employeeSalary->basic_salary)) {
                            $employeeModel->base_salary = $employeeSalary->basic_salary;
                            $employeeModel->save();
                        }
                    }
                    // If base_salary exists → update salary table
                    else {

                        if ($employeeSalary->basic_salary != $employeeModel->base_salary) {
                            $employeeSalary->basic_salary = $employeeModel->base_salary;
                            $employeeSalary->save();
                        }
                    }
                }
            }

            $query = EmployeeSalary::with(['employee', 'creator'])->where(function ($q) {
                if (Auth::user()->can('manage-any-employee-salaries')) {
                    $q->whereIn('created_by', getCompanyAndUsersId());
                } elseif (Auth::user()->can('manage-own-employee-salaries')) {
                    $q->where('created_by', Auth::id())->orWhere('employee_id', Auth::id())->where('is_active', 1);
                } else {
                    $q->whereRaw('1 = 0');
                }
            });

            // Handle search
            if ($request->has('search') && !empty($request->search)) {
                $query->where(function ($q) use ($request) {
                    $q->whereHas('employee', function ($subQ) use ($request) {
                        $subQ->where('name', 'like', '%' . $request->search . '%');
                    });
                });
            }

            // Handle employee filter
            if ($request->has('employee_id') && !empty($request->employee_id) && $request->employee_id !== 'all') {
                $query->where('employee_id', $request->employee_id);
            }



            // Show current salaries by default. Rows retired by a rate change
            // (item 7c history) appear only when asked for, so each employee is
            // listed once instead of looking like a duplicate.
            $status = $request->input('is_active') ?: 'active';
            if ($status === 'active' || $status === 'inactive') {
                $query->where('is_active', $status === 'active');
            }

            // Handle sorting
            if ($request->has('sort_field') && !empty($request->sort_field)) {
                $sortField = $request->sort_field;
                $sortDirection = $request->sort_direction ?? 'asc';

                if ($sortField === 'basic_salary') {
                    $query->orderBy('basic_salary', $sortDirection);
                } else {
                    $query->orderBy('id', 'desc');
                }
            } else {
                $query->orderBy('id', 'desc');
            }

            $employeeSalaries = $query->paginate($request->per_page ?? 10)->withQueryString();

            // Load component names and types for each salary record
            $employeeSalaries->getCollection()->transform(function ($salary) {
                $normalised = $salary->getNormalisedComponents();
                if (!empty($normalised)) {
                    $ids = array_column($normalised, 'id');
                    $components = SalaryComponent::whereIn('id', $ids)
                        ->whereIn('created_by', getCompanyAndUsersId())
                        ->get(['id', 'name', 'type', 'calculation_type']);
                    $salary->component_names = $components->pluck('name')->toArray();
                    // Send the payroll bucket (earning/employer/deduction) rather than
                    // the raw component type so the UI badge can't drift when new
                    // component types are added (e.g. income/benefit/leave are earnings).
                    $salary->component_types = $components->map(function (SalaryComponent $c) {
                        if ($c->isEarning()) {
                            return 'earning';
                        }
                        if ($c->isEmployerContribution()) {
                            return 'employer';
                        }
                        return 'deduction';
                    })->toArray();
                } else {
                    $salary->component_names = [];
                    $salary->component_types = [];
                }
                return $salary;
            });


            // Get employees for filter dropdown
            $employees = User::where('type', 'employee')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->get(['id', 'name']);

            // All components (for displaying existing assignments, even inactive ones)
            $salaryComponents = SalaryComponent::whereIn('created_by', getCompanyAndUsersId())
                ->get(['id', 'name', 'type', 'calculation_type', 'default_amount', 'percentage_of_basic', 'status']);
            $salaryComponents->each(function (SalaryComponent $component) {
                $component->setAttribute('type_label', $component->componentType()->label());
                $component->setAttribute('is_earning', $component->isEarning());
                $component->setAttribute('is_deduction', $component->isDeduction());
                $component->setAttribute('is_employer_contribution', $component->isEmployerContribution());
            });

            return Inertia::render('hr/employee-salaries/index', [
                'employeeSalaries' => $employeeSalaries,
                'employees' => $this->getFilteredEmployees(),
                'salaryComponents' => $salaryComponents,
                // Default expected hours or days for hourly and daily salaries.
                'workSchedule' => \App\Models\PayrollRun::resolveWorkSchedule(settings()),
                'filters' => array_merge(
                    $request->all(['search', 'employee_id', 'is_active', 'sort_field', 'sort_direction', 'per_page']),
                    ['is_active' => $status]
                ),
            ]);
        } else {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }
    }

    private function getFilteredEmployees()
    {
        // Get employees for filter dropdown (compatible with getFilteredEmployees logic)
        $employeeQuery = Employee::whereIn('created_by', getCompanyAndUsersId());

        if (Auth::user()->can('manage-own-employee-salaries') && !Auth::user()->can('manage-any-employee-salaries')) {
            $employeeQuery->where(function ($q) {
                $q->where('created_by', Auth::id())->orWhere('user_id', Auth::id());
            });
        }

        $employees = User::emp()
            ->with('employee')
            ->whereIn('created_by', getCompanyAndUsersId())
            ->where('status', 'active')
            ->whereIn('id', $employeeQuery->pluck('user_id'))
            ->select('id', 'name')
            ->get()
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'employee_id' => $user->employee->employee_id ?? '',
                ];
            });
        return $employees;
    }

    public function store(Request $request)
    {
        $request->validate([
            'employee_id'  => 'required|exists:users,id',
            'basic_salary' => 'required|numeric|min:0',
            'rate_type'    => 'nullable|in:monthly,hourly,daily,weekly,fortnightly',
            'expected_units' => 'nullable|numeric|gt:0|max:744',
            'components'   => 'nullable|array',
            'notes'        => 'nullable|string',
        ]);

        // Normalise and validate components after normalisation
        $components = $this->normaliseAndValidateComponents($request->input('components', []));
        if ($components === false) {
            return redirect()->back()->with('error', __('One or more salary components are invalid.'));
        }

        // Check if employee already has an ACTIVE salary (history records are kept
        // as inactive rows, so only the active one blocks a new create).
        $exists = EmployeeSalary::where('employee_id', $request->employee_id)
            ->where('is_active', true)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->exists();

        if ($exists) {
            return redirect()->back()->with('error', __('Employee already has a salary record. Please update the existing one.'));
        }

        EmployeeSalary::create([
            'employee_id'    => $request->employee_id,
            'basic_salary'   => $request->basic_salary,
            'rate_type'      => $request->input('rate_type', 'monthly'),
            'expected_units' => $this->expectedUnitsFor($request->input('rate_type', 'monthly'), $request->input('expected_units')),
            'effective_from' => now()->toDateString(),
            'components'     => $components,
            'notes'          => $request->notes,
            'created_by'     => creatorId(),
            'is_active'      => true,
        ]);

        return redirect()->back()->with('success', __('Employee salary created successfully.'));
    }



    public function update(Request $request, $employeeSalaryId)
    {
        $employeeSalary = EmployeeSalary::where('id', $employeeSalaryId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($employeeSalary) {
            // A retired row is history (item 7c). Editing it used to create
            // another ACTIVE row next to the current one, and payroll then paid
            // from whichever active row came first. Only the current salary is
            // editable.
            if (! $employeeSalary->is_active) {
                return redirect()->back()->with('error', __('This is a past salary kept as history, so it cannot be edited. Edit the employee\'s current salary instead.'));
            }

            try {
                $validated = $request->validate([
                    'employee_id'  => 'required|exists:users,id',
                    'basic_salary' => 'required|numeric|min:0',
                    'rate_type'    => 'nullable|in:monthly,hourly,daily,weekly,fortnightly',
                    'expected_units' => 'nullable|numeric|gt:0|max:744',
                    'components'   => 'nullable|array',
                    'is_active'    => 'boolean',
                    'notes'        => 'nullable|string',
                ]);

                $components = $this->normaliseAndValidateComponents($request->input('components', []));
                if ($components === false) {
                    return redirect()->back()->with('error', __('One or more salary components are invalid.'));
                }
                $validated['components'] = $components;

                $newRateType = $request->input('rate_type', $employeeSalary->rate_type ?? 'monthly');
                $expectedUnits = $this->expectedUnitsFor($newRateType, $request->input('expected_units'));

                // Item 7c: keep payroll history when the RATE or RATE TYPE changes.
                // Instead of overwriting, we retire the current record (is_active =
                // false, keeping it as history) and create a new active one with an
                // effective_from date. Component/notes-only edits update in place.
                // For hourly and daily pay the expected hours or days set the
                // rate too (basic salary / expected units), so they count as well.
                $rateChanged = (float) $employeeSalary->basic_salary !== (float) $validated['basic_salary']
                    || ($employeeSalary->rate_type ?? 'monthly') !== $newRateType
                    || ($employeeSalary->expected_units === null ? null : round((float) $employeeSalary->expected_units, 2)) !== $expectedUnits;

                if ($rateChanged) {
                    // Retire every active row for the employee, not just this
                    // one, so an employee is always left with exactly one
                    // active salary (this also clears older duplicates).
                    $employeeSalary = DB::transaction(function () use ($employeeSalary, $validated, $newRateType, $expectedUnits, $components) {
                        EmployeeSalary::where('employee_id', $employeeSalary->employee_id)
                            ->where('is_active', true)
                            ->update(['is_active' => false]);

                        return EmployeeSalary::create([
                            'employee_id'    => $employeeSalary->employee_id,
                            'basic_salary'   => $validated['basic_salary'],
                            'rate_type'      => $newRateType,
                            'expected_units' => $expectedUnits,
                            'effective_from' => now()->toDateString(),
                            'components'     => $components,
                            'notes'          => $validated['notes'] ?? null,
                            'is_active'      => true,
                            'created_by'     => creatorId(),
                        ]);
                    });
                } else {
                    $validated['rate_type'] = $newRateType;
                    $validated['expected_units'] = $expectedUnits;
                    $employeeSalary->update($validated);
                }

                // Sync basic salary back to employee profile
                $employee = \App\Models\Employee::where('user_id', $employeeSalary->employee_id)->first();
                if ($employee) {
                    $employee->base_salary = $validated['basic_salary'];
                    $employee->save();
                }

                return redirect()->back()->with('success', __('Employee salary updated successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to update employee salary'));
            }
        } else {
            return redirect()->back()->with('error', __('Employee salary Not Found.'));
        }
    }

    /**
     * Expected hours (hourly) or days (daily) per month: the hourly or daily
     * rate is the basic salary divided by them. Blank means the company's
     * working days and hours. Other rate types keep none.
     */
    private function expectedUnitsFor(?string $rateType, $value): ?float
    {
        if (! in_array($rateType, ['hourly', 'daily'], true) || $value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }

    /**
     * Normalise raw component input and verify each ID belongs to the company.
     * Returns the normalised array on success, or false if any ID is invalid.
     */
    private function normaliseAndValidateComponents(array $raw): array|false
    {
        $normalised = $this->normaliseComponents($raw);

        if (empty($normalised)) {
            return $normalised;
        }

        $ids = array_column($normalised, 'id');

        $validIds = SalaryComponent::whereIn('id', $ids)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->pluck('id')
            ->toArray();

        foreach ($ids as $id) {
            if (!in_array($id, $validIds)) {
                return false;
            }
        }

        return $normalised;
    }

    /**
     * Ensure components are always stored as [{id, amount}] objects.
     * Accepts both the old plain-ID array and the new object array from the frontend.
     */
    private function normaliseComponents(array $raw): array
    {
        if (empty($raw)) {
            return [];
        }

        // Already in object format sent by the new frontend
        if (isset($raw[0]['id'])) {
            return array_map(fn($c) => [
                'id'     => (int) $c['id'],
                'amount' => isset($c['amount']) && $c['amount'] !== '' ? (float) $c['amount'] : null,
            ], $raw);
        }

        // Legacy plain-ID array — no custom amount
        return array_map(fn($id) => ['id' => (int) $id, 'amount' => null], $raw);
    }

    public function destroy($employeeSalaryId)
    {
        $employeeSalary = EmployeeSalary::where('id', $employeeSalaryId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($employeeSalary) {
            try {
                $employeeSalary->delete();
                return redirect()->back()->with('success', __('Employee salary deleted successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to delete employee salary'));
            }
        } else {
            return redirect()->back()->with('error', __('Employee salary Not Found.'));
        }
    }

    public function toggleStatus($employeeSalaryId)
    {
        $employeeSalary = EmployeeSalary::where('id', $employeeSalaryId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($employeeSalary) {
            // Switching a history row back on while the employee has a current
            // salary would leave two active rows for payroll to choose from.
            if (! $employeeSalary->is_active) {
                $hasCurrent = EmployeeSalary::where('employee_id', $employeeSalary->employee_id)
                    ->where('is_active', true)
                    ->exists();
                if ($hasCurrent) {
                    return redirect()->back()->with('error', __('This employee already has a current salary. Edit that one instead.'));
                }
            }

            try {
                $employeeSalary->is_active = !$employeeSalary->is_active;
                $employeeSalary->save();

                return redirect()->back()->with('success', __('Employee salary status updated successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to update employee salary status'));
            }
        } else {
            return redirect()->back()->with('error', __('Employee salary Not Found.'));
        }
    }

    public function showPayroll($employeeSalaryId)
    {
        if (Auth::user()->can('manage-employee-salaries')) {
            try {
                // $employeeSalary = EmployeeSalary::where('id', $employeeSalaryId)
                //     ->whereIn('created_by', getCompanyAndUsersId())
                //     ->with('employee')
                //     ->first();

                $employeeSalary = EmployeeSalary::with(['employee'])
                    ->where('id', $employeeSalaryId)
                    ->where(function ($q) {
                        if (Auth::user()->can('manage-any-employee-salaries')) {
                            $q->whereIn('created_by', getCompanyAndUsersId());
                        } elseif (Auth::user()->can('manage-own-employee-salaries')) {
                            $q->where('created_by', Auth::id())->orWhere('employee_id', Auth::id())->where('is_active', 1);
                        } else {
                            $q->whereRaw('1 = 0');
                        }
                    })->first();

                if (!$employeeSalary) {
                    return redirect()->route('hr.employee-salaries.index')
                        ->with('error', __('Employee salary record not found.'));
                }

                // Get payroll runs for this employee
                $payrollRuns = \App\Models\PayrollRun::whereIn('created_by', getCompanyAndUsersId())
                    ->whereHas('payrollEntries', function ($query) use ($employeeSalary) {
                        $query->where('employee_id', $employeeSalary->employee_id);
                    })
                    ->orderBy('pay_period_end', 'desc')
                    ->get(['id', 'title', 'pay_period_start', 'pay_period_end', 'status']);

                if ($payrollRuns->isEmpty()) {
                    return redirect()->route('hr.employee-salaries.index')
                        ->with('error', __('No payroll runs found for this employee.'));
                }

                // Get the latest payroll run
                $latestPayrollRun = $payrollRuns->first();

                return Inertia::render('hr/employee-salaries/payroll-calculation', [
                    'employeeSalary' => $employeeSalary,
                    'payrollRuns' => $payrollRuns,
                    'selectedPayrollRun' => $latestPayrollRun,
                    'payrollData' => $this->getPayrollCalculationData($employeeSalary, $latestPayrollRun)
                ]);
            } catch (\Exception $e) {
                return redirect()->route('hr.employee-salaries.index')
                    ->with('error', __('Failed to load payroll calculation.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }
    }

    public function getPayrollCalculation($employeeSalaryId, $payrollRunId)
    {
        try {
            $employeeSalary = EmployeeSalary::where('id', $employeeSalaryId)
                ->whereIn('created_by', getCompanyAndUsersId())
                ->with('employee')
                ->first();

            $payrollRun = \App\Models\PayrollRun::where('id', $payrollRunId)
                ->whereIn('created_by', getCompanyAndUsersId())
                ->first();

            if (!$employeeSalary || !$payrollRun) {
                return response()->json(['error' => 'Record not found'], 404);
            }

            $payrollData = $this->getPayrollCalculationData($employeeSalary, $payrollRun);

            return response()->json($payrollData);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to calculate payroll'], 500);
        }
    }

    private function getPayrollCalculationData($employeeSalary, $payrollRun)
    {
        // Get payroll entry for this employee and payroll run
        $payrollEntry = \App\Models\PayrollEntry::where('employee_id', $employeeSalary->employee_id)
            ->where('payroll_run_id', $payrollRun->id)
            ->first();

        if (!$payrollEntry) {
            return [
                'payrollEntry' => null,
                'salaryBreakdown' => ['earnings' => [], 'deductions' => []],
                'attendanceSummary' => [],
                'payrollCalculation' => ['net_salary' => 0, 'total_earnings' => 0, 'total_deductions' => 0],
                'attendanceRecords' => []
            ];
        }

        // Get attendance records for the payroll period
        $attendanceRecords = \App\Models\AttendanceRecord::where('employee_id', $employeeSalary->employee_id)
            ->whereBetween('date', [$payrollRun->pay_period_start, $payrollRun->pay_period_end])
            ->orderBy('date')
            ->get();

        // Calculate attendance summary from payroll entry
        $attendanceSummary = [
            'total_working_days' => $payrollEntry->working_days,
            'present_days' => $payrollEntry->present_days,
            'absent_days' => $payrollEntry->absent_days,
            'half_days' => $payrollEntry->half_days,
            'leave_days' => $payrollEntry->paid_leave_days,
            'holiday_days' => $payrollEntry->holiday_days,
            'overtime_hours' => $payrollEntry->overtime_hours,
            'unpaid_leave_days' => $payrollEntry->unpaid_leave_days,
            'unpaid_leave_from_leave' => $payrollEntry->unpaid_leave_days - $payrollEntry->absent_days - ($payrollEntry->half_days * 0.5)
        ];

        // Get salary breakdown from payroll entry
        $salaryBreakdown = [
            'earnings' => is_array($payrollEntry->earnings_breakdown) ? $payrollEntry->earnings_breakdown : json_decode($payrollEntry->earnings_breakdown ?? '{}', true),
            'deductions' => is_array($payrollEntry->deductions_breakdown) ? $payrollEntry->deductions_breakdown : json_decode($payrollEntry->deductions_breakdown ?? '{}', true)
        ];

        $payrollCalculation = [
            'net_salary' => $payrollEntry->net_pay,
            'total_earnings' => $payrollEntry->total_earnings,
            'total_deductions' => $payrollEntry->total_deductions,
            'per_day_salary' => $payrollEntry->per_day_salary ?? 0,
            'overtime_amount' => $payrollEntry->overtime_amount ?? 0
        ];

        return [
            'payrollEntry' => $payrollEntry,
            'salaryBreakdown' => $salaryBreakdown,
            'attendanceSummary' => $attendanceSummary,
            'payrollCalculation' => $payrollCalculation,
            'attendanceRecords' => $attendanceRecords,
            'currentMonth' => $payrollRun->pay_period_end
        ];
    }

    private function calculateAttendanceSummary($attendanceRecords, $payrollRun)
    {
        $summary = [
            'total_working_days' => 0,
            'present_days' => 0,
            'absent_days' => 0,
            'half_days' => 0,
            'leave_days' => 0,
            'holiday_days' => 0,
            'overtime_hours' => 0,
            'unpaid_leave_days' => 0,
            'unpaid_leave_from_leave' => 0
        ];

        foreach ($attendanceRecords as $record) {
            switch ($record->status) {
                case 'present':
                    $summary['present_days']++;
                    break;
                case 'absent':
                    $summary['absent_days']++;
                    break;
                case 'half_day':
                    $summary['half_days']++;
                    break;
                case 'on_leave':
                    $summary['leave_days']++;
                    break;
                case 'holiday':
                    $summary['holiday_days']++;
                    break;
            }

            if ($record->overtime_hours > 0) {
                $summary['overtime_hours'] += $record->overtime_hours;
            }
        }

        // Calculate total working days (excluding holidays)
        $summary['total_working_days'] = $summary['present_days'] + $summary['absent_days'] + $summary['half_days'] + $summary['leave_days'];

        // Calculate unpaid leave days
        $summary['unpaid_leave_days'] = $summary['absent_days'] + ($summary['half_days'] * 0.5);

        return $summary;
    }
}
