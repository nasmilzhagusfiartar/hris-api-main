<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\ProfileChangeRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProfileChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private Store $ho;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin', 'hr', 'manager', 'employee', 'finance'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'sanctum']);
        }
        $reviewPerm = Permission::firstOrCreate(['name' => 'profile-change-review', 'guard_name' => 'sanctum']);
        $profileViewPerm = Permission::firstOrCreate(['name' => 'profile-view', 'guard_name' => 'sanctum']);
        Role::findByName('hr', 'sanctum')->givePermissionTo([$reviewPerm, $profileViewPerm]);
        Role::findByName('admin', 'sanctum')->givePermissionTo([$reviewPerm, $profileViewPerm]);
        Role::findByName('employee', 'sanctum')->givePermissionTo($profileViewPerm);

        $this->ho = Store::create([
            'name' => 'Head Office',
            'code' => 'HO-PCR',
            'brand' => 'PT Hero Intiputra',
            'type' => Store::TYPE_HEAD_OFFICE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->store = Store::create([
            'name' => 'Store PIM',
            'code' => 'PIM-PCR',
            'brand' => 'Toys City',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
    }

    private function createEmployee(string $name, string $role = 'employee', string $empType = 'full_time', ?Store $loc = null): array
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        $nik = '3171'.str_pad((string) random_int(100000000000, 999999999999), 12, '0', STR_PAD_LEFT);
        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.random_int(10000, 99999),
            'identity_number' => $nik,
            'phone' => '+6281200001111',
            'date_of_birth' => '1995-05-10',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Lama No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'marital_status' => 'single',
            'number_of_dependents' => 0,
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => ($loc ?? $this->store)->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => $empType,
            'work_location' => ($loc && $loc->type === Store::TYPE_HEAD_OFFICE) ? 'office' : 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => $empType === 'vendor' ? 0 : 6000000,
        ]);

        BankInformation::create([
            'employee_id' => $emp->id,
            'bank_name' => 'bca',
            'account_number' => (string) random_int(1000000000, 9999999999),
            'account_holder_name' => $name,
        ]);

        return [$user, $emp];
    }

    public function test_employee_can_direct_edit_category_a_but_category_b_rejected_on_direct_endpoint(): void
    {
        [$empUser, $emp] = $this->createEmployee('Budi Direct');

        // Category A succeeds
        $this->actingAs($empUser, 'sanctum')
            ->putJson('/api/v1/my-profile', [
                'phone' => '0812-3456-7890',
                'address' => 'Jl. Baru No. 99',
                'city' => 'Bandung',
                'postal_code' => '40111',
                'emergency_contact_name' => 'Siti',
                'emergency_contact_relationship' => 'Spouse',
                'emergency_contact_phone' => '081399998888',
            ])
            ->assertStatus(200);

        $emp->refresh();
        $this->assertSame('081234567890', $emp->phone);
        $this->assertSame('Jl. Baru No. 99', $emp->address);
        $this->assertSame('081399998888', $emp->emergencyContacts()->first()->phone);

        // GET /my-profile returns the employee's actual store name from job_information.store
        $this->actingAs($empUser, 'sanctum')
            ->getJson('/api/v1/my-profile')
            ->assertStatus(200)
            ->assertJsonPath('data.job_information.store.id', $this->store->id)
            ->assertJsonPath('data.job_information.store.name', 'Store PIM');

        // Category B (NIK / name / bank) rejected on direct endpoint
        $this->actingAs($empUser, 'sanctum')
            ->putJson('/api/v1/my-profile', [
                'identity_number' => '3171999999999999',
            ])
            ->assertStatus(422);

        // Category C (monthly_salary) rejected on direct endpoint
        $this->actingAs($empUser, 'sanctum')
            ->putJson('/api/v1/my-profile', [
                'monthly_salary' => 99000000,
            ])
            ->assertStatus(422);
    }

    public function test_request_lifecycle_pending_limit_cancel_idor_and_private_attachment_security(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [$empAUser] = $this->createEmployee('Alice Owner');
        [$empBUser] = $this->createEmployee('Bob Intruder');

        // 1. Disguised PHP file renamed as .pdf must be rejected (422)
        $fakePhpPdf = UploadedFile::fake()->createWithContent('evil.pdf', "<?php echo 'pwned'; ?>");
        $this->actingAs($empAUser, 'sanctum')
            ->post('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => json_encode(['name' => 'Alice Updated']),
                'attachments' => [$fakePhpPdf],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // 2. Valid PDF with %PDF- magic bytes succeeds and is stored on PRIVATE local disk (NOT public)
        $validPdf = UploadedFile::fake()->createWithContent('ktp.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $createRes = $this->actingAs($empAUser, 'sanctum')
            ->post('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => json_encode(['name' => 'Alice Updated']),
                'employee_note' => 'Updated legal name per KTP',
                'attachments' => [$validPdf],
            ], ['Accept' => 'application/json']);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending');

        $reqId = $createRes->json('data.id');
        $attId = $createRes->json('data.attachments.0.id');

        $pcr = ProfileChangeRequest::with('attachments')->findOrFail($reqId);
        $storedPath = $pcr->attachments->first()->stored_path;
        Storage::disk('local')->assertExists($storedPath);
        Storage::disk('public')->assertMissing($storedPath);

        // 3. Second pending request in the same section is rejected (422)
        $this->actingAs($empAUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => ['name' => 'Alice Again'],
            ])
            ->assertStatus(422);

        // 4. IDOR: Employee B cannot view, cancel, or download Employee A's request/attachment (403)
        $this->actingAs($empBUser, 'sanctum')
            ->getJson("/api/v1/profile-change-requests/{$reqId}")
            ->assertStatus(403);

        $this->actingAs($empBUser, 'sanctum')
            ->postJson("/api/v1/my-profile/change-requests/{$reqId}/cancel")
            ->assertStatus(403);

        $this->actingAs($empBUser, 'sanctum')
            ->get("/api/v1/profile-change-requests/{$reqId}/attachments/{$attId}", ['Accept' => 'application/json'])
            ->assertStatus(403);

        // Owner CAN download own attachment as forced attachment & audit log records it
        $downloadRes = $this->actingAs($empAUser, 'sanctum')
            ->get("/api/v1/profile-change-requests/{$reqId}/attachments/{$attId}");
        $downloadRes->assertStatus(200)
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', strtolower((string) $downloadRes->headers->get('Content-Disposition')));

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'profile_change_attachment_downloaded')->exists()
        );

        // 5. Owner cancels pending request -> status becomes cancelled
        $this->actingAs($empAUser, 'sanctum')
            ->postJson("/api/v1/my-profile/change-requests/{$reqId}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_hr_approve_reject_conflict_detection_role_restrictions_and_category_c_rejection(): void
    {
        [$hrUser] = $this->createEmployee('HR Reviewer', 'hr', 'full_time', $this->ho);
        [$mgrUser] = $this->createEmployee('Store Manager', 'manager', 'full_time', $this->store);
        [$empUser, $emp] = $this->createEmployee('Citra Staff');
        [$vendorUser] = $this->createEmployee('Vendor Sales', 'employee', 'vendor', $this->store);

        // 1. Category C (salary / job_title) rejected in change request
        $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => ['name' => 'Citra New', 'monthly_salary' => 50000000],
            ])
            ->assertStatus(422);

        // Vendor cannot submit bank_information change request
        $this->actingAs($vendorUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'bank_information',
                'payload' => ['bank_name' => 'mandiri', 'account_number' => '8888777766', 'account_holder_name' => 'Vendor Sales'],
            ])
            ->assertStatus(422);

        // 2. Employee submits NIK + name change
        $newNik = '3171888877776666';
        $reqRes = $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => [
                    'name' => 'Citra Rahmawati',
                    'identity_number' => $newNik,
                ],
            ]);
        $reqRes->assertStatus(201);
        $reqId = $reqRes->json('data.id');

        // 3. Role without profile-change-review (manager, employee) gets 403 on review endpoints
        foreach ([$mgrUser, $empUser] as $unauthorized) {
            $this->actingAs($unauthorized, 'sanctum')->getJson('/api/v1/profile-change-requests')->assertStatus(403);
            $this->actingAs($unauthorized, 'sanctum')->postJson("/api/v1/profile-change-requests/{$reqId}/approve")->assertStatus(403);
            $this->actingAs($unauthorized, 'sanctum')->postJson("/api/v1/profile-change-requests/{$reqId}/reject", ['review_note' => 'Not authorized reason'])->assertStatus(403);
        }

        // 4. Reject without note or <10 chars -> 422
        $this->actingAs($hrUser, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$reqId}/reject", ['review_note' => 'short'])
            ->assertStatus(422);

        // 5. HR approves -> employee updated, audit log recorded with masked NIK
        $this->actingAs($hrUser, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$reqId}/approve", ['review_note' => 'Verified against KTP'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');

        $emp->refresh();
        $this->assertSame('Citra Rahmawati', $emp->user->name);
        $this->assertSame($newNik, $emp->identity_number);

        $auditContent = DB::table('audit_logs')
            ->where('event', 'profile_change_approved')
            ->value('content');
        $this->assertNotNull($auditContent);
        $this->assertStringNotContainsString($newNik, (string) $auditContent);

        // 6. Conflict detection: submit tax change, mutate DB underneath, approve -> 409 Conflict
        $taxRes = $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'tax_bpjs',
                'payload' => ['npwp' => '1234567890123456'],
            ]);
        $taxRes->assertStatus(201);
        $taxReqId = $taxRes->json('data.id');

        // Mutate employee NPWP directly (simulating concurrent HR edit)
        $emp->update(['npwp' => '9999888877776666']);

        $this->actingAs($hrUser, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$taxReqId}/approve")
            ->assertStatus(409);

        // 7. HR rejects with valid note (>= 10 chars) -> employee sees rejection note
        $this->actingAs($hrUser, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$taxReqId}/reject", [
                'review_note' => 'Document does not match the submitted data',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');

        $myList = $this->actingAs($empUser, 'sanctum')
            ->getJson('/api/v1/my-profile/change-requests')
            ->assertStatus(200);

        $rejectedRow = collect($myList->json('data'))->firstWhere('id', $taxReqId);
        $this->assertSame('Document does not match the submitted data', $rejectedRow['review_note']);
    }

    public function test_maker_checker_blocks_self_approval_and_self_rejection_for_hr_admin_and_super_admin(): void
    {
        [$hr1User, $hr1Emp] = $this->createEmployee('HR One', 'hr', 'full_time', $this->ho);
        [$hr2User] = $this->createEmployee('HR Two', 'hr', 'full_time', $this->ho);
        [$adminUser] = $this->createEmployee('Admin Self', 'admin', 'full_time', $this->ho);
        [$superAdminUser] = $this->createEmployee('SuperAdmin Self', 'super-admin', 'full_time', $this->ho);

        // 1. HR1 submits a change request for themselves
        $hr1ReqRes = $this->actingAs($hr1User, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => ['name' => 'HR One Renamed'],
            ]);
        $hr1ReqRes->assertStatus(201);
        $hr1ReqId = $hr1ReqRes->json('data.id');

        // HR1 cannot approve or reject own request -> 403 & data unchanged
        $this->actingAs($hr1User, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$hr1ReqId}/approve")
            ->assertStatus(403)
            ->assertJsonPath('message', 'You cannot review your own change request.');

        $this->actingAs($hr1User, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$hr1ReqId}/reject", [
                'review_note' => 'Self rejection attempt reason',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'You cannot review your own change request.');

        $this->assertSame('HR One', $hr1Emp->fresh()->user->name);
        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'profile_change_self_review_blocked')->exists()
        );

        // Another HR (HR2) CAN approve HR1's request -> 200
        $this->actingAs($hr2User, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$hr1ReqId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');
        $this->assertSame('HR One Renamed', $hr1Emp->fresh()->user->name);

        // 2. Admin and Super-Admin also cannot review their own requests (not bypassed by Gate::before)
        foreach ([$adminUser, $superAdminUser] as $privilegedUser) {
            $res = $this->actingAs($privilegedUser, 'sanctum')
                ->postJson('/api/v1/my-profile/change-requests', [
                    'section' => 'personal_identity',
                    'payload' => ['place_of_birth' => 'Surabaya'],
                ]);
            $res->assertStatus(201);
            $id = $res->json('data.id');

            $this->actingAs($privilegedUser, 'sanctum')
                ->postJson("/api/v1/profile-change-requests/{$id}/approve")
                ->assertStatus(403);

            $this->actingAs($privilegedUser, 'sanctum')
                ->postJson("/api/v1/profile-change-requests/{$id}/reject", [
                    'review_note' => 'Self rejection attempt by privileged user',
                ])
                ->assertStatus(403);
        }
    }

    public function test_birth_date_validation_rejects_future_and_under_15_years_old(): void
    {
        $createPerm = Permission::firstOrCreate(['name' => 'employee-create', 'guard_name' => 'sanctum']);
        Role::findByName('admin', 'sanctum')->givePermissionTo($createPerm);

        [$adminUser] = $this->createEmployee('Admin Dob', 'admin', 'full_time', $this->ho);
        [$empUser] = $this->createEmployee('Emp Dob', 'employee', 'full_time', $this->store);

        $futureDob = now()->addDays(10)->format('Y-m-d');
        $under15Dob = now()->subYears(14)->format('Y-m-d');

        // 1. Profile Change Request rejects future DOB and age < 15
        $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => ['date_of_birth' => $futureDob],
            ])
            ->assertStatus(422);

        $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => ['date_of_birth' => $under15Dob],
            ])
            ->assertStatus(422);

        // 2. Add Employee endpoint rejects future DOB and age < 15
        $basePayload = [
            'name' => 'Young Candidate',
            'email' => 'young.dob@test.local',
            'password' => 'Password123!',
            'roles' => ['employee'],
            'identity_number' => '3171000000007777',
            'phone' => '081234567890',
            'date_of_birth' => $futureDob,
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'job_title' => 'Staff',
            'store_id' => $this->store->id,
            'years_experience' => 0,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
            'bank_name' => 'bca',
            'account_number' => '5555666677',
            'account_holder_name' => 'Young Candidate',
            'educations' => [[
                'level' => 'sma_smk',
                'institution' => 'SMAN 1',
                'start_year' => 2020,
                'end_year' => 2023,
                'is_highest' => true,
            ]],
            'emergency_contacts' => [[
                'full_name' => 'Parent',
                'relationship' => 'Parent',
                'phone' => '081299998888',
            ]],
        ];

        $this->actingAs($adminUser, 'sanctum')
            ->postJson('/api/v1/employees', $basePayload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);

        $basePayload['date_of_birth'] = $under15Dob;
        $this->actingAs($adminUser, 'sanctum')
            ->postJson('/api/v1/employees', $basePayload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_change_request_only_records_actually_changed_fields_and_rejects_masked_values(): void
    {
        [$hrUser] = $this->createEmployee('HR Reviewer Diff', 'hr', 'full_time', $this->ho);
        [$empUser, $emp] = $this->createEmployee('Emp Diff Check', 'employee', 'full_time', $this->store);

        $originalNik = $emp->identity_number;
        $originalDob = $emp->date_of_birth->format('Y-m-d');

        // 1. Submitting NIK containing masking character '*' -> 422
        $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => [
                    'identity_number' => '************' . substr($originalNik, -4),
                    'date_of_birth' => '1991-10-01',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['data' => ['errors' => ['identity_number']]]);

        // 2. Submitting all unchanged fields (including same NIK and trimmed name) -> 422 "No changes detected."
        $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => [
                    'name' => '  ' . $empUser->name . '  ',
                    'identity_number' => $originalNik,
                    'date_of_birth' => $originalDob,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No changes detected.');

        // 3. Changing only date_of_birth while also sending unchanged name & same NIK ->
        //    changes ONLY contains date_of_birth
        $res = $this->actingAs($empUser, 'sanctum')
            ->postJson('/api/v1/my-profile/change-requests', [
                'section' => 'personal_identity',
                'payload' => [
                    'name' => $empUser->name,
                    'identity_number' => $originalNik,
                    'date_of_birth' => '1991-10-01',
                ],
            ])
            ->assertStatus(201);

        $changes = $res->json('data.changes');
        $this->assertCount(1, $changes);
        $this->assertSame('date_of_birth', $changes[0]['field']);
        $this->assertSame('1991-10-01', $changes[0]['new_value']);

        $requestId = $res->json('data.id');

        // 4. Approve updates date_of_birth and leaves identity_number untouched
        $this->actingAs($hrUser, 'sanctum')
            ->postJson("/api/v1/profile-change-requests/{$requestId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');

        $emp->refresh();
        $this->assertSame('1991-10-01', $emp->date_of_birth->format('Y-m-d'));
        $this->assertSame($originalNik, $emp->identity_number);
    }

    public function test_admin_employee_update_rejects_masked_sensitive_fields_with_422(): void
    {
        $editPerm = Permission::firstOrCreate(['name' => 'employee-edit', 'guard_name' => 'sanctum']);
        Role::findByName('admin', 'sanctum')->givePermissionTo($editPerm);

        [$adminUser] = $this->createEmployee('Admin Mask Guard', 'admin', 'full_time', $this->ho);
        [, $emp] = $this->createEmployee('Emp Mask Guard', 'employee', 'full_time', $this->store);

        $originalNik = $emp->identity_number;
        $originalAccount = $emp->bankInformation->account_number;

        // 1. Update with masked NIK containing '*' -> 422
        $this->actingAs($adminUser, 'sanctum')
            ->putJson("/api/v1/employees/{$emp->id}", [
                'identity_number' => '************' . substr($originalNik, -4),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['identity_number']);

        // 2. Update with other masked sensitive fields containing '*' -> 422
        $this->actingAs($adminUser, 'sanctum')
            ->putJson("/api/v1/employees/{$emp->id}", [
                'npwp' => '1234********3456',
                'bpjs_health_number' => '0001****9999',
                'bpjs_employment_number' => '1100****8888',
                'account_number' => '******' . substr($originalAccount, -4),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'npwp',
                'bpjs_health_number',
                'bpjs_employment_number',
                'account_number',
            ]);

        // 3. Original DB values remain intact
        $emp->refresh()->load('bankInformation');
        $this->assertSame($originalNik, $emp->identity_number);
        $this->assertSame($originalAccount, $emp->bankInformation->account_number);
    }

    public function test_admin_employee_update_preserves_sensitive_fields_when_omitted_or_blank_and_updates_when_valid(): void
    {
        $editPerm = Permission::firstOrCreate(['name' => 'employee-edit', 'guard_name' => 'sanctum']);
        Role::findByName('admin', 'sanctum')->givePermissionTo($editPerm);

        [$adminUser] = $this->createEmployee('Admin Preserve', 'admin', 'full_time', $this->ho);
        [, $emp] = $this->createEmployee('Emp Preserve', 'employee', 'full_time', $this->store);

        // Ensure all 5 sensitive fields have non-null values
        $emp->update([
            'npwp' => '1234567890123456',
            'bpjs_health_number' => '0001234567890',
            'bpjs_employment_number' => '1100987654321',
        ]);
        $emp->refresh()->load('bankInformation');

        $originalNik = $emp->identity_number;
        $originalNpwp = $emp->npwp;
        $originalBpjsHealth = $emp->bpjs_health_number;
        $originalBpjsEmp = $emp->bpjs_employment_number;
        $originalAccount = $emp->bankInformation->account_number;

        // 1. Edit without any sensitive fields -> 200 and all 5 sensitive fields remain unchanged
        $this->actingAs($adminUser, 'sanctum')
            ->putJson("/api/v1/employees/{$emp->id}", [
                'job_title' => 'Senior Cashier',
            ])
            ->assertStatus(200);

        $emp->refresh()->load(['jobInformation', 'bankInformation']);
        $this->assertSame('Senior Cashier', $emp->jobInformation->job_title);
        $this->assertSame($originalNik, $emp->identity_number);
        $this->assertSame($originalNpwp, $emp->npwp);
        $this->assertSame($originalBpjsHealth, $emp->bpjs_health_number);
        $this->assertSame($originalBpjsEmp, $emp->bpjs_employment_number);
        $this->assertSame($originalAccount, $emp->bankInformation->account_number);

        // 2. Edit with empty/blank sensitive fields -> 200 and does NOT wipe existing values to null
        $this->actingAs($adminUser, 'sanctum')
            ->putJson("/api/v1/employees/{$emp->id}", [
                'job_title' => 'Lead Cashier',
                'identity_number' => '',
                'npwp' => '   ',
                'bpjs_health_number' => '',
                'bpjs_employment_number' => null,
                'account_number' => '',
            ])
            ->assertStatus(200);

        $emp->refresh()->load(['jobInformation', 'bankInformation']);
        $this->assertSame('Lead Cashier', $emp->jobInformation->job_title);
        $this->assertSame($originalNik, $emp->identity_number);
        $this->assertSame($originalNpwp, $emp->npwp);
        $this->assertSame($originalBpjsHealth, $emp->bpjs_health_number);
        $this->assertSame($originalBpjsEmp, $emp->bpjs_employment_number);
        $this->assertSame($originalAccount, $emp->bankInformation->account_number);

        // 3. Edit with a new valid NIK -> 200 and new NIK is persisted
        $newNik = '3171999988887777';
        $this->actingAs($adminUser, 'sanctum')
            ->putJson("/api/v1/employees/{$emp->id}", [
                'identity_number' => $newNik,
            ])
            ->assertStatus(200);

        $emp->refresh();
        $this->assertSame($newNik, $emp->identity_number);
    }
}
