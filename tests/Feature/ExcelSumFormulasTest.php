<?php

namespace Tests\Feature;

use App\Exports\AttendanceReportExport;
use App\Exports\AuditLogExport;
use App\Exports\EmployeeDataReportExport;
use App\Exports\PayrollExport;
use App\Exports\PayrollRecapExport;
use App\Models\EmployeeProfile;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ExcelSumFormulasTest extends TestCase
{
    use RefreshDatabase;

    private function loadSpreadsheetFromExport(object $export): Spreadsheet
    {
        $raw = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $tmp = tempnam(sys_get_temp_dir(), 'sum_formula_test_').'.xlsx';
        file_put_contents($tmp, $raw);

        try {
            return IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private function assertFormulaCell(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $cellRef, float|int $expectedValue): void
    {
        $cell = $sheet->getCell($cellRef);
        $this->assertSame(
            DataType::TYPE_FORMULA,
            $cell->getDataType(),
            "Cell {$cellRef} in sheet '{$sheet->getTitle()}' must be TYPE_FORMULA ('f'), got '{$cell->getDataType()}' with value ".var_export($cell->getValue(), true)
        );
        $this->assertFalse(
            $cell->getStyle()->getQuotePrefix(),
            "Cell {$cellRef} in sheet '{$sheet->getTitle()}' must have quotePrefix = false"
        );
        $this->assertEqualsWithDelta(
            (float) $expectedValue,
            (float) $cell->getCalculatedValue(),
            0.01,
            "Cell {$cellRef} calculated value mismatch"
        );
    }

    public function test_attendance_report_export_sums_numerically_and_escapes_user_formulas(): void
    {
        $spreadsheet = $this->loadSpreadsheetFromExport(new AttendanceReportExport([
            [
                'employee_code' => 'EMP01',
                'name' => '=HYPERLINK("http://evil.test","Klik")',
                'location' => 'Head Office',
                'job_title' => 'Staff',
                'working_days' => '21',
                'present' => 18,
                'leave' => 1,
                'sick' => 1,
                'permission' => 0,
                'absent' => 1,
                'incomplete_checkouts' => 2,
                'attendance_rate' => 94.7,
            ],
            [
                'employee_code' => 'EMP02',
                'name' => 'Siti Aminah',
                'location' => 'Toys City PIM',
                'job_title' => 'Kasir',
                'working_days' => 25,
                'present' => 24,
                'leave' => 0,
                'sick' => 1,
                'permission' => 0,
                'absent' => 0,
                'incomplete_checkouts' => 1,
                'attendance_rate' => 100.0,
            ],
        ]));

        $sheet = $spreadsheet->getActiveSheet();

        // User-supplied formula injection in Name (C9) must stay string + quotePrefix
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C9')->getDataType());
        $this->assertTrue($sheet->getCell('C9')->getStyle()->getQuotePrefix());

        // Data numeric cells are TYPE_NUMERIC
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('F9')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('G9')->getDataType());

        // TOTAL row is row 11 (rows 9..10)
        $this->assertFormulaCell($sheet, 'F11', 46); // 21 + 25
        $this->assertFormulaCell($sheet, 'G11', 42); // 18 + 24
        $this->assertFormulaCell($sheet, 'H11', 1);  // 1 + 0
        $this->assertFormulaCell($sheet, 'I11', 2);  // 1 + 1
        $this->assertFormulaCell($sheet, 'J11', 0);  // 0 + 0
        $this->assertFormulaCell($sheet, 'K11', 1);  // 1 + 0
        $this->assertFormulaCell($sheet, 'L11', 3);  // 2 + 1
    }

    public function test_payroll_recap_summary_and_detail_sheets_sum_correctly_and_escape_user_formulas(): void
    {
        $report = [
            'active_period' => ['label' => '16 Nov – 15 Des 2026', 'status' => 'paid'],
            'summary' => [
                'total_employees_paid' => 2,
                'total_base_salary' => '9500000.00',
                'total_deductions' => '250000.00',
                'total_net_salary' => '9250000.00',
            ],
            'by_location' => [
                [
                    'location' => '=CMD|\' /C calc\'!A0',
                    'employees_count' => 1,
                    'total_base_salary' => '5000000.00',
                    'total_deductions' => '100000.00',
                    'total_net_salary' => '4900000.00',
                ],
                [
                    'location' => 'Toys City PIM',
                    'employees_count' => 1,
                    'total_base_salary' => '4500000.00',
                    'total_deductions' => '150000.00',
                    'total_net_salary' => '4350000.00',
                ],
            ],
            'employees' => [
                [
                    'code' => 'EMP01',
                    'name' => '=HYPERLINK("http://evil.test","Klik")',
                    'location' => 'Head Office',
                    'job_title' => 'Staff',
                    'working_days' => 21,
                    'attended_days' => 20,
                    'absent_days' => 1,
                    'base_salary' => '5000000.00',
                    'deductions' => '100000.00',
                    'net_salary' => '4900000.00',
                    'status' => 'paid',
                ],
                [
                    'code' => 'EMP02',
                    'name' => 'Rina Dewi',
                    'location' => 'Toys City PIM',
                    'job_title' => 'Kasir',
                    'working_days' => 25,
                    'attended_days' => 24,
                    'absent_days' => 1,
                    'base_salary' => '4500000.00',
                    'deductions' => '150000.00',
                    'net_salary' => '4350000.00',
                    'status' => 'paid',
                ],
            ],
        ];

        $spreadsheet = $this->loadSpreadsheetFromExport(new PayrollRecapExport($report));

        // Sheet 0: Ringkasan
        $summarySheet = $spreadsheet->getSheet(0);
        // Formula injection in location A16 escaped
        $this->assertSame(DataType::TYPE_STRING, $summarySheet->getCell('A16')->getDataType());
        $this->assertTrue($summarySheet->getCell('A16')->getStyle()->getQuotePrefix());
        // Numeric cells in location rows (16..17)
        $this->assertSame(DataType::TYPE_NUMERIC, $summarySheet->getCell('C16')->getDataType());
        // TOTAL row is row 18
        $this->assertFormulaCell($summarySheet, 'B18', 2);
        $this->assertFormulaCell($summarySheet, 'C18', 9500000);
        $this->assertFormulaCell($summarySheet, 'D18', 250000);
        $this->assertFormulaCell($summarySheet, 'E18', 9250000);

        // Sheet 1: Rincian
        $detailSheet = $spreadsheet->getSheet(1);
        // Formula injection in employee name C9 escaped
        $this->assertSame(DataType::TYPE_STRING, $detailSheet->getCell('C9')->getDataType());
        $this->assertTrue($detailSheet->getCell('C9')->getStyle()->getQuotePrefix());
        // Numeric data cells
        $this->assertSame(DataType::TYPE_NUMERIC, $detailSheet->getCell('I9')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $detailSheet->getCell('K9')->getDataType());
        // TOTAL row is row 11 (rows 9..10)
        $this->assertFormulaCell($detailSheet, 'F11', 46);
        $this->assertFormulaCell($detailSheet, 'G11', 44);
        $this->assertFormulaCell($detailSheet, 'H11', 2);
        $this->assertFormulaCell($detailSheet, 'I11', 9500000);
        $this->assertFormulaCell($detailSheet, 'J11', 250000);
        $this->assertFormulaCell($detailSheet, 'K11', 9250000);
    }

    public function test_payroll_detail_export_sums_correctly_and_escapes_user_formulas(): void
    {
        $store = Store::firstOrCreate(['code' => 'HO-01'], [
            'name' => 'Head Office',
            'type' => 'head_office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $user1 = User::factory()->create(['name' => '=HYPERLINK("http://evil.test","Klik")']);
        $user2 = User::factory()->create(['name' => 'Andi Wijaya']);

        $emp1 = EmployeeProfile::factory()->create(['user_id' => $user1->id, 'code' => 'EMP01']);
        $emp2 = EmployeeProfile::factory()->create(['user_id' => $user2->id, 'code' => 'EMP02']);

        $payroll = Payroll::create([
            'salary_month' => '2026-11-01',
            'period_start' => '2026-10-16',
            'period_end' => '2026-11-15',
            'status' => Payroll::STATUS_PAID,
        ]);

        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $emp1->id,
            'employee_name_snapshot' => '=HYPERLINK("http://evil.test","Klik")',
            'employee_code_snapshot' => 'EMP01',
            'employee_location_snapshot' => $store->name,
            'employee_job_title_snapshot' => 'Staff',
            'working_days' => 22,
            'attended_days' => 21,
            'sick_days' => 1,
            'absent_days' => 0,
            'original_salary' => 6000000,
            'deduction_amount' => 0,
            'final_salary' => 6000000,
        ]);

        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $emp2->id,
            'employee_name_snapshot' => 'Andi Wijaya',
            'employee_code_snapshot' => 'EMP02',
            'employee_location_snapshot' => $store->name,
            'employee_job_title_snapshot' => 'Supervisor',
            'working_days' => 22,
            'attended_days' => 20,
            'sick_days' => 0,
            'absent_days' => 2,
            'original_salary' => 5000000,
            'deduction_amount' => 400000,
            'final_salary' => 4600000,
        ]);

        $spreadsheet = $this->loadSpreadsheetFromExport(new PayrollExport($payroll->id));
        $sheet = $spreadsheet->getActiveSheet();

        // First row (ordered by final_salary desc) is emp1 with malicious name
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C9')->getDataType());
        $this->assertTrue($sheet->getCell('C9')->getStyle()->getQuotePrefix());

        // Numeric salary cells
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('M9')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('O9')->getDataType());

        // TOTAL row is row 11 (rows 9..10)
        $this->assertFormulaCell($sheet, 'I11', 44);
        $this->assertFormulaCell($sheet, 'J11', 41);
        $this->assertFormulaCell($sheet, 'K11', 1);
        $this->assertFormulaCell($sheet, 'L11', 2);
        $this->assertFormulaCell($sheet, 'M11', 11000000);
        $this->assertFormulaCell($sheet, 'N11', 400000);
        $this->assertFormulaCell($sheet, 'O11', 10600000);
    }

    public function test_employee_data_and_audit_log_summary_exports_sum_correctly(): void
    {
        // 1. EmployeeDataReportExport
        $empSpreadsheet = $this->loadSpreadsheetFromExport(new EmployeeDataReportExport([
            'employees' => [
                [
                    'code' => 'EMP01',
                    'name' => '=HYPERLINK("http://evil.test","Klik")',
                    'location' => 'Head Office',
                    'job_title' => 'Staff',
                    'employment_type' => 'Internal',
                    'status' => 'Aktif',
                    'start_date_iso' => '2025-01-10',
                ],
            ],
            'by_employment_type' => [
                ['type' => 'Internal', 'total' => 7],
                ['type' => 'Vendor', 'total' => 3],
            ],
        ]));

        $empSheet = $empSpreadsheet->getActiveSheet();
        $this->assertSame(DataType::TYPE_STRING, $empSheet->getCell('C9')->getDataType());
        $this->assertTrue($empSheet->getCell('C9')->getStyle()->getQuotePrefix());
        // Row 9 = 1 employee, Row 11 = summary header, Row 12 = Internal (7), Row 13 = Vendor (3), Row 14 = TOTAL
        $this->assertSame(DataType::TYPE_NUMERIC, $empSheet->getCell('C12')->getDataType());
        $this->assertFormulaCell($empSheet, 'C14', 10);

        // 2. AuditLogExport (Summary sheet)
        $auditSpreadsheet = $this->loadSpreadsheetFromExport(new AuditLogExport(
            [
                [
                    'accessed_at_formatted' => '16 Des 2026, 10:00 WIB',
                    'user' => ['name' => '=HYPERLINK("http://evil.test","Klik")', 'email' => 'a@hip.co.id', 'role' => 'Admin'],
                    'activity' => ['label' => 'Login', 'module' => 'Auth', 'description' => 'User login'],
                    'ip_address' => '127.0.0.1',
                    'device' => ['browser_label' => 'Chrome', 'os_label' => 'Windows', 'device_type' => 'Desktop'],
                    'request' => ['method' => 'POST', 'uri' => '/api/v1/login', 'status_code' => 200],
                    'user_agent' => 'TestAgent',
                ],
            ],
            [
                'total_events' => 15,
                'login_success' => 10,
                'login_failed' => 2,
                'mfa_events' => 1,
                'sensitive_events' => 2,
                'by_activity' => [
                    'Login' => 10,
                    'Export' => 5,
                ],
            ]
        ));

        $summarySheet = $auditSpreadsheet->getSheet(0);
        // Row 16 = Login (10), Row 17 = Export (5), Row 18 = TOTAL
        $this->assertSame(DataType::TYPE_NUMERIC, $summarySheet->getCell('B16')->getDataType());
        $this->assertFormulaCell($summarySheet, 'B18', 15);

        $detailSheet = $auditSpreadsheet->getSheet(1);
        $this->assertSame(DataType::TYPE_STRING, $detailSheet->getCell('C9')->getDataType());
        $this->assertTrue($detailSheet->getCell('C9')->getStyle()->getQuotePrefix());
    }
}
