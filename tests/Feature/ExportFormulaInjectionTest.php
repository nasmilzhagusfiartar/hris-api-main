<?php

namespace Tests\Feature;

use App\Exports\GenericReportExport;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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

    public function test_excel_exports_escape_formula_injection_without_visible_quote_character(): void
    {
        $payloads = [
            '=HYPERLINK("https://evil.example","Click")',
            '+cmd|\' /C calc\'!A0',
            '-2+3+cmd|\' /C calc\'!A0',
            '@SUM(1+1)*cmd|\' /C calc\'!A0',
            "\t=1+1",
            "\r=1+1",
            '-',
            '+6281234567890',
        ];

        $export = new GenericReportExport(
            'Security Test',
            ['Payload', 'Numeric'],
            array_map(fn ($p, $i) => [$p, 100 + $i], $payloads, array_keys($payloads))
        );

        $rawXlsx = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_formula_').'.xlsx';
        file_put_contents($tmp, $rawXlsx);

        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            $matchedDash = false;
            $matchedPhone = false;
            $matchedHyperlink = false;

            foreach ($sheet->getRowIterator() as $row) {
                $cellA = $sheet->getCell('A'.$row->getRowIndex());
                $valA = (string) $cellA->getValue();

                // No cell in the sheet may ever be stored as a formula
                $this->assertNotSame(DataType::TYPE_FORMULA, $cellA->getDataType());

                if ($valA === '=HYPERLINK("https://evil.example","Click")') {
                    $this->assertSame(DataType::TYPE_STRING, $cellA->getDataType());
                    $this->assertTrue($cellA->getStyle()->getQuotePrefix());
                    $matchedHyperlink = true;
                }
                if ($valA === '-') {
                    $this->assertSame(DataType::TYPE_STRING, $cellA->getDataType());
                    $this->assertFalse(str_starts_with($valA, "'"));
                    $matchedDash = true;
                }
                if ($valA === '+6281234567890') {
                    $this->assertSame(DataType::TYPE_STRING, $cellA->getDataType());
                    $this->assertFalse(str_starts_with($valA, "'"));
                    $this->assertTrue($cellA->getStyle()->getQuotePrefix());
                    $matchedPhone = true;
                }
            }

            $this->assertTrue($matchedHyperlink, 'Formula payload must be stored as TYPE_STRING with quotePrefix');
            $this->assertTrue($matchedDash, 'Placeholder "-" must display cleanly without leading quote');
            $this->assertTrue($matchedPhone, 'Phone "+6281234567890" must display cleanly without leading quote');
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

        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(),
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

        $filePath = $res->baseResponse instanceof BinaryFileResponse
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
                        if ($v === $maliciousName) {
                            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                            $this->assertTrue($cell->getStyle()->getQuotePrefix());
                            $escapedFound = true;
                        }
                        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                            $this->assertMatchesRegularExpression(
                                '/^=SUM\([A-Z]+\d+:[A-Z]+\d+\)$/',
                                $v,
                                'Only trusted system =SUM(...) formulas may be stored as TYPE_FORMULA'
                            );
                        }
                    }
                }
            }

            $this->assertTrue($escapedFound, 'User name with =HYPERLINK(...) must be stored as safe TYPE_STRING with quotePrefix');
        } finally {
            @unlink($tmp);
        }
    }
}
