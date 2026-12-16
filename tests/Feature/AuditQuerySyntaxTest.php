<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditQuerySyntaxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create([
            'name' => 'Admin Utama',
            'email' => 'admin@hip.co.id',
            'is_active' => true,
        ]);
        $this->admin->assignRole('admin');

        $emp = User::factory()->create([
            'name' => 'Siti Staff',
            'email' => 'siti@hip.co.id',
            'is_active' => true,
        ]);
        $emp->assignRole('employee');

        $now = now('UTC')->format('Y-m-d H:i:s');

        $rows = [
            [
                'event' => 'account_temporarily_locked',
                'category' => 'auth',
                'user_id' => $this->admin->id,
                'email' => 'admin@hip.co.id',
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'status' => 429,
                'ip' => '172.18.0.1',
            ],
            [
                'event' => 'report_exported',
                'category' => 'export',
                'user_id' => $this->admin->id,
                'email' => 'admin@hip.co.id',
                'method' => 'GET',
                'uri' => '/api/v1/reports/attendance/export',
                'status' => 200,
                'ip' => '203.0.113.45',
            ],
            [
                'event' => 'employee_deleted',
                'category' => 'delete',
                'user_id' => $emp->id,
                'email' => 'siti@hip.co.id',
                'method' => 'DELETE',
                'uri' => '/api/v1/employees/99',
                'status' => 500,
                'ip' => '10.0.0.12',
            ],
        ];

        foreach ($rows as $r) {
            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => $r['event'],
                'category' => $r['category'],
                'user_id' => $r['user_id'],
                'method' => $r['method'],
                'uri' => $r['uri'],
                'response_status' => $r['status'],
                'content' => json_encode([
                    'method' => $r['method'],
                    'uri' => $r['uri'],
                    'response_status' => $r['status'],
                    'ip_address' => $r['ip'],
                    'mfa_event' => $r['event'],
                    'user' => ['id' => $r['user_id'], 'email' => $r['email']],
                ]),
                'created_at' => $now,
            ]);
        }
    }

    public function test_all_kibana_query_fields_and_combinations(): void
    {
        Sanctum::actingAs($this->admin);

        // status:failed -> 429 and 500
        $resFailed = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('status:failed'))->assertOk();
        $this->assertCount(2, $resFailed->json('data.data'));

        // status:success -> 200
        $resSuccess = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('status:success'))->assertOk();
        $this->assertCount(1, $resSuccess->json('data.data'));

        // code:429 exact
        $res429 = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('code:429'))->assertOk();
        $this->assertCount(1, $res429->json('data.data'));
        $this->assertSame(429, $res429->json('data.data.0.request.status_code'));

        // code:4xx range
        $res4xx = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('code:4xx'))->assertOk();
        $this->assertCount(1, $res4xx->json('data.data'));

        // code:5xx range
        $res5xx = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('code:5xx'))->assertOk();
        $this->assertCount(1, $res5xx->json('data.data'));

        // user: partial email
        $resUser = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('user:siti@'))->assertOk();
        $this->assertCount(1, $resUser->json('data.data'));

        // ip: prefix
        $resIp = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('ip:172.18'))->assertOk();
        $this->assertCount(1, $resIp->json('data.data'));

        // category:export
        $resCat = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('category:export'))->assertOk();
        $this->assertCount(1, $resCat->json('data.data'));

        // event: partial name
        $resEv = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('event:report_export'))->assertOk();
        $this->assertCount(1, $resEv->json('data.data'));

        // method:DELETE
        $resMethod = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('method:DELETE'))->assertOk();
        $this->assertCount(1, $resMethod->json('data.data'));

        // Combined AND: status:failed category:auth user:admin@
        $resCombo = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('status:failed category:auth user:admin@'))->assertOk();
        $this->assertCount(1, $resCombo->json('data.data'));
        $this->assertSame(429, $resCombo->json('data.data.0.request.status_code'));

        // Unknown field treated safely as free text (0 results, HTTP 200, no error)
        $resUnknown = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode('nonexistent_field:abc'))->assertOk();
        $this->assertCount(0, $resUnknown->json('data.data'));

        // SQL injection attempt is safely bound as free text (HTTP 200, 0 rows, never leaks all rows)
        $resSqli = $this->getJson('/api/v1/cti/audit-logs?q='.urlencode("' OR 1=1 --"))->assertOk();
        $this->assertCount(0, $resSqli->json('data.data'));
    }

    public function test_structured_filter_parameters_global_search_and_export(): void
    {
        Sanctum::actingAs($this->admin);

        // Status = failed -> 429 and 500
        $this->getJson('/api/v1/cti/audit-logs?status=failed')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');

        // Status Code = 429
        $this->getJson('/api/v1/cti/audit-logs?code=429')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.request.status_code', 429);

        // Status Code = 5xx
        $this->getJson('/api/v1/cti/audit-logs?code=5xx')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.request.status_code', 500);

        // Category = auth + global search = admin@
        $this->getJson('/api/v1/cti/audit-logs?category=auth&search='.urlencode('admin@'))
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.request.status_code', 429);

        // Global search matches IP prefix
        $this->getJson('/api/v1/cti/audit-logs?search=172.18')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        // Method = DELETE
        $this->getJson('/api/v1/cti/audit-logs?method=DELETE')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        // Invalid structured parameter values rejected with 422
        $this->getJson('/api/v1/cti/audit-logs?status=invalid')->assertStatus(422);
        $this->getJson('/api/v1/cti/audit-logs?category=hacked')->assertStatus(422);
        $this->getJson('/api/v1/cti/audit-logs?code=abc')->assertStatus(422);
        $this->getJson('/api/v1/cti/audit-logs?method=TRACE')->assertStatus(422);

        // SQLi in global search safely bound (200, 0 rows)
        $this->getJson('/api/v1/cti/audit-logs?search='.urlencode("' OR 1=1 --"))
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        // Export Excel follows structured filters
        $this->get('/api/v1/cti/audit-logs/export?format=xlsx&status=failed&code=429&category=auth&search=admin@')
            ->assertOk();
    }
}
