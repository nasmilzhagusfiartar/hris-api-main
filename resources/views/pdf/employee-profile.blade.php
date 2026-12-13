@extends('pdf.layouts.report')

@section('content')
@php
    $user = $employee->user;
    $jobStatusRaw = $job?->status instanceof \BackedEnum ? $job->status->value : (string) ($job?->status ?? 'active');
    $jobStatusLabel = match (strtolower($jobStatusRaw)) {
        'active' => 'Aktif',
        'on_leave' => 'Cuti',
        'resigned' => 'Resign',
        'inactive' => 'Nonaktif',
        'terminated' => 'Diberhentikan',
        default => ucfirst($jobStatusRaw),
    };
    $empTypeRaw = $job?->employment_type instanceof \BackedEnum ? $job->employment_type->value : (string) ($job?->employment_type ?? '');
    $empTypeLabel = match (strtolower($empTypeRaw)) {
        'full_time' => 'Full Time',
        'part_time' => 'Part Time',
        'contract' => 'Kontrak',
        'intern', 'internship' => 'Magang',
        'vendor' => 'Vendor',
        default => $empTypeRaw ? ucwords(str_replace(['_', '-'], ' ', $empTypeRaw)) : '—',
    };
    $genderRaw = $employee->gender instanceof \BackedEnum ? $employee->gender->value : (string) ($employee->gender ?? '');
    $genderLabel = match (strtolower($genderRaw)) {
        'male' => 'Laki-laki',
        'female' => 'Perempuan',
        default => $genderRaw ?: '—',
    };
    $fmtDate = fn ($d) => $d ? \App\Helpers\IndonesianDateHelper::formatDate($d) : '—';
@endphp

<!-- Identitas Utama -->
<table class="data neutral-head">
    <tbody>
        <tr>
            <td style="width: 72px; text-align: center; vertical-align: middle;">
                @if(!empty($photoDataUri))
                    <img src="{{ $photoDataUri }}" alt="{{ $user?->name }}" style="width: 56px; height: 56px; border-radius: 50%; object-fit: cover;">
                @else
                    <div style="width: 56px; height: 56px; line-height: 56px; border-radius: 50%; background: #B91C1C; color: #FFFFFF; font-size: 16px; font-weight: bold; margin: 0 auto;">
                        {{ strtoupper(mb_substr($user?->name ?? 'K', 0, 1)) }}
                    </div>
                @endif
            </td>
            <td>
                <div style="font-size: 12px; font-weight: bold; color: #111827;">{{ $user?->name ?? '—' }}</div>
                <div style="font-size: 8.5px; color: #4B5563; margin-top: 2px;">
                    Kode: <strong>{{ $employee->code ?? '—' }}</strong> &bull;
                    Jabatan: <strong>{{ $job?->job_title ?? '—' }}</strong> &bull;
                    Status: <strong>{{ $jobStatusLabel }}</strong>
                </div>
                <div style="font-size: 8px; color: #6B7280; margin-top: 2px;">
                    Email: {{ $user?->email ?? '—' }} &bull;
                    Lokasi: {{ $job?->store?->name ?? 'Head Office' }}
                </div>
            </td>
        </tr>
    </tbody>
</table>

<div class="section-title">Data Pribadi</div>
<table class="data neutral-head">
    <tbody>
        <tr>
            <td class="font-bold" style="width: 22%;">No. Identitas (NIK)</td>
            <td style="width: 28%;">{{ $identityDisplay ?? '—' }}</td>
            <td class="font-bold" style="width: 22%;">Jenis Kelamin</td>
            <td style="width: 28%;">{{ $genderLabel }}</td>
        </tr>
        <tr>
            <td class="font-bold">Tempat, Tanggal Lahir</td>
            <td>{{ ($employee->place_of_birth ?: '—') . ', ' . $fmtDate($employee->date_of_birth) }}</td>
            <td class="font-bold">No. Telepon</td>
            <td>{{ $employee->phone ?: '—' }}</td>
        </tr>
        <tr>
            <td class="font-bold">Alamat</td>
            <td colspan="3">{{ trim(implode(', ', array_filter([$employee->address, $employee->city, $employee->postal_code]))) ?: '—' }}</td>
        </tr>
        @if(!empty($canViewReligionBlood))
        <tr>
            <td class="font-bold">Agama</td>
            <td>{{ $employee->religion ?: '—' }}</td>
            <td class="font-bold">Golongan Darah</td>
            <td>{{ $employee->blood_type ?: '—' }}</td>
        </tr>
        @endif
        <tr>
            <td class="font-bold">Hobi</td>
            <td colspan="3">{{ $employee->hobby ?: '—' }}</td>
        </tr>
    </tbody>
</table>

<div class="section-title">Informasi Kepegawaian</div>
<table class="data neutral-head">
    <tbody>
        <tr>
            <td class="font-bold" style="width: 22%;">Lokasi Penempatan</td>
            <td style="width: 28%;">{{ $job?->store?->name ?? 'Head Office' }}</td>
            <td class="font-bold" style="width: 22%;">Department</td>
            <td style="width: 28%;">{{ $job?->departmentModel?->name ?: '—' }}</td>
        </tr>
        <tr>
            <td class="font-bold">Jabatan</td>
            <td>{{ $job?->job_title ?: '—' }}</td>
            <td class="font-bold">Jenis Karyawan</td>
            <td>{{ $empTypeLabel }}</td>
        </tr>
        <tr>
            <td class="font-bold">Tanggal Masuk</td>
            <td>{{ $fmtDate($job?->start_date) }}</td>
            <td class="font-bold">Masa Kerja</td>
            <td>{{ $tenure ?: '—' }}</td>
        </tr>
        @if(!empty($activeTeamNames))
        <tr>
            <td class="font-bold">Tim</td>
            <td colspan="3">{{ implode(', ', $activeTeamNames) }}</td>
        </tr>
        @endif
        @if(!empty($includeSalary))
        <tr>
            <td class="font-bold">Gaji Pokok Bulanan</td>
            <td colspan="3" class="font-bold">Rp {{ number_format((float) ($job?->monthly_salary ?? 0), 0, ',', '.') }}</td>
        </tr>
        @endif
    </tbody>
</table>

<div class="section-title">Pajak, BPJS &amp; Rekening Bank</div>
<table class="data neutral-head">
    <tbody>
        <tr>
            <td class="font-bold" style="width: 22%;">NPWP</td>
            <td style="width: 28%;">{{ $npwpDisplay ?? '—' }}</td>
            <td class="font-bold" style="width: 22%;">Nama Bank</td>
            <td style="width: 28%;">{{ $employee->bankInformation?->bank_name ?: '—' }}</td>
        </tr>
        <tr>
            <td class="font-bold">BPJS Kesehatan</td>
            <td>{{ $bpjsHealthDisplay ?? '—' }}</td>
            <td class="font-bold">No. Rekening</td>
            <td>{{ $bankAccountDisplay ?? '—' }}</td>
        </tr>
        <tr>
            <td class="font-bold">BPJS Ketenagakerjaan</td>
            <td>{{ $bpjsEmploymentDisplay ?? '—' }}</td>
            <td class="font-bold">Atas Nama</td>
            <td>{{ $employee->bankInformation?->account_holder_name ?: '—' }}</td>
        </tr>
    </tbody>
</table>

@if($employee->educations && $employee->educations->isNotEmpty())
<div class="section-title">Riwayat Pendidikan</div>
<table class="data neutral-head">
    <thead>
        <tr>
            <th>Jenjang</th>
            <th>Institusi</th>
            <th>Jurusan</th>
            <th class="text-center">Tahun Lulus</th>
        </tr>
    </thead>
    <tbody>
        @foreach($employee->educations as $edu)
            <tr>
                <td>{{ $edu->level ?: '—' }}</td>
                <td>{{ $edu->institution ?: '—' }}</td>
                <td>{{ $edu->major ?: '—' }}</td>
                <td class="text-center">{{ $edu->graduation_year ?: '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

@if($employee->workExperiences && $employee->workExperiences->isNotEmpty())
<div class="section-title">Pengalaman Kerja</div>
<table class="data neutral-head">
    <thead>
        <tr>
            <th>Perusahaan</th>
            <th>Jabatan</th>
            <th class="text-center">Periode</th>
        </tr>
    </thead>
    <tbody>
        @foreach($employee->workExperiences as $exp)
            <tr>
                <td>{{ $exp->company_name ?: '—' }}</td>
                <td>{{ $exp->position ?: '—' }}</td>
                <td class="text-center">{{ ($exp->start_date ? $fmtDate($exp->start_date) : '—') . ' – ' . ($exp->end_date ? $fmtDate($exp->end_date) : 'Sekarang') }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

@if($employee->certifications && $employee->certifications->isNotEmpty())
<div class="section-title">Sertifikasi</div>
<table class="data neutral-head">
    <thead>
        <tr>
            <th>Nama Sertifikasi</th>
            <th>Penerbit</th>
            <th class="text-center">Tahun</th>
        </tr>
    </thead>
    <tbody>
        @foreach($employee->certifications as $cert)
            <tr>
                <td>{{ $cert->name ?: '—' }}</td>
                <td>{{ $cert->issuer ?: '—' }}</td>
                <td class="text-center">{{ $cert->issue_date ? \Carbon\Carbon::parse($cert->issue_date)->format('Y') : '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

@if($employee->emergencyContacts && $employee->emergencyContacts->isNotEmpty())
<div class="section-title">Kontak Darurat</div>
<table class="data neutral-head">
    <thead>
        <tr>
            <th>Nama</th>
            <th>Hubungan</th>
            <th>No. Telepon</th>
        </tr>
    </thead>
    <tbody>
        @foreach($employee->emergencyContacts as $ec)
            <tr>
                <td>{{ $ec->full_name ?: '—' }}</td>
                <td>{{ $ec->relationship ?: '—' }}</td>
                <td>{{ $ec->phone ?: '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

<div class="footnote">
    Dokumen profil karyawan ini bersifat rahasia. Data sensitif (NIK, NPWP, BPJS, Nomor Rekening) disamarkan secara default kecuali dibuka oleh pihak berwenang.
</div>
@endsection
