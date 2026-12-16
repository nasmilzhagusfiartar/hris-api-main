<?php

namespace App\Console\Commands;

use App\Enums\AttendanceStatus;
use App\Enums\BankName;
use App\Enums\EducationLevel;
use App\Enums\EmploymentType;
use App\Enums\Gender;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Enums\SkillLevel;
use App\Enums\WorkLocation;
use App\Models\Attendance;
use App\Models\BankInformation;
use App\Models\EmergencyContact;
use App\Models\EmployeeEducation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\ProfileChangeRequest;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed {--force : Wajib disertakan untuk menjalankan seeder data dummy}';

    protected $description = 'Seed idempotent fictional demo data with real Toys City locations and @hip.co.id emails (APP_ENV=local only)';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Command demo:seed hanya boleh dijalankan pada APP_ENV=local.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->error('Wajib menyertakan flag --force untuk menjalankan demo:seed.');

            return self::FAILURE;
        }

        $demoPassword = trim((string) env('DEMO_USER_PASSWORD', ''));
        if ($demoPassword === '') {
            $this->error('DEMO_USER_PASSWORD belum diatur di .env. Command dibatalkan.');

            return self::FAILURE;
        }

        $passwordHash = Hash::make($demoPassword);

        // 1. Existing Head Office (do NOT alter existing PIM store #5 / code '01')
        $headOffice = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::firstOrCreate(
                ['code' => 'HO-01'],
                [
                    'type' => Store::TYPE_HEAD_OFFICE,
                    'name' => 'Head Office',
                    'brand' => 'PT Toys City',
                    'city' => 'Bekasi',
                    'address' => 'Ruko Giant Blok B8–B9, Jl. Raya Jatiwaringin, Jaticempaka, Kec. Pondok Gede, Kota Bekasi, Jawa Barat 17411',
                    'phone' => null,
                    'is_active' => true,
                ]
            );

        // 2. Rename the 3 previous fictional stores IN-PLACE to real Toys City stores (codes 02-04)
        //    and create the remaining 8 real Toys City stores (codes 05-12) without employees.
        $realStoreDefs = [
            [
                'key' => 'SMB',
                'legacy_codes' => ['TC-SNT', '02'],
                'legacy_names' => ['Toys City Mall Sentosa', 'Toys City Summarecon Mall Bekasi'],
                'code' => '02',
                'name' => 'Toys City Summarecon Mall Bekasi',
                'city' => 'Bekasi',
                'address' => 'Summarecon Mall Bekasi Lt. 3, Jl. Bulevar Ahmad Yani, Marga Mulya, Bekasi Utara, Kota Bekasi',
            ],
            [
                'key' => 'BSD',
                'legacy_codes' => ['TC-HRP', '03'],
                'legacy_names' => ['Toys City Plaza Harapan', 'Toys City AEON Mall BSD'],
                'code' => '03',
                'name' => 'Toys City AEON Mall BSD',
                'city' => 'Tangerang',
                'address' => 'AEON Mall BSD Lt. 2, Jl. BSD Raya Utama, Pagedangan, Kabupaten Tangerang, Banten',
            ],
            [
                'key' => 'BOT',
                'legacy_codes' => ['TC-GLN', '04'],
                'legacy_names' => ['Toys City Galeri Nusantara', 'Toys City Botani Square Bogor'],
                'code' => '04',
                'name' => 'Toys City Botani Square Bogor',
                'city' => 'Bogor',
                'address' => 'Botani Square Lt. LG, Jl. Pajajaran, Bogor',
            ],
            [
                'key' => 'DLM',
                'legacy_codes' => ['05'],
                'legacy_names' => ['Toys City AEON Mall Deltamas Cikarang'],
                'code' => '05',
                'name' => 'Toys City AEON Mall Deltamas Cikarang',
                'city' => 'Cikarang',
                'address' => 'AEON Mall Deltamas Lt. 2, Jl. Ganesha Boulevard, Kota Deltamas, Cikarang Pusat, Kabupaten Bekasi',
            ],
            [
                'key' => 'GLX',
                'legacy_codes' => ['06'],
                'legacy_names' => ['Toys City Galaxy Surabaya'],
                'code' => '06',
                'name' => 'Toys City Galaxy Surabaya',
                'city' => 'Surabaya',
                'address' => 'Galaxy Mall Lt. 3, Jl. Dharma Husada Indah Timur, Mulyorejo, Surabaya',
            ],
            [
                'key' => 'LPG',
                'legacy_codes' => ['07'],
                'legacy_names' => ['Toys City Lampung City Mall'],
                'code' => '07',
                'name' => 'Toys City Lampung City Mall',
                'city' => 'Bandar Lampung',
                'address' => 'Lampung City Mall Lt. Dasar, Jl. Yos Sudarso, Bandar Lampung',
            ],
            [
                'key' => 'BDG',
                'legacy_codes' => ['08'],
                'legacy_names' => ['Toys City Summarecon Mall Bandung'],
                'code' => '08',
                'name' => 'Toys City Summarecon Mall Bandung',
                'city' => 'Bandung',
                'address' => 'Summarecon Mall Bandung Lt. 1, Jl. Grand Bulevar, Gedebage, Bandung',
            ],
            [
                'key' => 'YSM',
                'legacy_codes' => ['09'],
                'legacy_names' => ['Toys City Yasmin Square Bogor'],
                'code' => '09',
                'name' => 'Toys City Yasmin Square Bogor',
                'city' => 'Bogor',
                'address' => 'Yasmin Square Lt. 2, Jl. KH R. Abdullah Bin Nuh, Bogor Barat, Kota Bogor',
            ],
            [
                'key' => 'TRG',
                'legacy_codes' => ['10'],
                'legacy_names' => ['Toys City Hero Terogong Jakarta'],
                'code' => '10',
                'name' => 'Toys City Hero Terogong Jakarta',
                'city' => 'Jakarta Selatan',
                'address' => 'Hero Terogong Lt. 2, Jl. Terogong Raya, Cilandak Barat, Jakarta Selatan',
            ],
            [
                'key' => 'KMG',
                'legacy_codes' => ['11'],
                'legacy_names' => ['Toys City Hero Kemang Villa Jakarta'],
                'code' => '11',
                'name' => 'Toys City Hero Kemang Villa Jakarta',
                'city' => 'Jakarta Selatan',
                'address' => 'Hero Kemang Villa Lt. 2, Jl. Kemang Selatan I, Mampang Prapatan, Jakarta Selatan',
            ],
            [
                'key' => 'TRS',
                'legacy_codes' => ['12'],
                'legacy_names' => ['Toys City Teras Kota BSD'],
                'code' => '12',
                'name' => 'Toys City Teras Kota BSD',
                'city' => 'Tangerang Selatan',
                'address' => 'Teras Kota Entertainment Center, Jl. Pahlawan Seribu, Lengkong Gudang, Serpong, Tangerang Selatan',
            ],
        ];

        $stores = [];
        foreach ($realStoreDefs as $def) {
            $store = Store::withTrashed()
                ->whereIn('code', $def['legacy_codes'])
                ->orWhereIn('name', $def['legacy_names'])
                ->first();

            if ($store) {
                if ($store->trashed()) {
                    $store->restore();
                }
                $store->update([
                    'code' => $def['code'],
                    'type' => Store::TYPE_STORE,
                    'name' => $def['name'],
                    'brand' => 'Toys City',
                    'city' => $def['city'],
                    'address' => $def['address'],
                    'phone' => null,
                    'is_active' => true,
                ]);
            } else {
                $store = Store::create([
                    'code' => $def['code'],
                    'type' => Store::TYPE_STORE,
                    'name' => $def['name'],
                    'brand' => 'Toys City',
                    'city' => $def['city'],
                    'address' => $def['address'],
                    'phone' => null,
                    'is_active' => true,
                ]);
            }

            $stores[$def['key']] = $store->fresh();
        }

        // 3. Fictional employees with @hip.co.id emails (migrating old @tchris.test accounts in-place)
        //    8 real vendors (Emway, MAP, Tosyen, CCM, Agatha, Intex, Bariel, MSC) -> 9 vendor employees total across 3 stores
        $staffSpecs = [
            // Head Office (2)
            ['old_email' => 'hr.demo@tchris.test', 'email' => 'rina.kartika@hip.co.id', 'name' => 'Rina Kartika', 'role' => 'hr', 'store' => 'HO', 'title' => 'HR Officer', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-02-01', 'salary' => 8500000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'finance.demo@tchris.test', 'email' => 'darmawan.putra@hip.co.id', 'name' => 'Darmawan Putra', 'role' => 'finance', 'store' => 'HO', 'title' => 'Finance Specialist', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-05-15', 'salary' => 8800000, 'gender' => Gender::MALE->value],

            // Toys City Summarecon Mall Bekasi (10 active: 7 internal + 3 vendor)
            ['old_email' => 'kt.sentosa@tchris.test', 'email' => 'hendra.wijaya@hip.co.id', 'name' => 'Hendra Wijaya', 'role' => 'manager', 'store' => 'SMB', 'title' => 'Kepala Toko', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2023-03-01', 'salary' => 9200000, 'gender' => Gender::MALE->value, 'is_head' => true],
            ['old_email' => 'spv.sentosa@tchris.test', 'email' => 'lestari.wulandari@hip.co.id', 'name' => 'Lestari Wulandari', 'role' => 'manager', 'store' => 'SMB', 'title' => 'Supervisor', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-07-01', 'salary' => 7400000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kk.sentosa@tchris.test', 'email' => 'nadia.permata@hip.co.id', 'name' => 'Nadia Permata', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Kepala Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-01-10', 'salary' => 6200000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kasir1.sentosa@tchris.test', 'email' => 'bagus.pratama@hip.co.id', 'name' => 'Bagus Pratama', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2025-02-01', 'salary' => 5400000, 'gender' => Gender::MALE->value],
            ['old_email' => 'kasir2.sentosa@tchris.test', 'email' => 'putri.rahmawati@hip.co.id', 'name' => 'Putri Rahmawati', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Kasir', 'type' => EmploymentType::CONTRACT->value, 'start' => '2026-04-01', 'salary' => 5200000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kasir3.sentosa@tchris.test', 'email' => 'fajar.nugroho@hip.co.id', 'name' => 'Fajar Nugroho', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Kasir', 'type' => EmploymentType::CONTRACT->value, 'start' => '2026-06-15', 'salary' => 5200000, 'gender' => Gender::MALE->value],
            ['old_email' => 'gudang.sentosa@tchris.test', 'email' => 'slamet.riyadi@hip.co.id', 'name' => 'Slamet Riyadi', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Staff Gudang', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-09-01', 'salary' => 5600000, 'gender' => Gender::MALE->value],
            ['old_email' => 'vendor1.sentosa@tchris.test', 'email' => 'siti.aminah@hip.co.id', 'name' => 'Siti Aminah', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Emway', 'start' => '2024-10-01', 'salary' => 0, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'vendor2.sentosa@tchris.test', 'email' => 'rizky.ramadhan@hip.co.id', 'name' => 'Rizky Ramadhan', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'MAP', 'start' => '2026-05-01', 'salary' => 0, 'gender' => Gender::MALE->value],
            ['old_email' => null, 'email' => 'tiara.ananda@hip.co.id', 'name' => 'Tiara Ananda', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Tosyen', 'start' => '2025-04-10', 'salary' => 0, 'gender' => Gender::FEMALE->value],

            // Toys City AEON Mall BSD (9 active: 6 internal + 3 vendor)
            ['old_email' => 'kt.harapan@tchris.test', 'email' => 'bambang.suryanto@hip.co.id', 'name' => 'Bambang Suryanto', 'role' => 'manager', 'store' => 'BSD', 'title' => 'Kepala Toko', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2023-06-01', 'salary' => 9000000, 'gender' => Gender::MALE->value, 'is_head' => true],
            ['old_email' => 'spv.harapan@tchris.test', 'email' => 'dewi.anggraini@hip.co.id', 'name' => 'Dewi Anggraini', 'role' => 'manager', 'store' => 'BSD', 'title' => 'Supervisor', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-08-10', 'salary' => 7200000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kk.harapan@tchris.test', 'email' => 'ayu.safitri@hip.co.id', 'name' => 'Ayu Safitri', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Kepala Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-04-01', 'salary' => 6100000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kasir1.harapan@tchris.test', 'email' => 'dimas.saputra@hip.co.id', 'name' => 'Dimas Saputra', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2025-01-15', 'salary' => 5400000, 'gender' => Gender::MALE->value],
            ['old_email' => 'kasir2.harapan@tchris.test', 'email' => 'melati.kusuma@hip.co.id', 'name' => 'Melati Kusuma', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Kasir', 'type' => EmploymentType::CONTRACT->value, 'start' => '2026-03-01', 'salary' => 5200000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'gudang.harapan@tchris.test', 'email' => 'eko.prasetyo@hip.co.id', 'name' => 'Eko Prasetyo', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Staff Gudang', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-11-01', 'salary' => 5500000, 'gender' => Gender::MALE->value],
            ['old_email' => 'vendor1.harapan@tchris.test', 'email' => 'tania.maharani@hip.co.id', 'name' => 'Tania Maharani', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'CCM', 'start' => '2025-03-01', 'salary' => 0, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'vendor2.harapan@tchris.test', 'email' => 'ilham.hidayat@hip.co.id', 'name' => 'Ilham Hidayat', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Agatha', 'start' => '2026-07-01', 'salary' => 0, 'gender' => Gender::MALE->value],
            ['old_email' => null, 'email' => 'farah.nabila@hip.co.id', 'name' => 'Farah Nabila', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Intex', 'start' => '2025-05-01', 'salary' => 0, 'gender' => Gender::FEMALE->value],

            // Toys City Botani Square Bogor (10 active: 7 internal + 3 vendor)
            ['old_email' => 'kt.nusantara@tchris.test', 'email' => 'agus.setiawan@hip.co.id', 'name' => 'Agus Setiawan', 'role' => 'manager', 'store' => 'BOT', 'title' => 'Kepala Toko', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2023-09-01', 'salary' => 9100000, 'gender' => Gender::MALE->value, 'is_head' => true],
            ['old_email' => 'spv.nusantara@tchris.test', 'email' => 'ratna.sari@hip.co.id', 'name' => 'Ratna Sari', 'role' => 'manager', 'store' => 'BOT', 'title' => 'Supervisor', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-10-01', 'salary' => 7300000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kk.nusantara@tchris.test', 'email' => 'intan.puspita@hip.co.id', 'name' => 'Intan Puspita', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Kepala Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-03-15', 'salary' => 6100000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kasir1.nusantara@tchris.test', 'email' => 'arif.budiman@hip.co.id', 'name' => 'Arif Budiman', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2025-04-01', 'salary' => 5400000, 'gender' => Gender::MALE->value],
            ['old_email' => 'kasir2.nusantara@tchris.test', 'email' => 'wulan.oktaviani@hip.co.id', 'name' => 'Wulan Oktaviani', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Kasir', 'type' => EmploymentType::CONTRACT->value, 'start' => '2026-05-10', 'salary' => 5200000, 'gender' => Gender::FEMALE->value],
            ['old_email' => 'kasir3.nusantara@tchris.test', 'email' => 'yusuf.kurniawan@hip.co.id', 'name' => 'Yusuf Kurniawan', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2024-12-01', 'salary' => 5400000, 'gender' => Gender::MALE->value],
            ['old_email' => 'gudang.nusantara@tchris.test', 'email' => 'wahyu.santoso@hip.co.id', 'name' => 'Wahyu Santoso', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Staff Gudang', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2025-06-01', 'salary' => 5500000, 'gender' => Gender::MALE->value],
            ['old_email' => 'vendor1.nusantara@tchris.test', 'email' => 'novi.andriani@hip.co.id', 'name' => 'Novi Andriani', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Bariel', 'start' => '2024-06-01', 'salary' => 0, 'gender' => Gender::FEMALE->value],
            ['old_email' => null, 'email' => 'rendra.maulana@hip.co.id', 'name' => 'Rendra Maulana', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'MSC', 'start' => '2025-08-01', 'salary' => 0, 'gender' => Gender::MALE->value],
            ['old_email' => null, 'email' => 'citra.kirana@hip.co.id', 'name' => 'Citra Kirana', 'role' => 'employee', 'store' => 'BOT', 'title' => 'Sales Counter', 'type' => EmploymentType::VENDOR->value, 'vendor' => 'Emway', 'start' => '2026-02-01', 'salary' => 0, 'gender' => Gender::FEMALE->value],

            // 2 Resigned Internal Employees (for Paklaring testing)
            ['old_email' => 'resign1.demo@tchris.test', 'email' => 'galih.prakoso@hip.co.id', 'name' => 'Galih Prakoso', 'role' => 'employee', 'store' => 'SMB', 'title' => 'Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2023-08-01', 'end' => '2026-11-30', 'status' => JobStatus::RESIGNED->value, 'salary' => 5500000, 'gender' => Gender::MALE->value],
            ['old_email' => 'resign2.demo@tchris.test', 'email' => 'maya.puspitasari@hip.co.id', 'name' => 'Maya Puspitasari', 'role' => 'employee', 'store' => 'BSD', 'title' => 'Kepala Kasir', 'type' => EmploymentType::FULL_TIME->value, 'start' => '2023-04-15', 'end' => '2026-12-05', 'status' => JobStatus::RESIGNED->value, 'salary' => 6300000, 'gender' => Gender::FEMALE->value],
        ];

        $profilesByEmail = [];
        $accountsByRole = [];
        $dummyCountByStore = [];
        $vendorCountByName = [];

        foreach ($staffSpecs as $idx => $spec) {
            $seq = $idx + 1;
            $status = $spec['status'] ?? JobStatus::ACTIVE->value;
            $isActiveUser = $status === JobStatus::ACTIVE->value;
            $store = $spec['store'] === 'HO' ? $headOffice : $stores[$spec['store']];

            // Find existing demo user by new email or legacy @tchris.test email (in-place email update, no duplicates)
            $user = User::withTrashed()->where('email', $spec['email'])->first();
            if (! $user && ! empty($spec['old_email'])) {
                $user = User::withTrashed()->where('email', $spec['old_email'])->first();
                if ($user) {
                    $user->update(['email' => $spec['email']]);
                }
            }

            if (! $user) {
                $user = User::create([
                    'name' => $spec['name'],
                    'email' => $spec['email'],
                    'password' => $passwordHash,
                    'is_active' => $isActiveUser,
                ]);
                $user->syncRoles([$spec['role']]);
            }

            if (! empty($spec['is_head']) && ! $store->head_user_id) {
                $store->update(['head_user_id' => $user->id]);
            }

            $code = sprintf('TC-DEMO-%03d', $seq);
            $nik = sprintf('990101010190%04d', $seq);
            $npwp = sprintf('990101010190%04d', $seq);
            $phone = sprintf('08120000%04d', $seq);
            $accNo = sprintf('000%07d', 100000 + $seq);

            $profile = EmployeeProfile::withTrashed()->where('user_id', $user->id)->first();
            if (! $profile) {
                // Ensure unique code & identity_number if inserting new vendor rows
                while (EmployeeProfile::withTrashed()->where('code', $code)->exists()) {
                    $seq += 100;
                    $code = sprintf('TC-DEMO-%03d', $seq);
                    $nik = sprintf('990101010190%04d', $seq);
                    $npwp = $nik;
                    $phone = sprintf('08120000%04d', $seq);
                    $accNo = sprintf('000%07d', 100000 + $seq);
                }
                $profile = EmployeeProfile::create([
                    'user_id' => $user->id,
                    'code' => $code,
                    'identity_number' => $nik,
                    'npwp' => $npwp,
                    'use_nik_as_npwp' => true,
                    'phone' => $phone,
                    'date_of_birth' => sprintf('199%d-%02d-%02d', $seq % 8, (($seq % 12) + 1), (($seq % 25) + 1)),
                    'gender' => $spec['gender'],
                    'marital_status' => $seq % 2 === 0 ? 'married' : 'single',
                    'number_of_dependents' => $seq % 3,
                    'place_of_birth' => 'Bekasi',
                    'address' => sprintf('Jl. Kenanga Raya Blok D No. %d, Bekasi', $seq),
                    'city' => 'Bekasi',
                    'postal_code' => '17411',
                    'nationality' => 'Indonesia',
                ]);
            }

            $existingJob = JobInformation::where('employee_id', $profile->id)->first();
            if (! $existingJob) {
                JobInformation::create([
                    'employee_id' => $profile->id,
                    'store_id' => $store->id,
                    'job_title' => $spec['title'],
                    'years_experience' => ($seq % 5) + 1,
                    'status' => $status,
                    'employment_type' => $spec['type'],
                    'vendor_name' => $spec['vendor'] ?? null,
                    'work_location' => $spec['store'] === 'HO' ? WorkLocation::OFFICE->value : WorkLocation::STORE->value,
                    'start_date' => $spec['start'],
                    'end_date' => $spec['end'] ?? null,
                    'monthly_salary' => $spec['salary'],
                    'skill_level' => SkillLevel::INTERMEDIATE->value,
                ]);
            } else {
                $updates = [];
                if ($spec['type'] === EmploymentType::VENDOR->value) {
                    $updates['job_title'] = $spec['title'];
                    $updates['vendor_name'] = $spec['vendor'];
                }
                if ($existingJob->getRawOriginal('skill_level') === 'mid') {
                    $updates['skill_level'] = SkillLevel::INTERMEDIATE->value;
                }
                if (! empty($updates)) {
                    $existingJob->update($updates);
                }
            }

            if ($spec['type'] !== EmploymentType::VENDOR->value && ! BankInformation::where('employee_id', $profile->id)->exists()) {
                BankInformation::create([
                    'employee_id' => $profile->id,
                    'bank_name' => BankName::BCA->value,
                    'account_number' => $accNo,
                    'account_holder_name' => $spec['name'],
                ]);
            }

            if (! EmployeeEducation::where('employee_id', $profile->id)->exists()) {
                EmployeeEducation::create([
                    'employee_id' => $profile->id,
                    'level' => $spec['store'] === 'HO' ? EducationLevel::S1->value : EducationLevel::SMA_SMK->value,
                    'institution' => $spec['store'] === 'HO' ? 'Universitas Nusantara' : 'SMK Negeri 1 Bekasi',
                    'major' => $spec['store'] === 'HO' ? 'Manajemen' : 'Akuntansi',
                    'start_year' => 2014,
                    'end_year' => 2017,
                    'is_highest' => true,
                ]);
            }

            if (! EmergencyContact::where('employee_id', $profile->id)->exists()) {
                EmergencyContact::create([
                    'employee_id' => $profile->id,
                    'full_name' => 'Keluarga '.$spec['name'],
                    'relationship' => 'Family',
                    'phone' => sprintf('08120001%04d', $seq),
                ]);
            }

            $profilesByEmail[$spec['email']] = $profile->load('jobInformation.store', 'user');
            $accountsByRole[$spec['role']][] = $spec['email'].($isActiveUser ? '' : ' (resigned)');
            $dummyCountByStore[$store->name] = ($dummyCountByStore[$store->name] ?? 0) + 1;
            if (! empty($spec['vendor'])) {
                $vendorCountByName[$spec['vendor']] = ($vendorCountByName[$spec['vendor']] ?? 0) + 1;
            }
        }

        // 4. Leave Requests
        $hrProfile = $profilesByEmail['rina.kartika@hip.co.id'];
        $ktSmb = $profilesByEmail['hendra.wijaya@hip.co.id'];

        $leaveSpecs = [
            ['email' => 'nadia.permata@hip.co.id', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-10-20', 'end' => '2026-10-21', 'days' => 2, 'status' => LeaveRequest::STATUS_APPROVED, 'approver' => $ktSmb->id, 'reason' => 'Acara keluarga di luar kota'],
            ['email' => 'bagus.pratama@hip.co.id', 'type' => LeaveType::SICK_LEAVE->value, 'start' => '2026-11-05', 'end' => '2026-11-06', 'days' => 2, 'status' => LeaveRequest::STATUS_APPROVED, 'approver' => $ktSmb->id, 'reason' => 'Demam dan istirahat dokter'],
            ['email' => 'eko.prasetyo@hip.co.id', 'type' => LeaveType::PERSONAL_LEAVE->value, 'start' => '2026-11-12', 'end' => '2026-11-12', 'days' => 1, 'status' => LeaveRequest::STATUS_APPROVED, 'approver' => $hrProfile->id, 'reason' => 'Pengurusan dokumen kependudukan'],
            ['email' => 'hendra.wijaya@hip.co.id', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-22', 'end' => '2026-12-24', 'days' => 3, 'status' => LeaveRequest::STATUS_PENDING, 'approver' => null, 'reason' => 'Cuti tahunan akhir tahun'],
            ['email' => 'dimas.saputra@hip.co.id', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-28', 'end' => '2026-12-29', 'days' => 2, 'status' => LeaveRequest::STATUS_PENDING, 'approver' => null, 'reason' => 'Keperluan keluarga'],
            ['email' => 'arif.budiman@hip.co.id', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-19', 'end' => '2026-12-20', 'days' => 2, 'status' => LeaveRequest::STATUS_REJECTED, 'approver' => $hrProfile->id, 'reason' => 'Jadwal peak season toko padat'],
        ];

        $approvedLeaveDates = [];
        foreach ($leaveSpecs as $ls) {
            $emp = $profilesByEmail[$ls['email']];
            $exists = LeaveRequest::where('employee_id', $emp->id)
                ->whereDate('start_date', $ls['start'])
                ->where('leave_type', $ls['type'])
                ->exists();
            if (! $exists) {
                LeaveRequest::create([
                    'employee_id' => $emp->id,
                    'leave_type' => $ls['type'],
                    'start_date' => $ls['start'],
                    'end_date' => $ls['end'],
                    'total_days' => $ls['days'],
                    'reason' => $ls['reason'],
                    'status' => $ls['status'],
                    'approved_by' => $ls['approver'],
                ]);
            }
            if ($ls['status'] === LeaveRequest::STATUS_APPROVED) {
                foreach (CarbonPeriod::create($ls['start'], $ls['end']) as $d) {
                    $approvedLeaveDates[$emp->id][$d->toDateString()] = true;
                }
            }
        }

        // 5. Attendances: 2026-10-16 .. 2026-12-15
        $period = CarbonPeriod::create('2026-10-16', '2026-12-15');
        $empIndex = 0;
        foreach ($profilesByEmail as $emp) {
            $empIndex++;
            $job = $emp->jobInformation;
            $isHo = $job->store?->type === Store::TYPE_HEAD_OFFICE;
            $endDate = $job->end_date ? Carbon::parse($job->end_date) : null;
            $restDayOfWeek = $empIndex % 7;

            $existingDates = Attendance::where('employee_id', $emp->id)
                ->whereBetween('date', ['2026-10-16', '2026-12-15'])
                ->pluck('date')
                ->map(fn ($d) => Carbon::parse($d)->toDateString())
                ->flip()
                ->all();

            $rows = [];
            foreach ($period as $day) {
                $dateStr = $day->toDateString();
                if ($endDate && $day->gt($endDate)) {
                    continue;
                }
                if (isset($existingDates[$dateStr]) || isset($approvedLeaveDates[$emp->id][$dateStr])) {
                    continue;
                }
                if ($isHo && $day->isWeekend()) {
                    continue;
                }
                if (! $isHo && $day->dayOfWeek === $restDayOfWeek) {
                    continue;
                }

                $hash = ($empIndex * 31 + $day->dayOfYear) % 37;
                if ($hash === 0) {
                    continue; // Alfa
                }

                $checkInHour = 8 + ($hash % 3);
                $checkInMin = ($hash * 7) % 55;
                $checkIn = $day->copy()->setTime($checkInHour, $checkInMin, 0);
                $forgotCheckout = ($hash === 1 && $day->lt(Carbon::parse('2026-12-15')));
                $checkOut = $forgotCheckout ? null : $checkIn->copy()->addHours(8)->addMinutes(30);

                $rows[] = [
                    'employee_id' => $emp->id,
                    'date' => $dateStr,
                    'check_in' => $checkIn->toDateTimeString(),
                    'check_out' => $checkOut?->toDateTimeString(),
                    'status' => AttendanceStatus::PRESENT->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($rows)) {
                DB::table('attendances')->insert($rows);
            }
        }

        // 6. Profile Change Requests
        $pcrSpecs = [
            [
                'email' => 'bagus.pratama@hip.co.id',
                'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Pembaruan status pernikahan sesuai KK terbaru',
                'changes' => [['field' => 'marital_status', 'label' => 'Marital Status', 'old_value' => 'single', 'new_value' => 'married', 'is_sensitive' => false]],
                'payload' => ['marital_status' => 'married'],
            ],
            [
                'email' => 'ayu.safitri@hip.co.id',
                'section' => ProfileChangeRequest::SECTION_BANK_INFORMATION,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Penggantian nomor rekening BCA baru',
                'changes' => [['field' => 'account_number', 'label' => 'Account Number', 'old_value' => '******0014', 'new_value' => '******9014', 'is_sensitive' => true]],
                'payload' => ['bank_name' => BankName::BCA->value, 'account_number' => '0009999014', 'account_holder_name' => 'Ayu Safitri'],
            ],
            [
                'email' => 'wahyu.santoso@hip.co.id',
                'section' => ProfileChangeRequest::SECTION_TAX_BPJS,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Penambahan nomor BPJS Kesehatan',
                'changes' => [['field' => 'bpjs_health_number', 'label' => 'BPJS Health Number', 'old_value' => null, 'new_value' => '*********0026', 'is_sensitive' => true]],
                'payload' => ['bpjs_health_number' => '0009999990026'],
            ],
            [
                'email' => 'lestari.wulandari@hip.co.id',
                'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
                'status' => ProfileChangeRequest::STATUS_APPROVED,
                'note' => 'Pembaruan jumlah tanggungan',
                'review_note' => 'Sesuai kartu keluarga',
                'changes' => [['field' => 'number_of_dependents', 'label' => 'Number of Dependents', 'old_value' => 0, 'new_value' => 1, 'is_sensitive' => false]],
                'payload' => ['number_of_dependents' => 1],
            ],
            [
                'email' => 'melati.kusuma@hip.co.id',
                'section' => ProfileChangeRequest::SECTION_BANK_INFORMATION,
                'status' => ProfileChangeRequest::STATUS_REJECTED,
                'note' => 'Perubahan nama pemilik rekening',
                'review_note' => 'Nama pemilik rekening harus sesuai KTP karyawan',
                'changes' => [['field' => 'account_holder_name', 'label' => 'Account Holder Name', 'old_value' => 'Melati Kusuma', 'new_value' => 'Keluarga Melati', 'is_sensitive' => false]],
                'payload' => ['account_holder_name' => 'Keluarga Melati'],
            ],
        ];

        $hrUserId = $hrProfile->user_id;
        foreach ($pcrSpecs as $ps) {
            $emp = $profilesByEmail[$ps['email']];
            $exists = ProfileChangeRequest::where('employee_profile_id', $emp->id)
                ->where('section', $ps['section'])
                ->where('employee_note', $ps['note'])
                ->exists();
            if (! $exists) {
                ProfileChangeRequest::create([
                    'employee_profile_id' => $emp->id,
                    'requested_by' => $emp->user_id,
                    'section' => $ps['section'],
                    'changes' => $ps['changes'],
                    'payload' => $ps['payload'],
                    'employee_note' => $ps['note'],
                    'status' => $ps['status'],
                    'reviewed_by' => $ps['status'] !== ProfileChangeRequest::STATUS_PENDING ? $hrUserId : null,
                    'reviewed_at' => $ps['status'] !== ProfileChangeRequest::STATUS_PENDING ? now()->subDays(3) : null,
                    'review_note' => $ps['review_note'] ?? null,
                ]);
            }
        }

        // 7. Payrolls (internal employees only, no vendors; preserve existing snapshots)
        $payrollSpecs = [
            ['salary_month' => '2026-11-01', 'start' => '2026-10-16', 'end' => '2026-11-15', 'status' => Payroll::STATUS_PAID, 'pay_date' => '2026-11-25'],
            ['salary_month' => '2026-12-01', 'start' => '2026-11-16', 'end' => '2026-12-15', 'status' => Payroll::STATUS_DRAFT, 'pay_date' => null],
        ];

        foreach ($payrollSpecs as $pSpec) {
            $payroll = Payroll::withTrashed()
                ->whereDate('salary_month', $pSpec['salary_month'])
                ->first();
            if (! $payroll) {
                $payroll = Payroll::create([
                    'salary_month' => $pSpec['salary_month'],
                    'period_start' => $pSpec['start'],
                    'period_end' => $pSpec['end'],
                    'status' => $pSpec['status'],
                    'pay_date' => $pSpec['pay_date'],
                    'payment_date' => $pSpec['pay_date'],
                ]);
            }

            foreach ($profilesByEmail as $emp) {
                $job = $emp->jobInformation;
                if ($job->employment_type === EmploymentType::VENDOR->value) {
                    continue;
                }
                if ($pSpec['status'] === Payroll::STATUS_DRAFT && $job->status !== JobStatus::ACTIVE->value) {
                    continue;
                }
                if (PayrollDetail::where('payroll_id', $payroll->id)->where('employee_id', $emp->id)->exists()) {
                    continue;
                }

                $workingDays = $job->store?->type === Store::TYPE_HEAD_OFFICE ? 22 : 26;
                $attended = Attendance::where('employee_id', $emp->id)
                    ->whereBetween('date', [$pSpec['start'], $pSpec['end']])
                    ->count();
                $attended = min($attended, $workingDays);
                $absent = max(0, $workingDays - $attended);
                $baseSalary = (float) $job->monthly_salary;
                $deduction = $workingDays > 0 ? round(($baseSalary / $workingDays) * $absent, 2) : 0;
                $finalSalary = max(0, round($baseSalary - $deduction, 2));

                PayrollDetail::create([
                    'payroll_id' => $payroll->id,
                    'employee_id' => $emp->id,
                    'employee_name_snapshot' => $emp->user->name,
                    'employee_code_snapshot' => $emp->code,
                    'employee_location_snapshot' => $job->store?->name ?? 'Head Office',
                    'employee_job_title_snapshot' => $job->job_title,
                    'original_salary' => $baseSalary,
                    'final_salary' => $finalSalary,
                    'working_days' => $workingDays,
                    'attended_days' => $attended,
                    'late_days' => 0,
                    'sick_days' => 0,
                    'permission_days' => 0,
                    'leave_days' => 0,
                    'absent_days' => $absent,
                    'deduction_amount' => $deduction,
                ]);
            }
        }

        // 8. Projects (3 store projects incl. Pameran Mainan Akhir Tahun + 1 Head Office cross-location project)
        $projectSpecs = [
            [
                'store' => $stores['SMB'],
                'legacy_names' => ['Pameran Mainan Akhir Tahun'],
                'name' => 'Pameran Mainan Akhir Tahun',
                'type' => ProjectType::EVENT_EXHIBITION->value,
                'venue' => 'Atrium Utama Summarecon Mall Bekasi',
                'start' => '2026-12-18',
                'end' => '2026-12-31',
                'pic' => 'hendra.wijaya@hip.co.id',
                'members' => ['lestari.wulandari@hip.co.id', 'bagus.pratama@hip.co.id', 'siti.aminah@hip.co.id'],
            ],
            [
                'store' => $stores['BSD'],
                'legacy_names' => ['Renovasi Area Display Plaza Harapan', 'Renovasi Area Display AEON Mall BSD'],
                'name' => 'Renovasi Area Display AEON Mall BSD',
                'type' => ProjectType::RENOVATION->value,
                'venue' => 'AEON Mall BSD Lt. 2',
                'start' => '2026-12-10',
                'end' => '2026-12-20',
                'pic' => 'bambang.suryanto@hip.co.id',
                'members' => ['dewi.anggraini@hip.co.id', 'eko.prasetyo@hip.co.id'],
            ],
            [
                'store' => $stores['BOT'],
                'legacy_names' => ['Promo Liburan Sekolah Galeri Nusantara', 'Promo Liburan Sekolah Botani Square Bogor'],
                'name' => 'Promo Liburan Sekolah Botani Square Bogor',
                'type' => ProjectType::PROMO_CAMPAIGN->value,
                'venue' => 'Toys City Botani Square Bogor',
                'start' => '2026-12-14',
                'end' => '2026-12-28',
                'pic' => 'agus.setiawan@hip.co.id',
                'members' => ['intan.puspita@hip.co.id', 'arif.budiman@hip.co.id', 'novi.andriani@hip.co.id'],
            ],
            [
                'store' => $headOffice,
                'legacy_names' => ['Kickoff Program Retail Nasional 2027'],
                'name' => 'Kickoff Program Retail Nasional 2027',
                'type' => ProjectType::EVENT_EXHIBITION->value,
                'venue' => 'Head Office Bekasi',
                'start' => '2026-12-21',
                'end' => '2026-12-23',
                'pic' => 'rina.kartika@hip.co.id',
                'members' => ['darmawan.putra@hip.co.id', 'hendra.wijaya@hip.co.id', 'bambang.suryanto@hip.co.id', 'agus.setiawan@hip.co.id', 'siti.aminah@hip.co.id'],
            ],
        ];

        foreach ($projectSpecs as $pr) {
            $pic = $profilesByEmail[$pr['pic']];
            $project = Project::where('store_id', $pr['store']->id)
                ->whereIn('name', $pr['legacy_names'])
                ->first();

            if ($project) {
                $updates = [
                    'name' => $pr['name'],
                    'type' => $pr['type'],
                    'venue' => $pr['venue'],
                ];
                if ($project->status === 'planned') {
                    $updates['status'] = ProjectStatus::UPCOMING->value;
                }
                $project->update($updates);
            } else {
                $project = Project::create([
                    'store_id' => $pr['store']->id,
                    'name' => $pr['name'],
                    'type' => $pr['type'],
                    'venue' => $pr['venue'],
                    'priority' => ProjectPriority::MEDIUM->value,
                    'status' => ProjectStatus::UPCOMING->value,
                    'start_date' => $pr['start'],
                    'end_date' => $pr['end'],
                    'project_leader_id' => $pic->id,
                ]);
            }

            $allMemberIds = array_unique(array_merge(
                [$pic->id],
                array_map(fn ($e) => $profilesByEmail[$e]->id, $pr['members'])
            ));

            foreach ($allMemberIds as $empId) {
                ProjectMember::firstOrCreate(
                    ['project_id' => $project->id, 'employee_id' => $empId],
                    [
                        'role' => $empId === $pic->id ? 'PIC' : 'Member',
                        'joined_at' => now(),
                    ]
                );
            }
        }

        // Summary output
        $this->info('Demo data seeding completed (idempotent).');
        $this->table(
            ['Table', 'Total Rows'],
            [
                ['stores', Store::count()],
                ['users', User::count()],
                ['employee_profiles', EmployeeProfile::count()],
                ['attendances', Attendance::count()],
                ['leave_requests', LeaveRequest::count()],
                ['profile_change_requests', ProfileChangeRequest::count()],
                ['payrolls', Payroll::count()],
                ['payroll_details', PayrollDetail::count()],
                ['projects', Project::count()],
                ['project_members', ProjectMember::count()],
            ]
        );

        $this->line('');
        $this->info('Jumlah karyawan dummy per lokasi:');
        foreach ($dummyCountByStore as $locName => $cnt) {
            $this->line("  - {$locName}: {$cnt}");
        }

        $this->line('');
        $this->info('Jumlah karyawan vendor dummy per nama vendor:');
        foreach ($vendorCountByName as $vName => $cnt) {
            $this->line("  - {$vName}: {$cnt}");
        }

        $this->line('');
        $this->info('Daftar akun dummy (@hip.co.id) per role:');
        foreach ($accountsByRole as $role => $emails) {
            $this->line("  [{$role}] (" . count($emails) . '): ' . implode(', ', $emails));
        }

        return self::SUCCESS;
    }
}
