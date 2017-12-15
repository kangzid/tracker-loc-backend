<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use App\Models\HrisPayroll;
use App\Services\ActivityLogService;
use App\Models\HrisPayslip;
use App\Models\HrisOvertime;
use App\Models\HrisClaim;
use App\Models\HrisLoan;
use App\Models\HrisLoanPayment;
use App\Models\Employee;
use App\Models\HrisEmployeeSalary;
use App\Models\HrisEmployeeAllowance;
use App\Models\HrisEmployeeBpjs;
use App\Models\HrisSalaryAdjustmentBatch;
use App\Models\HrisRequest;
use App\Models\HrisRequestPolicy;
use App\Models\HrisContract;
use App\Models\HrisResignation;
use App\Models\HrisPayrollSetting;
use App\Models\HrisAttendanceSetting;
use App\Services\EncryptedStorageService;
use Illuminate\Support\Facades\DB;

class HrisPayrollController extends Controller
{
        private function getTenantId(Request $request)
    {
        $user = $request->user();
        if (!$user && $request->has('token')) {
            $token = $request->query('token');
            $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
            if ($accessToken) {
                $user = $accessToken->tokenable;
            }
        }
        if (!$user) {
            return 2; // Default tenant fallback for active session
        }
        return $user->role === 'employee' ? ($user->employee ? $user->employee->admin_id : ($user->admin_id ?? $user->id)) : ($user->admin_id ?? $user->id);
    }

    public function index(Request $request)
    {
        $year = $request->query('year', date('Y'));
        
        $monthly = HrisPayroll::where('tenant_id', $this->getTenantId($request))
            ->where('payroll_type', 'monthly')
            ->where(function ($q) use ($year) {
                $q->where('year', $year)->orWhereYear('period_start', $year);
            })
            ->withCount('payslips')
            ->latest()
            ->get();

        $daily = HrisPayroll::where('tenant_id', $this->getTenantId($request))
            ->where('payroll_type', 'daily')
            ->where(function ($q) use ($year) {
                $q->whereYear('period_start', $year)->orWhereYear('slip_date', $year);
            })
            ->withCount('payslips')
            ->latest()
            ->get();

        return response()->json([
            'monthly' => $monthly,
            'daily' => $daily,
        ]);
    }

        public function generateMonthly(Request $request)
    {
        $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2020|max:2100',
            'period_start' => 'required|date',
            'period_end' => 'required|date|after_or_equal:period_start',
        ]);

        $tenantId = $request->user()->id;
        $month = $request->month;
        $year = $request->year;

        $code = 'GJ' . $month . $year;
        $batchName = 'Gaji Bulan ' . date('F', mktime(0, 0, 0, $month, 10)) . ' ' . $year;

        return DB::transaction(function () use ($request, $tenantId, $month, $year, $code, $batchName) {
            $payroll = HrisPayroll::create([
                'tenant_id' => $tenantId,
                'payroll_type' => 'monthly',
                'code' => $code,
                'batch_name' => $batchName,
                'month' => $month,
                'year' => $year,
                'period_start' => $request->period_start,
                'period_end' => $request->period_end,
                'status' => 'draft',
                'processed_by' => $tenantId,
            ]);

            // Only fetch active employees
            $employees = Employee::where('admin_id', $tenantId)
                ->where('is_active', 1)
                ->with('user')
                ->get();
            $totalAmount = 0;

            $adjBatch = HrisSalaryAdjustmentBatch::where('tenant_id', $tenantId)
                ->where('month', $month)
                ->where('year', $year)
                ->with('items')
                ->first();

            $absencePolicy = HrisRequestPolicy::where('tenant_id', $tenantId)->where('policy_type', 'absence')->first();
            $sickPolicy = HrisRequestPolicy::where('tenant_id', $tenantId)->where('policy_type', 'sick')->first();

            $periodStartStr = date('Y-m-d', strtotime($request->period_start));
            $periodEndStr = date('Y-m-d', strtotime($request->period_end));

            foreach ($employees as $emp) {
                // 0. Check Resignation / Non-active status
                $resignation = HrisResignation::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'approved')
                    ->first();
                if ($resignation && $resignation->effective_date && $resignation->effective_date < $periodStartStr) {
                    // Employee already resigned before payroll period
                    continue;
                }

                // 0.1 Check Contract validity for this payroll period
                $contracts = HrisContract::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', '!=', 'terminated')
                    ->get();

                $activeContract = null;
                if ($contracts->isNotEmpty()) {
                    // Find a contract covering this payroll period
                    $validContract = $contracts->first(function ($c) use ($periodStartStr, $periodEndStr) {
                        $cStart = date('Y-m-d', strtotime($c->start_date));
                        $cEnd = $c->end_date ? date('Y-m-d', strtotime($c->end_date)) : null;

                        $startOk = $cStart <= $periodEndStr;
                        $endOk = empty($cEnd) || $cEnd >= $periodStartStr;

                        return $startOk && $endOk && ($c->status === 'active' || (empty($c->status) && $endOk));
                    });

                    if (!$validContract) {
                        // Employee has contracts, but none are valid/active for this period (e.g. expired)
                        continue;
                    }
                    $activeContract = $validContract;
                }

                // 1. Basic Salary
                $basicSalary = 0;
                $salaryRecord = HrisEmployeeSalary::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('wage_type', 'Bulanan')
                    ->latest('effective_date')
                    ->first();

                if ($activeContract && (float)$activeContract->basic_salary > 0) {
                    $basicSalary = (float)$activeContract->basic_salary;
                } elseif ($salaryRecord) {
                    $basicSalary = (float)$salaryRecord->amount;
                }

                // 2. Allowances
                $allowances = 0;
                $allowanceRecord = HrisEmployeeAllowance::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->with('items')
                    ->latest('effective_date')
                    ->first();

                if ($activeContract && !empty($activeContract->allowances_json) && is_array($activeContract->allowances_json)) {
                    foreach ($activeContract->allowances_json as $ca) {
                        $allowances += (float)($ca['amount'] ?? 0);
                    }
                } elseif ($allowanceRecord) {
                    $allowances = (float)$allowanceRecord->items->sum('amount');
                }

                // 3. Overtime Pay
                $overtimePay = (float) HrisOvertime::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'approved')
                    ->whereBetween('date', [$request->period_start, $request->period_end])
                    ->sum('total_pay');

                // 4. Loan Deductions (Kasbon)
                $activeLoan = HrisLoan::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'active')
                    ->where('remaining_amount', '>', 0)
                    ->first();
                $loanDeductions = 0;
                if ($activeLoan) {
                    $monthlyDed = (float)($activeLoan->monthly_deduction > 0 ? $activeLoan->monthly_deduction : $activeLoan->amount / max(1, $activeLoan->tenor_months));
                    $loanDeductions = min((float)$activeLoan->remaining_amount, $monthlyDed);
                }

                // 5. BPJS Kesehatan & Ketenagakerjaan
                $bpjsKes = HrisEmployeeBpjs::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('bpjs_type', 'kesehatan')
                    ->latest('effective_date')
                    ->first();
                $bpjsKesehatanAmount = $bpjsKes ? (float)$bpjsKes->amount : 0;

                $bpjsTk = HrisEmployeeBpjs::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('bpjs_type', 'ketenagakerjaan')
                    ->latest('effective_date')
                    ->first();
                $bpjsTkAmount = $bpjsTk ? (float)$bpjsTk->amount : 0;

                // 6. Potongan Kehadiran / Unpaid Leave
                $approvedRequests = HrisRequest::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'approved')
                    ->where(function ($q) use ($request) {
                        $q->whereBetween('start_date', [$request->period_start, $request->period_end])
                          ->orWhereBetween('end_date', [$request->period_start, $request->period_end]);
                    })
                    ->with('leaveType')
                    ->get();

                $unpaidDays = 0;
                foreach ($approvedRequests as $reqItem) {
                    $days = (int)($reqItem->days_count ?? 1);
                    if ($reqItem->request_type === 'izin_absen') {
                        if ($absencePolicy && !$absencePolicy->is_paid) {
                            $unpaidDays += $days;
                        }
                    } elseif ($reqItem->request_type === 'izin_cuti') {
                        if ($reqItem->leaveType && !$reqItem->leaveType->is_paid) {
                            $unpaidDays += $days;
                        }
                    } elseif ($reqItem->request_type === 'izin_sakit') {
                        if ($sickPolicy && !$sickPolicy->is_paid) {
                            $unpaidDays += $days;
                        }
                    }
                }

                // Resolve Working Days Divider from Payroll Settings
                $payrollSetting = HrisPayrollSetting::firstOrCreate(
                    ['tenant_id' => $tenantId],
                    ['working_days_divider_type' => 'fixed_25', 'custom_working_days' => 25]
                );

                $dividerDays = 25;
                if ($payrollSetting->working_days_divider_type === 'fixed_22') {
                    $dividerDays = 22;
                } elseif ($payrollSetting->working_days_divider_type === 'fixed_21') {
                    $dividerDays = 21;
                } elseif ($payrollSetting->working_days_divider_type === 'fixed_20') {
                    $dividerDays = 20;
                } elseif ($payrollSetting->working_days_divider_type === 'calendar_days') {
                    $pStart = Carbon::parse($request->period_start);
                    $pEnd = Carbon::parse($request->period_end);
                    $dividerDays = max(1, $pStart->diffInDays($pEnd) + 1);
                } elseif ($payrollSetting->working_days_divider_type === 'custom') {
                    $dividerDays = max(1, (int)$payrollSetting->custom_working_days);
                }

                $dailyRate = $basicSalary > 0 ? ($basicSalary / $dividerDays) : 0;
                $absenceDeductions = round($unpaidDays * $dailyRate, 2);

                // 7. Adjustments
                $adjAdd = 0;
                $adjDed = 0;
                if ($adjBatch) {
                    $empAdjs = $adjBatch->items->where('employee_id', $emp->id);
                    $adjAdd = (float)$empAdjs->where('type', 'addition')->sum('amount');
                    $adjDed = (float)$empAdjs->where('type', 'deduction')->sum('amount');
                }

                // Net salary calculation
                $netSalary = max(0, ($basicSalary + $allowances + $overtimePay + $adjAdd) - ($bpjsKesehatanAmount + $bpjsTkAmount + $loanDeductions + $absenceDeductions + $adjDed));

                HrisPayslip::create([
                    'payroll_id' => $payroll->id,
                    'employee_id' => $emp->id,
                    'basic_salary' => $basicSalary,
                    'allowances' => $allowances,
                    'overtime_pay' => $overtimePay,
                    'loan_deductions' => $loanDeductions,
                    'absence_deductions' => $absenceDeductions,
                    'reimbursements' => 0,
                    'bpjs_kesehatan' => $bpjsKesehatanAmount,
                    'bpjs_ketenagakerjaan' => $bpjsTkAmount,
                    'adjustments_addition' => $adjAdd,
                    'adjustments_deduction' => $adjDed,
                    'net_salary' => $netSalary,
                    'status' => 'draft',
                ]);

                $totalAmount += $netSalary;
            }

            $payroll->update(['total_amount' => $totalAmount]);
            ActivityLogService::log($request, 'hris_payroll', 'create', "Generate batch payroll bulanan: {$batchName} ({$code}) - Total: Rp " . number_format($totalAmount, 0, ',', '.'));

            return response()->json([
                'message' => 'Payroll bulanan berhasil digenerate!',
                'payroll' => $payroll->load('payslips.employee.user'),
            ], 201);
        });
    }

        public function generateDaily(Request $request)
    {
        $request->validate([
            'slip_date' => 'required|date',
            'period_start' => 'required|date',
            'period_end' => 'required|date|after_or_equal:period_start',
        ]);

        $tenantId = $request->user()->id;
        $slipDateFormatted = date('Ymd', strtotime($request->slip_date));
        $code = 'SGH' . $slipDateFormatted;
        $batchName = 'Slip Gaji Harian ' . date('d/m/Y', strtotime($request->slip_date));

        return DB::transaction(function () use ($request, $tenantId, $code, $batchName) {
            $payroll = HrisPayroll::create([
                'tenant_id' => $tenantId,
                'payroll_type' => 'daily',
                'code' => $code,
                'batch_name' => $batchName,
                'slip_date' => $request->slip_date,
                'period_start' => $request->period_start,
                'period_end' => $request->period_end,
                'status' => 'draft',
                'processed_by' => $tenantId,
            ]);

            $dailySalaries = HrisEmployeeSalary::where('tenant_id', $tenantId)
                ->where('wage_type', 'Harian')
                ->whereHas('employee', function($eq) {
                    $eq->where('is_active', 1);
                })
                ->with('employee.user')
                ->get();

            $totalAmount = 0;
            $periodStartStr = date('Y-m-d', strtotime($request->period_start));
            $periodEndStr = date('Y-m-d', strtotime($request->period_end));

            foreach ($dailySalaries as $sal) {
                $emp = $sal->employee;
                if (!$emp || !$emp->is_active) continue;

                // Check contract
                $contracts = HrisContract::where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', '!=', 'terminated')
                    ->get();

                if ($contracts->isNotEmpty()) {
                    $validContract = $contracts->first(function ($c) use ($periodStartStr, $periodEndStr) {
                        $cStart = date('Y-m-d', strtotime($c->start_date));
                        $cEnd = $c->end_date ? date('Y-m-d', strtotime($c->end_date)) : null;
                        return $cStart <= $periodEndStr && (empty($cEnd) || $cEnd >= $periodStartStr) && ($c->status === 'active' || empty($c->status));
                    });
                    if (!$validContract) continue;
                }

                $basicSalary = (float)$sal->amount;
                $overtimePay = (float) HrisOvertime::where('tenant_id', $tenantId)
                    ->where('employee_id', $sal->employee_id)
                    ->where('status', 'approved')
                    ->whereBetween('date', [$request->period_start, $request->period_end])
                    ->sum('total_pay');

                $netSalary = max(0, $basicSalary + $overtimePay);

                HrisPayslip::create([
                    'payroll_id' => $payroll->id,
                    'employee_id' => $sal->employee_id,
                    'basic_salary' => $basicSalary,
                    'overtime_pay' => $overtimePay,
                    'net_salary' => $netSalary,
                    'status' => 'draft',
                ]);

                $totalAmount += $netSalary;
            }

            $payroll->update(['total_amount' => $totalAmount]);

            return response()->json([
                'message' => 'Slip gaji harian berhasil digenerate!',
                'payroll' => $payroll->load('payslips.employee.user'),
            ], 201);
        });
    }

    public function slips($id, Request $request)
    {
        $payroll = HrisPayroll::where('id', $id)
            ->where('tenant_id', $this->getTenantId($request))
            ->with(['payslips.employee.user', 'processor'])
            ->firstOrFail();

        return response()->json($payroll);
    }

    public function publish($id, Request $request)
    {
        $payroll = HrisPayroll::where('id', $id)
            ->where('tenant_id', $this->getTenantId($request))
            ->with(['payslips.employee.user', 'processor'])
            ->firstOrFail();

        $payroll->update(['status' => 'published']);
        ActivityLogService::log($request, 'hris_payroll', 'update', "Mempublikasikan (Publish) slip gaji batch: {$payroll->batch_name} ({$payroll->code})");

        // 1. Process active loan deductions
        foreach ($payroll->payslips as $slip) {
            if ($slip->loan_deductions > 0) {
                $loan = HrisLoan::where('tenant_id', $payroll->tenant_id)
                    ->where('employee_id', $slip->employee_id)
                    ->where('status', 'active')
                    ->first();
                if ($loan) {
                    HrisLoanPayment::create([
                        'loan_id' => $loan->id,
                        'amount' => $slip->loan_deductions,
                        'payment_date' => now()->toDateString(),
                        'payment_method' => 'payroll',
                        'payroll_id' => $payroll->id,
                        'notes' => 'Potong gaji payroll ' . $payroll->code,
                    ]);
                    $newRemaining = max(0, (float)$loan->remaining_amount - (float)$slip->loan_deductions);
                    $newPaid = (float)$loan->paid_amount + (float)$slip->loan_deductions;
                    $loan->update([
                        'remaining_amount' => $newRemaining,
                        'paid_amount' => $newPaid,
                        'status' => ($newRemaining <= 0) ? 'completed' : 'active',
                    ]);
                }
            }
        }

        $payroll->payslips()->update(['status' => 'published']);

        // 2. Generate and encrypt Batch Summary Report (Dokumen 1 - Khusus Admin, terenkripsi)
        try {
            $batchHtml = $this->renderProfessionalBatchReportHtml($payroll);
            $stored = EncryptedStorageService::storeEncrypted(
                $batchHtml,
                $payroll->tenant_id,
                'payrolls',
                'batch_' . $payroll->id,
                'Laporan_Batch_Payroll_' . $payroll->code . '.html'
            );
            $payroll->update(['report_file_path' => $stored['path']]);
        } catch (\Exception $e) {
            \Log::warning('Failed generating encrypted batch payroll report: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Slip gaji berhasil dipublish dan laporan batch terenkripsi telah dibuat!',
            'report_file_path' => $payroll->report_file_path
        ]);
    }

        public function downloadBatchReport($id, Request $request)
    {
        $payroll = HrisPayroll::where('id', $id)
            ->where('tenant_id', $this->getTenantId($request))
            ->with(['payslips.employee.user', 'processor'])
            ->firstOrFail();

        $html = '';
        if (!empty($payroll->report_file_path)) {
            try {
                $decrypted = EncryptedStorageService::getDecrypted($payroll->report_file_path);
                $html = $decrypted['content'];
            } catch (\Exception $e) {
                // fallback to render
            }
        }

        if (empty($html)) {
            $html = $this->renderProfessionalBatchReportHtml($payroll);
        }

        $filename = "Laporan_Batch_Payroll_{$payroll->code}.pdf";

        $pdf = Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape')
            ->setOption(['isRemoteEnabled' => true, 'defaultFont' => 'sans-serif']);

        if ($request->query('stream') === '1' || $request->query('view') === '1') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function downloadIndividualPayslipPdf($id, Request $request)
    {
        $slip = HrisPayslip::where('id', $id)
            ->with(['employee.user', 'payroll'])
            ->firstOrFail();

        // Security check
        $tenantId = $this->getTenantId($request);
        if ($slip->payroll && $slip->payroll->tenant_id != $tenantId) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $html = $this->renderProfessionalPayslipHtml($slip);

        $empName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $slip->employee?->user?->name ?: 'Karyawan');
        $code = $slip->payroll?->code ?: 'SLIP';
        $filename = "Slip_Gaji_{$code}_{$empName}.pdf";

        // Generate real binary PDF with DomPDF
        $pdf = Pdf::loadHTML($html)
            ->setPaper('a4', 'portrait')
            ->setOption(['isRemoteEnabled' => true, 'defaultFont' => 'sans-serif']);

        if ($request->query('stream') === '1' || $request->query('view') === '1') {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function destroy($id, Request $request)
    {
        $payroll = HrisPayroll::where('id', $id)
            ->where('tenant_id', $this->getTenantId($request))
            ->firstOrFail();

        // Clean up encrypted batch report file from storage
        if (!empty($payroll->report_file_path)) {
            EncryptedStorageService::deleteFile($payroll->report_file_path);
        }

        $payroll->payslips()->delete();
        ActivityLogService::log($request, 'hris_payroll', 'delete', "Menghapus batch payroll: {$payroll->batch_name} ({$payroll->code})");
        $payroll->delete();

        return response()->json(['message' => 'Batch slip gaji dan dokumen terenkripsi berhasil dihapus bersih.']);
    }

    // =========================================================================
    // DOKUMEN TEMPLATES (PROFESSIONAL CORPORATE STYLING)
    // =========================================================================

    private function terbilang($angka)
    {
        $angka = abs((float)$angka);
        $baca = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];
        $terbilang = '';

        if ($angka < 12) {
            $terbilang = ' ' . $baca[(int)$angka];
        } elseif ($angka < 20) {
            $terbilang = $this->terbilang($angka - 10) . ' Belas';
        } elseif ($angka < 100) {
            $terbilang = $this->terbilang($angka / 10) . ' Puluh' . $this->terbilang($angka % 10);
        } elseif ($angka < 200) {
            $terbilang = ' Seratus' . $this->terbilang($angka - 100);
        } elseif ($angka < 1000) {
            $terbilang = $this->terbilang($angka / 100) . ' Ratus' . $this->terbilang($angka % 100);
        } elseif ($angka < 2000) {
            $terbilang = ' Seribu' . $this->terbilang($angka - 1000);
        } elseif ($angka < 1000000) {
            $terbilang = $this->terbilang($angka / 1000) . ' Ribu' . $this->terbilang($angka % 1000);
        } elseif ($angka < 1000000000) {
            $terbilang = $this->terbilang($angka / 1000000) . ' Juta' . $this->terbilang($angka % 1000000);
        } elseif ($angka < 1000000000000) {
            $terbilang = $this->terbilang($angka / 1000000000) . ' Miliar' . $this->terbilang(fmod($angka, 1000000000));
        }

        return trim($terbilang);
    }

            private function renderProfessionalPayslipHtml(HrisPayslip $slip): string
    {
        $emp = $slip->employee;
        $user = $emp ? $emp->user : null;
        $payroll = $slip->payroll;

        $basic = (float)$slip->basic_salary;
        $allowances = (float)$slip->allowances;
        $overtime = (float)$slip->overtime_pay;
        $adjAdd = (float)$slip->adjustments_addition;
        $totalGross = $basic + $allowances + $overtime + $adjAdd;

        $bpjsKes = (float)$slip->bpjs_kesehatan;
        $bpjsTk = (float)$slip->bpjs_ketenagakerjaan;
        $loanDed = (float)$slip->loan_deductions;
        $absenceDed = (float)$slip->absence_deductions;
        $adjDed = (float)$slip->adjustments_deduction;
        $totalDed = $bpjsKes + $bpjsTk + $loanDed + $absenceDed + $adjDed;

        $netSalary = (float)$slip->net_salary;
        $terbilangText = $this->terbilang($netSalary) . ' Rupiah';

        $periodText = $payroll ? ($payroll->batch_name ?: ('Periode ' . date('d/m/Y', strtotime($payroll->period_start)) . ' - ' . date('d/m/Y', strtotime($payroll->period_end)))) : 'Bulan Ini';
        $printDate = date('d F Y, H:i');

        $empName = htmlspecialchars($user?->name ?: 'Karyawan');
        $empId = htmlspecialchars($emp?->employee_id ?: '-');
        $empDept = htmlspecialchars($emp?->department ?: '-');
        $empPos = htmlspecialchars($emp?->position ?: '-');
        $batchCode = htmlspecialchars($payroll?->code ?: '-');

        $basicFmt = $this->formatNumber($basic);
        $allowancesFmt = $this->formatNumber($allowances);
        $overtimeFmt = $this->formatNumber($overtime);
        $adjAddFmt = $this->formatNumber($adjAdd);
        $totalGrossFmt = $this->formatNumber($totalGross);

        $bpjsKesFmt = $this->formatNumber($bpjsKes);
        $bpjsTkFmt = $this->formatNumber($bpjsTk);
        $loanDedFmt = $this->formatNumber($loanDed);
        $absenceDedFmt = $this->formatNumber($absenceDed);
        $adjDedFmt = $this->formatNumber($adjDed);
        $totalDedFmt = $this->formatNumber($totalDed);
        $netSalaryFmt = $this->formatNumber($netSalary);

        $adjAddRow = $adjAdd > 0 ? "<tr><td style='padding: 5px 8px;'>Penyesuaian (+)</td><td style='padding: 5px 8px; text-align: right; font-family: monospace;'>Rp {$adjAddFmt}</td></tr>" : "";
        $loanRow = $loanDed > 0 ? "<tr><td style='padding: 5px 8px;'>Potongan Pinjaman / Kasbon</td><td style='padding: 5px 8px; text-align: right; font-family: monospace;'>Rp {$loanDedFmt}</td></tr>" : "";
        $absenceRow = $absenceDed > 0 ? "<tr><td style='padding: 5px 8px;'>Potongan Kehadiran (Unpaid)</td><td style='padding: 5px 8px; text-align: right; font-family: monospace;'>Rp {$absenceDedFmt}</td></tr>" : "";
        $adjDedRow = $adjDed > 0 ? "<tr><td style='padding: 5px 8px;'>Penyesuaian (-)</td><td style='padding: 5px 8px; text-align: right; font-family: monospace;'>Rp {$adjDedFmt}</td></tr>" : "";

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Slip Gaji - {$empId} - {$empName}</title>
    <style>
        @page { size: A4 portrait; margin: 15mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; }
        body { background: #ffffff; color: #111827; font-size: 11px; line-height: 1.4; padding: 10px; }
        .document-container { max-width: 720px; margin: 0 auto; border: 1px solid #d1d5db; padding: 24px 28px; }
        .header-table { width: 100%; border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 16px; }
        .company-name { font-size: 16px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; color: #111827; }
        .company-meta { font-size: 10px; color: #4b5563; margin-top: 2px; }
        .doc-title-block { text-align: center; margin: 14px 0 16px 0; }
        .doc-title { font-size: 14px; font-weight: bold; text-transform: uppercase; letter-spacing: 1.5px; border-bottom: 1px solid #111827; display: inline-block; padding-bottom: 2px; }
        .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; font-size: 11px; background: #f9fafb; border: 1px solid #e5e7eb; }
        .meta-table td { padding: 6px 10px; border: 1px solid #e5e7eb; }
        .meta-label { font-weight: 600; color: #374151; width: 18%; }
        .meta-value { color: #111827; width: 32%; }
        .components-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        .components-table td { vertical-align: top; width: 50%; padding: 0 6px; }
        .components-table td:first-child { padding-left: 0; }
        .components-table td:last-child { padding-right: 0; }
        .section-box { border: 1px solid #d1d5db; border-radius: 2px; }
        .section-title { background: #f3f4f6; padding: 6px 8px; font-weight: bold; font-size: 11px; text-transform: uppercase; border-bottom: 1px solid #d1d5db; color: #1f2937; }
        .inner-table { width: 100%; border-collapse: collapse; font-size: 11px; }
        .inner-table td { border-bottom: 1px solid #f3f4f6; }
        .subtotal-row { background: #f9fafb; font-weight: bold; border-top: 1px solid #d1d5db; }
        .thp-block { border: 2px solid #111827; padding: 12px 16px; margin-bottom: 22px; background: #fafafa; }
        .thp-table { width: 100%; border-collapse: collapse; }
        .thp-title { font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; color: #1f2937; }
        .thp-amount { font-size: 16px; font-weight: bold; font-family: monospace; text-align: right; color: #111827; }
        .thp-words { font-size: 10px; color: #4b5563; font-style: italic; margin-top: 4px; }
        .signature-table { width: 100%; margin-top: 20px; font-size: 11px; border-collapse: collapse; }
        .signature-table td { width: 50%; text-align: center; vertical-align: top; }
        .sig-line { width: 160px; margin: 55px auto 4px auto; border-top: 1px solid #111827; }
        .footer-note { margin-top: 24px; font-size: 9px; color: #6b7280; text-align: center; border-top: 1px dashed #d1d5db; padding-top: 8px; }
    </style>
</head>
<body>
<div class="document-container">
    <table class="header-table">
        <tr>
            <td style="vertical-align: middle;">
                <div class="company-name">PT MAJU SEJAHTERA BERSAMA</div>
                <div class="company-meta">Human Resource Information System & Payroll Division</div>
                <div class="company-meta">Jl. Pemuda No. 108, Jakarta Pusat &bull; support@majusejahtera.com</div>
            </td>
            <td style="text-align: right; vertical-align: middle;">
                <div style="font-size: 9px; font-weight: bold; border: 1px solid #111827; padding: 3px 8px; display: inline-block; text-transform: uppercase;">RAHASIA / CONFIDENTIAL</div>
                <div style="font-size: 10px; color: #4b5563; margin-top: 5px;">Ref: <b>{$batchCode}</b></div>
            </td>
        </tr>
    </table>

    <div class="doc-title-block">
        <div class="doc-title">SLIP GAJI KARYAWAN</div>
    </div>

    <table class="meta-table">
        <tr>
            <td class="meta-label">Nama Karyawan</td>
            <td class="meta-value"><b>{$empName}</b></td>
            <td class="meta-label">ID Karyawan</td>
            <td class="meta-value">{$empId}</td>
        </tr>
        <tr>
            <td class="meta-label">Departemen</td>
            <td class="meta-value">{$empDept}</td>
            <td class="meta-label">Jabatan</td>
            <td class="meta-value">{$empPos}</td>
        </tr>
        <tr>
            <td class="meta-label">Periode Gaji</td>
            <td class="meta-value">{$periodText}</td>
            <td class="meta-label">Tanggal Cetak</td>
            <td class="meta-value">{$printDate}</td>
        </tr>
    </table>

    <table class="components-table">
        <tr>
            <td>
                <div class="section-box">
                    <div class="section-title">A. PENGHASILAN (EARNINGS)</div>
                    <table class="inner-table">
                        <tr>
                            <td style="padding: 5px 8px;">Gaji Pokok</td>
                            <td style="padding: 5px 8px; text-align: right; font-family: monospace;">Rp {$basicFmt}</td>
                        </tr>
                        <tr>
                            <td style="padding: 5px 8px;">Tunjangan Tetap</td>
                            <td style="padding: 5px 8px; text-align: right; font-family: monospace;">Rp {$allowancesFmt}</td>
                        </tr>
                        <tr>
                            <td style="padding: 5px 8px;">Upah Lembur</td>
                            <td style="padding: 5px 8px; text-align: right; font-family: monospace;">Rp {$overtimeFmt}</td>
                        </tr>
                        {$adjAddRow}
                        <tr class="subtotal-row">
                            <td style="padding: 6px 8px;">Total Penghasilan Kotor</td>
                            <td style="padding: 6px 8px; text-align: right; font-family: monospace;">Rp {$totalGrossFmt}</td>
                        </tr>
                    </table>
                </div>
            </td>
            <td>
                <div class="section-box">
                    <div class="section-title">B. POTONGAN (DEDUCTIONS)</div>
                    <table class="inner-table">
                        <tr>
                            <td style="padding: 5px 8px;">BPJS Kesehatan</td>
                            <td style="padding: 5px 8px; text-align: right; font-family: monospace;">Rp {$bpjsKesFmt}</td>
                        </tr>
                        <tr>
                            <td style="padding: 5px 8px;">BPJS Ketenagakerjaan</td>
                            <td style="padding: 5px 8px; text-align: right; font-family: monospace;">Rp {$bpjsTkFmt}</td>
                        </tr>
                        {$loanRow}
                        {$absenceRow}
                        {$adjDedRow}
                        <tr class="subtotal-row">
                            <td style="padding: 6px 8px;">Total Potongan</td>
                            <td style="padding: 6px 8px; text-align: right; font-family: monospace;">Rp {$totalDedFmt}</td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <div class="thp-block">
        <table class="thp-table">
            <tr>
                <td style="vertical-align: middle;">
                    <div class="thp-title">GAJI BERSIH (TAKE HOME PAY)</div>
                    <div class="thp-words">Terbilang: {$terbilangText}</div>
                </td>
                <td style="vertical-align: middle; text-align: right;">
                    <div class="thp-amount">Rp {$netSalaryFmt}</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="signature-table">
        <tr>
            <td>
                <div>Penerima,</div>
                <div class="sig-line"></div>
                <div style="font-weight: bold;">{$empName}</div>
                <div style="font-size: 10px; color: #4b5563;">Karyawan</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-line"></div>
                <div style="font-weight: bold;">Finance & HRD Dept.</div>
                <div style="font-size: 10px; color: #4b5563;">PT Maju Sejahtera Bersama</div>
            </td>
        </tr>
    </table>

    <div class="footer-note">
        Dokumen ini dibuat otomatis secara digital oleh Sistem NATRA Enterprise HRIS dan sah tanpa tanda tangan basah jika dicetak.
    </div>
</div>
</body>
</html>
HTML;
    }

        private function renderProfessionalBatchReportHtml(HrisPayroll $payroll): string
    {
        $slips = $payroll->payslips;
        $totalSlips = $slips->count();
        $totalAmount = (float)$payroll->total_amount;
        $totalAmountFmt = $this->formatNumber($totalAmount);
        $batchCode = htmlspecialchars($payroll->code);
        $batchName = htmlspecialchars($payroll->batch_name ?: ('Periode ' . date('d/m/Y', strtotime($payroll->period_start)) . ' s/d ' . date('d/m/Y', strtotime($payroll->period_end))));
        $status = strtoupper(htmlspecialchars($payroll->status));
        $printDate = date('d F Y, H:i');

        $rowsHtml = '';
        foreach ($slips as $idx => $s) {
            $num = $idx + 1;
            $empName = htmlspecialchars($s->employee?->user?->name ?: '-');
            $empId = htmlspecialchars($s->employee?->employee_id ?: '-');
            $dept = htmlspecialchars($s->employee?->department ?: '-');
            $basic = $this->formatNumber((float)$s->basic_salary);
            $allowances = $this->formatNumber((float)$s->allowances);
            $overtime = $this->formatNumber((float)$s->overtime_pay);
            $loan = $this->formatNumber((float)$s->loan_deductions);
            $absence = $this->formatNumber((float)$s->absence_deductions);
            $bpjs = $this->formatNumber((float)$s->bpjs_kesehatan + (float)$s->bpjs_ketenagakerjaan);
            $net = $this->formatNumber((float)$s->net_salary);

            $rowsHtml .= "
            <tr>
                <td style='text-align: center; padding: 6px 8px; border: 1px solid #d1d5db;'>{$num}</td>
                <td style='padding: 6px 8px; border: 1px solid #d1d5db;'>
                    <div style='font-weight: bold; color: #111827;'>{$empName}</div>
                    <div style='font-size: 9px; color: #4b5563;'>{$empId} &bull; {$dept}</div>
                </td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$basic}</td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$allowances}</td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$overtime}</td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$bpjs}</td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$loan}</td>
                <td style='text-align: right; font-family: monospace; padding: 6px 8px; border: 1px solid #d1d5db;'>Rp {$absence}</td>
                <td style='text-align: right; font-family: monospace; font-weight: bold; padding: 6px 8px; border: 1px solid #d1d5db; color: #111827;'>Rp {$net}</td>
            </tr>";
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekapitulasi Payroll Batch - {$batchCode}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; }
        body { background: #ffffff; color: #111827; font-size: 10px; line-height: 1.3; padding: 5px; }
        .document-container { max-width: 1050px; margin: 0 auto; border: 1px solid #d1d5db; padding: 20px 24px; }
        .header-table { width: 100%; border-bottom: 2px solid #111827; padding-bottom: 10px; margin-bottom: 12px; }
        .company-name { font-size: 15px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; color: #111827; }
        .company-meta { font-size: 9px; color: #4b5563; margin-top: 1px; }
        .doc-title-block { text-align: center; margin: 10px 0 14px 0; }
        .doc-title { font-size: 13px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; border-bottom: 1px solid #111827; display: inline-block; padding-bottom: 2px; }
        .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; font-size: 10px; background: #f9fafb; border: 1px solid #e5e7eb; }
        .meta-table td { padding: 5px 8px; border: 1px solid #e5e7eb; }
        .meta-label { font-weight: 600; color: #374151; width: 15%; }
        .meta-value { color: #111827; width: 35%; }
        table.data-table { width: 100%; border-collapse: collapse; font-size: 10px; margin-bottom: 14px; }
        table.data-table th { background: #f3f4f6; padding: 6px 8px; border: 1px solid #d1d5db; font-weight: bold; text-align: left; text-transform: uppercase; color: #1f2937; }
        .total-box { border: 2px solid #111827; background: #fafafa; padding: 10px 14px; margin-bottom: 16px; }
        .total-table { width: 100%; border-collapse: collapse; }
        .signature-table { width: 100%; margin-top: 16px; font-size: 10px; border-collapse: collapse; }
        .signature-table td { width: 50%; text-align: center; vertical-align: top; }
        .sig-line { width: 160px; margin: 45px auto 4px auto; border-top: 1px solid #111827; }
        .footer-note { margin-top: 16px; font-size: 8.5px; color: #6b7280; text-align: center; border-top: 1px dashed #d1d5db; padding-top: 6px; }
    </style>
</head>
<body>
<div class="document-container">
    <table class="header-table">
        <tr>
            <td style="vertical-align: middle;">
                <div class="company-name">PT MAJU SEJAHTERA BERSAMA</div>
                <div class="company-meta">Laporan Rekapitulasi Pembayaran Gaji Karyawan (Payroll Batch Report)</div>
                <div class="company-meta">Jl. Pemuda No. 108, Jakarta Pusat &bull; support@majusejahtera.com</div>
            </td>
            <td style="text-align: right; vertical-align: middle;">
                <div style="font-size: 9px; font-weight: bold; border: 1px solid #111827; padding: 3px 8px; display: inline-block; text-transform: uppercase;">DOKUMEN RESMI FINANSIAL</div>
                <div style="font-size: 9px; color: #4b5563; margin-top: 4px;">Kode Batch: <b>{$batchCode}</b></div>
            </td>
        </tr>
    </table>

    <div class="doc-title-block">
        <div class="doc-title">REKAPITULASI PAYROLL BULANAN</div>
    </div>

    <table class="meta-table">
        <tr>
            <td class="meta-label">Nama Periode / Batch</td>
            <td class="meta-value"><b>{$batchName}</b></td>
            <td class="meta-label">Total Penerima</td>
            <td class="meta-value">{$totalSlips} Orang Karyawan</td>
        </tr>
        <tr>
            <td class="meta-label">Status Payroll</td>
            <td class="meta-value"><b>{$status}</b></td>
            <td class="meta-label">Tanggal Cetak</td>
            <td class="meta-value">{$printDate}</td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 25px; text-align: center;">NO</th>
                <th>KARYAWAN & JABATAN</th>
                <th style="text-align: right;">GAJI POKOK</th>
                <th style="text-align: right;">TUNJANGAN</th>
                <th style="text-align: right;">LEMBUR</th>
                <th style="text-align: right;">BPJS</th>
                <th style="text-align: right;">KASBON</th>
                <th style="text-align: right;">UNPAID</th>
                <th style="text-align: right;">GAJI BERSIH (THP)</th>
            </tr>
        </thead>
        <tbody>
            {$rowsHtml}
        </tbody>
    </table>

    <div class="total-box">
        <table class="total-table">
            <tr>
                <td style="vertical-align: middle; font-weight: bold; font-size: 11px; text-transform: uppercase;">
                    TOTAL PENGELUARAN GAJI (GRAND TOTAL):
                </td>
                <td style="vertical-align: middle; text-align: right; font-size: 15px; font-weight: bold; font-family: monospace; color: #111827;">
                    Rp {$totalAmountFmt}
                </td>
            </tr>
        </table>
    </div>

    <table class="signature-table">
        <tr>
            <td>
                <div>Disiapkan Oleh,</div>
                <div class="sig-line"></div>
                <div style="font-weight: bold;">Staff Payroll / HRD</div>
                <div style="font-size: 9px; color: #4b5563;">Divisi Kepegawaian</div>
            </td>
            <td>
                <div>Disetujui & Diverifikasi Oleh,</div>
                <div class="sig-line"></div>
                <div style="font-weight: bold;">Finance & Executive Management</div>
                <div style="font-size: 9px; color: #4b5563;">PT Maju Sejahtera Bersama</div>
            </td>
        </tr>
    </table>

    <div class="footer-note">
        Laporan rekapitulasi ini digenerate secara otomatis oleh Sistem NATRA Enterprise HRIS dan terenkripsi untuk keamanan audit internal.
    </div>
</div>
</body>
</html>
HTML;
    }

    private function formatNumber($val): string
    {
        return number_format((float)$val, 0, ',', '.');
    }
}
