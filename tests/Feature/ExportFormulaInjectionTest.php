<?php

namespace Tests\Feature;

use App\Exports\GenericReportExport;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ExportFormulaInjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_excel_exports_escape_formula_injection_payloads_as_plain_text(): void
    {
        $payloads = [
            '=HYPERLINK("https://evil.example","Click")',
            '+cmd|\' /C calc\'!A0',
            '-2+3+cmd|\' /C calc\'!A0',
            '@SUM(1+1)*cmd|\' /C calc\'!A0',
            "\t=1+1",
            "\r=1+1",
        ];

        $export = new GenericReportExport(
            'Security Test',
            ['Payload', 'Numeric'],
            array_map(fn ($p, $i) => [$p, 100 + $i], $payloads, array_keys($payloads))
        );

        $rawXlsx = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_formula_');
        file_put_contents($tmp, $rawXlsx);

        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            // Verify all 6 payload rows (rows 9..14) are escaped with leading single quote & TYPE_STRING
            $found = 0;
            foreach ($sheet->getRowIterator() as $row) {
                $cellA = $sheet->getCell('A'.$row->getRowIndex());
                $valA = (string) $cellA->getValue();
                if (str_starts_with($valA, "'")) {
                    $this->assertSame(DataType::TYPE_STRING, $cellA->getDataType());
                    $found++;
                }
                $this->assertNotSame(DataType::TYPE_FORMULA, $cellA->getDataType());
            }

            $this->assertSame(count($payloads), $found, 'All 6 formula injection payloads must be escaped with leading quote');
        } finally {
            @unlink($tmp);
        }
    }

    public function test_audit_log_xlsx_endpoint_escapes_hyperlink_formula(): void
    {
        $security = User::factory()->create(['is_active' => true]);
        $security->syncRoles(['security']);

        $maliciousName = '=HYPERLINK("https://evil.example","Bonus")';
        $maliciousUser = User::factory()->create([
            'name' => $maliciousName,
            'is_active' => true,
        ]);

        \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'request',
            'method' => 'POST',
            'uri' => '/api/v1/login',
            'response_status' => 200,
            'content' => json_encode([
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'ip_address' => '10.0.0.5',
                'headers' => ['user-agent' => 'PHPUnit'],
                'user' => [
                    'id' => $maliciousUser->id,
                    'name' => $maliciousName,
                    'email' => $maliciousUser->email,
                ],
            ]),
            'created_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);

        $res = $this->actingAs($security, 'sanctum')->get('/api/v1/cti/audit-logs/export?format=xlsx');
        $res->assertOk();

        $filePath = $res->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? $res->baseResponse->getFile()->getPathname()
            : null;
        $rawBytes = $filePath && is_file($filePath) ? file_get_contents($filePath) : $res->getContent();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_audit_').'.xlsx';
        file_put_contents($tmp, $rawBytes);

        try {
            $spreadsheet = IOFactory::load($tmp);
            $escapedFound = false;

            foreach ($spreadsheet->getAllSheets() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    foreach ($row->getCellIterator() as $cell) {
                        $v = (string) $cell->getValue();
                        if ($v === "'".$maliciousName) {
                            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                            $escapedFound = true;
                        }
                        $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
                    }
                }
            }

            $this->assertTrue($escapedFound, 'User name with =HYPERLINK(...) must be escaped in exported XLSX');
        } finally {
            @unlink($tmp);
        }
    }
}
