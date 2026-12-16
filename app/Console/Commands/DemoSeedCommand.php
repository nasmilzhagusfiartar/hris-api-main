<?php

namespace App\Console\Commands;

use App\Enums\BankName;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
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

    protected $description = 'Seed idempotent fictional demo data for TC HRIS (APP_ENV=local only)';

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

        // 1. Locations: existing Head Office + 3 fictional stores
        $headOffice = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::firstOrCreate(
                ['code' => 'HO-01'],
                [
                    'type' => Store::TYPE_HEAD_OFFICE,
                    'name' => 'Head Office',
                    'brand' => 'PT Toys City',
                    'city' => 'Bekasi',
                    'address' => 'Ruko Giant Blok B8–B9, Jl. Raya Jatiwaringin, Jaticempaka, Kec. Pondok Gede, Kota Bekasi, Jawa Barat 17411',
                    'is_active' => true,
                ]
            );

        $storeDefs = [
            [
                'code' => 'TC-SNT',
                'name' => 'Toys City Mall Sentosa',
                'city' => 'Bekasi',
                'address' => 'Mall Sentosa Lt. 2 Unit 14, Jl. Ahmad Yani No. 10, Bekasi',
            ],
            [
                'code' => 'TC-HRP',
                'name' => 'Toys City Plaza Harapan',
                'city' => 'Jakarta Timur',
                'address' => 'Plaza Harapan Lt. 1 Unit 08, Jl. Raya Kalimalang No. 22, Jakarta Timur',
            ],
            [
                'code' => 'TC-GLN',
                'name' => 'Toys City Galeri Nusantara',
                'city' => 'Depok',
                'address' => 'Galeri Nusantara Lt. 2 Unit 05, Jl. Margonda Raya No. 88, Depok',
            ],
        ];

        $stores = [];
        foreach ($storeDefs as $def) {
            $stores[$def['code']] = Store::firstOrCreate(
                ['code' => $def['code']],
                [
                    'type' => Store::TYPE_STORE,
                    'name' => $def['name'],
                    'brand' => 'Toys City',
                    'city' => $def['city'],
                    'address' => $def['address'],
                    'is_active' => true,
                ]
            );
        }

        // 2. ~32 Fictional Employees (@tchris.test)
        $staffSpecs = [
            // Head Office (2)
            ['email' => 'hr.demo@tchris.test', 'name' => 'Rina Kartika', 'role' => 'hr', 'store' => 'HO', 'title' => 'HR Officer', 'type' => 'full_time', 'start' => '2024-02-01', 'salary' => 8500000, 'gender' => 'female'],
            ['email' => 'finance.demo@tchris.test', 'name' => 'Darmawan Putra', 'role' => 'finance', 'store' => 'HO', 'title' => 'Finance Specialist', 'type' => 'full_time', 'start' => '2024-05-15', 'salary' => 8800000, 'gender' => 'male'],

            // Toys City Mall Sentosa (10 active)
            ['email' => 'kt.sentosa@tchris.test', 'name' => 'Hendra Wijaya', 'role' => 'manager', 'store' => 'TC-SNT', 'title' => 'Kepala Toko', 'type' => 'full_time', 'start' => '2023-03-01', 'salary' => 9200000, 'gender' => 'male', 'is_head' => true],
            ['email' => 'spv.sentosa@tchris.test', 'name' => 'Lestari Wulandari', 'role' => 'manager', 'store' => 'TC-SNT', 'title' => 'Supervisor', 'type' => 'full_time', 'start' => '2024-07-01', 'salary' => 7400000, 'gender' => 'female'],
            ['email' => 'kk.sentosa@tchris.test', 'name' => 'Nadia Permata', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Kepala Kasir', 'type' => 'full_time', 'start' => '2024-01-10', 'salary' => 6200000, 'gender' => 'female'],
            ['email' => 'kasir1.sentosa@tchris.test', 'name' => 'Bagus Pratama', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Kasir', 'type' => 'full_time', 'start' => '2025-02-01', 'salary' => 5400000, 'gender' => 'male'],
            ['email' => 'kasir2.sentosa@tchris.test', 'name' => 'Putri Rahmawati', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Kasir', 'type' => 'contract', 'start' => '2026-04-01', 'salary' => 5200000, 'gender' => 'female'],
            ['email' => 'kasir3.sentosa@tchris.test', 'name' => 'Fajar Nugroho', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Kasir', 'type' => 'contract', 'start' => '2026-06-15', 'salary' => 5200000, 'gender' => 'male'],
            ['email' => 'gudang.sentosa@tchris.test', 'name' => 'Slamet Riyadi', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Staff Gudang', 'type' => 'full_time', 'start' => '2024-09-01', 'salary' => 5600000, 'gender' => 'male'],
            ['email' => 'vendor1.sentosa@tchris.test', 'name' => 'Siti Aminah', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Sales Counter (Vendor)', 'type' => 'vendor', 'vendor' => 'PT Mainan Edukasi Nusantara', 'start' => '2024-10-01', 'salary' => 0, 'gender' => 'female'],
            ['email' => 'vendor2.sentosa@tchris.test', 'name' => 'Rizky Ramadhan', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Sales Counter (Vendor)', 'type' => 'vendor', 'vendor' => 'CV Kreatif Anak Bangsa', 'start' => '2026-05-01', 'salary' => 0, 'gender' => 'male'],

            // Toys City Plaza Harapan (9 active)
            ['email' => 'kt.harapan@tchris.test', 'name' => 'Bambang Suryanto', 'role' => 'manager', 'store' => 'TC-HRP', 'title' => 'Kepala Toko', 'type' => 'full_time', 'start' => '2023-06-01', 'salary' => 9000000, 'gender' => 'male', 'is_head' => true],
            ['email' => 'spv.harapan@tchris.test', 'name' => 'Dewi Anggraini', 'role' => 'manager', 'store' => 'TC-HRP', 'title' => 'Supervisor', 'type' => 'full_time', 'start' => '2024-08-10', 'salary' => 7200000, 'gender' => 'female'],
            ['email' => 'kk.harapan@tchris.test', 'name' => 'Ayu Safitri', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Kepala Kasir', 'type' => 'full_time', 'start' => '2024-04-01', 'salary' => 6100000, 'gender' => 'female'],
            ['email' => 'kasir1.harapan@tchris.test', 'name' => 'Dimas Saputra', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Kasir', 'type' => 'full_time', 'start' => '2025-01-15', 'salary' => 5400000, 'gender' => 'male'],
            ['email' => 'kasir2.harapan@tchris.test', 'name' => 'Melati Kusuma', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Kasir', 'type' => 'contract', 'start' => '2026-03-01', 'salary' => 5200000, 'gender' => 'female'],
            ['email' => 'gudang.harapan@tchris.test', 'name' => 'Eko Prasetyo', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Staff Gudang', 'type' => 'full_time', 'start' => '2024-11-01', 'salary' => 5500000, 'gender' => 'male'],
            ['email' => 'vendor1.harapan@tchris.test', 'name' => 'Tania Maharani', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Sales Counter (Vendor)', 'type' => 'vendor', 'vendor' => 'PT Bintang Ceria Toys', 'start' => '2025-03-01', 'salary' => 0, 'gender' => 'female'],
            ['email' => 'vendor2.harapan@tchris.test', 'name' => 'Ilham Hidayat', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Sales Counter (Vendor)', 'type' => 'vendor', 'vendor' => 'PT Mainan Edukasi Nusantara', 'start' => '2026-07-01', 'salary' => 0, 'gender' => 'male'],

            // Toys City Galeri Nusantara (9 active)
            ['email' => 'kt.nusantara@tchris.test', 'name' => 'Agus Setiawan', 'role' => 'manager', 'store' => 'TC-GLN', 'title' => 'Kepala Toko', 'type' => 'full_time', 'start' => '2023-09-01', 'salary' => 9100000, 'gender' => 'male', 'is_head' => true],
            ['email' => 'spv.nusantara@tchris.test', 'name' => 'Ratna Sari', 'role' => 'manager', 'store' => 'TC-GLN', 'title' => 'Supervisor', 'type' => 'full_time', 'start' => '2024-10-01', 'salary' => 7300000, 'gender' => 'female'],
            ['email' => 'kk.nusantara@tchris.test', 'name' => 'Intan Puspita', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Kepala Kasir', 'type' => 'full_time', 'start' => '2024-03-15', 'salary' => 6100000, 'gender' => 'female'],
            ['email' => 'kasir1.nusantara@tchris.test', 'name' => 'Arif Budiman', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Kasir', 'type' => 'full_time', 'start' => '2025-04-01', 'salary' => 5400000, 'gender' => 'male'],
            ['email' => 'kasir2.nusantara@tchris.test', 'name' => 'Wulan Oktaviani', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Kasir', 'type' => 'contract', 'start' => '2026-05-10', 'salary' => 5200000, 'gender' => 'female'],
            ['email' => 'kasir3.nusantara@tchris.test', 'name' => 'Yusuf Kurniawan', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Kasir', 'type' => 'full_time', 'start' => '2024-12-01', 'salary' => 5400000, 'gender' => 'male'],
            ['email' => 'gudang.nusantara@tchris.test', 'name' => 'Wahyu Santoso', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Staff Gudang', 'type' => 'full_time', 'start' => '2025-06-01', 'salary' => 5500000, 'gender' => 'male'],
            ['email' => 'vendor1.nusantara@tchris.test', 'name' => 'Novi Andriani', 'role' => 'employee', 'store' => 'TC-GLN', 'title' => 'Sales Counter (Vendor)', 'type' => 'vendor', 'vendor' => 'CV Kreatif Anak Bangsa', 'start' => '2024-06-01', 'salary' => 0, 'gender' => 'female'],

            // 2 Resigned Internal Employees (for Paklaring testing)
            ['email' => 'resign1.demo@tchris.test', 'name' => 'Galih Prakoso', 'role' => 'employee', 'store' => 'TC-SNT', 'title' => 'Kasir', 'type' => 'full_time', 'start' => '2023-08-01', 'end' => '2026-11-30', 'status' => JobStatus::RESIGNED->value, 'salary' => 5500000, 'gender' => 'male'],
            ['email' => 'resign2.demo@tchris.test', 'name' => 'Maya Puspitasari', 'role' => 'employee', 'store' => 'TC-HRP', 'title' => 'Kepala Kasir', 'type' => 'full_time', 'start' => '2023-04-15', 'end' => '2026-12-05', 'status' => JobStatus::RESIGNED->value, 'salary' => 6300000, 'gender' => 'female'],
        ];

        $profilesByEmail = [];
        $accountsByRole = [];

        foreach ($staffSpecs as $idx => $spec) {
            $seq = $idx + 1;
            $status = $spec['status'] ?? JobStatus::ACTIVE->value;
            $isActiveUser = $status === JobStatus::ACTIVE->value;
            $store = $spec['store'] === 'HO' ? $headOffice : $stores[$spec['store']];

            $user = User::withTrashed()->where('email', $spec['email'])->first();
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

            if (! JobInformation::where('employee_id', $profile->id)->exists()) {
                JobInformation::create([
                    'employee_id' => $profile->id,
                    'store_id' => $store->id,
                    'job_title' => $spec['title'],
                    'years_experience' => $seq % 5 + 1,
                    'status' => $status,
                    'employment_type' => $spec['type'],
                    'vendor_name' => $spec['vendor'] ?? null,
                    'work_location' => $spec['store'] === 'HO' ? 'office' : 'store',
                    'start_date' => $spec['start'],
                    'end_date' => $spec['end'] ?? null,
                    'monthly_salary' => $spec['salary'],
                    'skill_level' => 'mid',
                ]);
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
                    'level' => $spec['store'] === 'HO' ? 's1' : 'sma_smk',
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
        }

        // 3. Leave Requests (approved, pending incl. manager waiting HR, rejected)
        $hrProfile = $profilesByEmail['hr.demo@tchris.test'];
        $ktSentosa = $profilesByEmail['kt.sentosa@tchris.test'];

        $leaveSpecs = [
            // Approved annual leave (reduces balance)
            ['email' => 'kk.sentosa@tchris.test', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-10-20', 'end' => '2026-10-21', 'days' => 2, 'status' => 'approved', 'approver' => $ktSentosa->id, 'reason' => 'Acara keluarga di luar kota'],
            // Approved sick leave
            ['email' => 'kasir1.sentosa@tchris.test', 'type' => LeaveType::SICK_LEAVE->value, 'start' => '2026-11-05', 'end' => '2026-11-06', 'days' => 2, 'status' => 'approved', 'approver' => $ktSentosa->id, 'reason' => 'Demam dan istirahat dokter'],
            // Approved personal leave
            ['email' => 'gudang.harapan@tchris.test', 'type' => LeaveType::PERSONAL_LEAVE->value, 'start' => '2026-11-12', 'end' => '2026-11-12', 'days' => 1, 'status' => 'approved', 'approver' => $hrProfile->id, 'reason' => 'Pengurusan dokumen kependudukan'],
            // Pending manager leave waiting HR
            ['email' => 'kt.sentosa@tchris.test', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-22', 'end' => '2026-12-24', 'days' => 3, 'status' => 'pending', 'approver' => null, 'reason' => 'Cuti tahunan akhir tahun'],
            // Pending staff leave
            ['email' => 'kasir1.harapan@tchris.test', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-28', 'end' => '2026-12-29', 'days' => 2, 'status' => 'pending', 'approver' => null, 'reason' => 'Keperluan keluarga'],
            // Rejected leave
            ['email' => 'kasir1.nusantara@tchris.test', 'type' => LeaveType::ANNUAL_LEAVE->value, 'start' => '2026-12-19', 'end' => '2026-12-20', 'days' => 2, 'status' => 'rejected', 'approver' => $hrProfile->id, 'reason' => 'Jadwal peak season toko padat'],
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
            if ($ls['status'] === 'approved') {
                foreach (CarbonPeriod::create($ls['start'], $ls['end']) as $d) {
                    $approvedLeaveDates[$emp->id][$d->toDateString()] = true;
                }
            }
        }

        // 4. Attendances: 2026-10-16 .. 2026-12-15
        $period = CarbonPeriod::create('2026-10-16', '2026-12-15');
        $empIndex = 0;
        foreach ($profilesByEmail as $email => $emp) {
            $empIndex++;
            $job = $emp->jobInformation;
            $isHo = $job->store?->type === Store::TYPE_HEAD_OFFICE;
            $endDate = $job->end_date ? Carbon::parse($job->end_date) : null;
            $restDayOfWeek = $empIndex % 7; // Rotating weekly day off for store staff (6 workdays/week)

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

                // Deterministic variation: ~3% alfa (skip record), ~3% forgot check-out
                $hash = ($empIndex * 31 + $day->dayOfYear) % 37;
                if ($hash === 0) {
                    continue; // Alfa (no attendance record)
                }

                $checkInHour = 8 + ($hash % 3); // 08:xx - 10:xx (shift system, always 'present')
                $checkInMin = ($hash * 7) % 55;
                $checkIn = $day->copy()->setTime($checkInHour, $checkInMin, 0);
                $forgotCheckout = ($hash === 1 && $day->lt(Carbon::parse('2026-12-15')));
                $checkOut = $forgotCheckout ? null : $checkIn->copy()->addHours(8)->addMinutes(30);

                $rows[] = [
                    'employee_id' => $emp->id,
                    'date' => $dateStr,
                    'check_in' => $checkIn->toDateTimeString(),
                    'check_out' => $checkOut?->toDateTimeString(),
                    'status' => 'present',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($rows)) {
                DB::table('attendances')->insert($rows);
            }
        }

        // 5. Profile Change Requests (3 pending, 1 approved, 1 rejected)
        $pcrSpecs = [
            [
                'email' => 'kasir1.sentosa@tchris.test',
                'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Pembaruan status pernikahan sesuai KK terbaru',
                'changes' => [['field' => 'marital_status', 'label' => 'Marital Status', 'old_value' => 'single', 'new_value' => 'married', 'is_sensitive' => false]],
                'payload' => ['marital_status' => 'married'],
            ],
            [
                'email' => 'kk.harapan@tchris.test',
                'section' => ProfileChangeRequest::SECTION_BANK_INFORMATION,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Penggantian nomor rekening BCA baru',
                'changes' => [['field' => 'account_number', 'label' => 'Account Number', 'old_value' => '******0014', 'new_value' => '******9014', 'is_sensitive' => true]],
                'payload' => ['bank_name' => 'bca', 'account_number' => '0009999014', 'account_holder_name' => 'Ayu Safitri'],
            ],
            [
                'email' => 'gudang.nusantara@tchris.test',
                'section' => ProfileChangeRequest::SECTION_TAX_BPJS,
                'status' => ProfileChangeRequest::STATUS_PENDING,
                'note' => 'Penambahan nomor BPJS Kesehatan',
                'changes' => [['field' => 'bpjs_health_number', 'label' => 'BPJS Health Number', 'old_value' => null, 'new_value' => '*********0026', 'is_sensitive' => true]],
                'payload' => ['bpjs_health_number' => '0009999990026'],
            ],
            [
                'email' => 'spv.sentosa@tchris.test',
                'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
                'status' => ProfileChangeRequest::STATUS_APPROVED,
                'note' => 'Pembaruan jumlah tanggungan',
                'review_note' => 'Sesuai kartu keluarga',
                'changes' => [['field' => 'number_of_dependents', 'label' => 'Number of Dependents', 'old_value' => 0, 'new_value' => 1, 'is_sensitive' => false]],
                'payload' => ['number_of_dependents' => 1],
            ],
            [
                'email' => 'kasir2.harapan@tchris.test',
                'section' => ProfileChangeRequest::SECTION_BANK_INFORMATION,
                'status' => ProfileChangeRequest::STATUS_REJECTED,
                'note' => 'Perubahan nama pemilik rekening',
                'review_note' => 'Nama pemilik rekening harus sesuai KTP karyawan',
                'changes' => [['field' => 'account_holder_name', 'label' => 'Account Holder Name', 'old_value' => 'Melati Kusuma', 'new_value' => 'Keluarga Melati', 'is_sensitive' => false]],
                'payload' => ['account_holder_name' => 'Keluarga Melati'],
            ],
        ];

        $hrUserId = $profilesByEmail['hr.demo@tchris.test']->user_id;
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

        // 6. Payrolls: Oct 16–Nov 15 (paid) & Nov 16–Dec 15 (draft), internal employees only (no vendors)
        $payrollSpecs = [
            ['salary_month' => '2026-11-01', 'start' => '2026-10-16', 'end' => '2026-11-15', 'status' => 'paid', 'pay_date' => '2026-11-25'],
            ['salary_month' => '2026-12-01', 'start' => '2026-11-16', 'end' => '2026-12-15', 'status' => 'draft', 'pay_date' => null],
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
                    continue; // Vendors are excluded from payroll
                }
                if ($pSpec['status'] === 'draft' && $job->status !== JobStatus::ACTIVE->value) {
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

        // 7. Projects: 3 store projects (incl. Pameran Mainan Akhir Tahun) + 1 Head Office cross-location project
        $projectSpecs = [
            [
                'store' => $stores['TC-SNT'],
                'name' => 'Pameran Mainan Akhir Tahun',
                'type' => 'event_exhibition',
                'venue' => 'Atrium Utama Mall Sentosa',
                'start' => '2026-12-18',
                'end' => '2026-12-31',
                'pic' => 'kt.sentosa@tchris.test',
                'members' => ['spv.sentosa@tchris.test', 'kasir1.sentosa@tchris.test', 'vendor1.sentosa@tchris.test'],
            ],
            [
                'store' => $stores['TC-HRP'],
                'name' => 'Renovasi Area Display Plaza Harapan',
                'type' => 'store_renovation',
                'venue' => 'Plaza Harapan Lt. 1',
                'start' => '2026-12-10',
                'end' => '2026-12-20',
                'pic' => 'kt.harapan@tchris.test',
                'members' => ['spv.harapan@tchris.test', 'gudang.harapan@tchris.test'],
            ],
            [
                'store' => $stores['TC-GLN'],
                'name' => 'Promo Liburan Sekolah Galeri Nusantara',
                'type' => 'promo_campaign',
                'venue' => 'Toys City Galeri Nusantara',
                'start' => '2026-12-14',
                'end' => '2026-12-28',
                'pic' => 'kt.nusantara@tchris.test',
                'members' => ['kk.nusantara@tchris.test', 'kasir1.nusantara@tchris.test', 'vendor1.nusantara@tchris.test'],
            ],
            [
                'store' => $headOffice,
                'name' => 'Kickoff Program Retail Nasional 2027',
                'type' => 'event_exhibition',
                'venue' => 'Head Office Bekasi',
                'start' => '2026-12-21',
                'end' => '2026-12-23',
                'pic' => 'hr.demo@tchris.test',
                'members' => ['finance.demo@tchris.test', 'kt.sentosa@tchris.test', 'kt.harapan@tchris.test', 'kt.nusantara@tchris.test', 'vendor1.sentosa@tchris.test'],
            ],
        ];

        foreach ($projectSpecs as $pr) {
            $pic = $profilesByEmail[$pr['pic']];
            $project = Project::where('name', $pr['name'])->where('store_id', $pr['store']->id)->first();
            if (! $project) {
                $project = Project::create([
                    'store_id' => $pr['store']->id,
                    'name' => $pr['name'],
                    'type' => $pr['type'],
                    'venue' => $pr['venue'],
                    'priority' => 'medium',
                    'status' => 'planned',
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

        // Summary table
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
        $this->info('Daftar akun dummy (@tchris.test) per role:');
        foreach ($accountsByRole as $role => $emails) {
            $this->line("  [{$role}] (" . count($emails) . '): ' . implode(', ', $emails));
        }

        return self::SUCCESS;
    }
}
