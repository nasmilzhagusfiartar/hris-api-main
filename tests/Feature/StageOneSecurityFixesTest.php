<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageOneSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_bug02_locking_account_a_does_not_block_account_b_from_same_ip_and_uses_custom_retry_after(): void
    {
        $userA = User::factory()->create([
            'email' => 'account-a@hip.co.id',
            'password' => Hash::make('CorrectPass1!'),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $userA->assignRole('employee');

        $userB = User::factory()->create([
            'email' => 'account-b@hip.co.id',
            'password' => Hash::make('CorrectPass2!'),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $userB->assignRole('employee');

        $server = ['REMOTE_ADDR' => '10.20.30.40'];
        RateLimiter::clear('account-a@hip.co.id|10.20.30.40');
        RateLimiter::clear('account-b@hip.co.id|10.20.30.40');
        RateLimiter::clear('login-ip|10.20.30.40');

        // 4 failed attempts for A -> 401
        for ($i = 0; $i < 4; $i++) {
            $this->withServerVariables($server)
                ->postJson('/api/v1/login', [
                    'email' => 'account-a@hip.co.id',
                    'password' => 'WrongPass!',
                ])->assertStatus(401);
        }

        // 5th failed attempt triggers custom 15-minute lockout (~900s retry_after)
        $lockRes = $this->withServerVariables($server)
            ->postJson('/api/v1/login', [
                'email' => 'account-a@hip.co.id',
                'password' => 'WrongPass!',
            ])
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.locked', true);

        $retryAfter = (int) $lockRes->json('data.retry_after');
        $this->assertGreaterThan(600, $retryAfter, 'Custom 15-minute lockout retry_after must be used instead of 60s throttle.');
        $this->assertNotEmpty($lockRes->headers->get('Retry-After'));

        // Account B from the EXACT same IP can still log in cleanly (200)
        $this->withServerVariables($server)
            ->postJson('/api/v1/login', [
                'email' => 'account-b@hip.co.id',
                'password' => 'CorrectPass2!',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_bug03_api_errors_hide_debug_details_and_route_path_when_app_debug_is_false(): void
    {
        config(['app.debug' => false]);

        // 404 unknown route must NOT leak route path or trace
        $notFound = $this->getJson('/api/v1/secret-nonexistent-endpoint-xyz')
            ->assertStatus(404)
            ->assertExactJson([
                'success' => false,
                'message' => 'Resource not found.',
                'data' => null,
            ]);
        $this->assertStringNotContainsString('secret-nonexistent-endpoint-xyz', $notFound->getContent());
        $this->assertArrayNotHasKey('exception', $notFound->json());
        $this->assertArrayNotHasKey('file', $notFound->json());
        $this->assertArrayNotHasKey('line', $notFound->json());
        $this->assertArrayNotHasKey('trace', $notFound->json());

        // 403 unauthorized permission must return uniform format without exception/trace
        $emp = User::factory()->create(['email' => 'emp-bug03@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $emp->assignRole('employee');
        Sanctum::actingAs($emp);

        $forbidden = $this->getJson('/api/v1/leave-requests/all/paginated?status=pending&row_per_page=1')
            ->assertStatus(403)
            ->assertJsonPath('success', false);
        $this->assertArrayNotHasKey('exception', $forbidden->json());
        $this->assertArrayNotHasKey('file', $forbidden->json());
        $this->assertArrayNotHasKey('line', $forbidden->json());
        $this->assertArrayNotHasKey('trace', $forbidden->json());

        // 500 internal exception must return generic message without trace/class/file
        Route::get('/api/v1/_test-bug03-boom', function () {
            throw new \RuntimeException('Sensitive SQL or secret detail');
        });

        $serverErr = $this->getJson('/api/v1/_test-bug03-boom')
            ->assertStatus(500)
            ->assertJsonPath('success', false);
        $this->assertStringNotContainsString('Sensitive SQL', $serverErr->getContent());
        $this->assertArrayNotHasKey('exception', $serverErr->json());
        $this->assertArrayNotHasKey('trace', $serverErr->json());
    }

    public function test_cek01_employee_and_finance_cannot_access_leave_requests_all_paginated(): void
    {
        $store = Store::create([
            'code' => 'TC-C01',
            'name' => 'Toys City Cek01',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $empA = User::factory()->create(['email' => 'emp-a-cek01@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $empA->assignRole('employee');

        $empB = User::factory()->create(['email' => 'emp-b-cek01@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $empB->assignRole('employee');
        $profileB = EmployeeProfile::create([
            'user_id' => $empB->id,
            'code' => 'EMP99101',
            'identity_number' => '3171011708959901',
            'phone' => '081299100001',
            'date_of_birth' => '1995-08-17',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $profileB->id,
            'store_id' => $store->id,
            'job_title' => 'Sales Associate',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
        ]);

        $leaveB = LeaveRequest::create([
            'employee_id' => $profileB->id,
            'leave_type' => \App\Enums\LeaveType::ANNUAL_LEAVE->value,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'total_days' => 2,
            'reason' => 'Family vacation plan',
            'status' => 'pending',
        ]);

        // Employee A cannot call paginated/index/show leave approval endpoints
        Sanctum::actingAs($empA);
        $this->getJson('/api/v1/leave-requests/all/paginated?status=pending&row_per_page=1')->assertStatus(403);
        $this->getJson('/api/v1/leave-requests')->assertStatus(403);
        $this->getJson("/api/v1/leave-requests/{$leaveB->id}")->assertStatus(403);

        // Finance also cannot call leave approval list endpoints
        $finance = User::factory()->create(['email' => 'fin-cek01@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $finance->assignRole('finance');
        Sanctum::actingAs($finance);
        $this->getJson('/api/v1/leave-requests/all/paginated?status=pending&row_per_page=1')->assertStatus(403);
    }
}
