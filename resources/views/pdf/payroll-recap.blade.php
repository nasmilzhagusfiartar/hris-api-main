@extends('pdf.layouts.report')

@section('content')
@php
    $summary = $report['summary'] ?? [];
    $activePeriod = $report['active_period'] ?? [];
    $employees = $report['employees'] ?? [];
    $byLocation = $report['by_location'] ?? [];
    $byDepartment = $report['by_department'] ?? [];
    $fmtRp = static fn ($val) => 'Rp ' . number_format((float) $val, 0, ',', '.');
    $statusRaw = strtolower((string) ($activePeriod['status'] ?? ''));
    $statusLabel = match ($statusRaw) {
        'paid' => 'Dibayar',
        'processing' => 'Diproses',
        'pending', 'draft' => 'Draft',
        default => empty($employees) ? 'Belum Dibuat' : ucfirst($statusRaw),
    };
@endphp

<!-- Ringkasan Payroll (tanpa Rata-rata Gaji Bersih) -->
<table class="summary-grid">
    <tr>
        <td style="width: 16%;">
            <div class="summary-label">Jumlah Karyawan</div>
            <div class="summary-value">{{ (int) ($summary['total_employees_paid'] ?? 0) }} orang</div>
        </td>
        <td style="width: 23%;">
            <div class="summary-label">Total Gaji Pokok</div>
            <div class="summary-value">{{ $fmtRp($summary['total_base_salary'] ?? 0) }}</div>
        </td>
        <td style="width: 21%;">
            <div class="summary-label">Total Potongan</div>
            <div class="summary-value text-danger">{{ $fmtRp($summary['total_deductions'] ?? 0) }}</div>
        </td>
        <td style="width: 24%;">
            <div class="summary-label">Total Gaji Bersih</div>
            <div class="summary-value text-success">{{ $fmtRp($summary['total_net_salary'] ?? 0) }}</div>
        </td>
        <td style="width: 16%;">
            <div class="summary-label">Status</div>
            <div class="summary-value">{{ $statusLabel }}</div>
        </td>
    </tr>
</table>

@if(empty($employees))
    <div class="empty-box">
        Belum ada data payroll untuk periode ini (payroll belum dibuat atau belum diproses).
    </div>
@else
    <!-- Rincian Gaji per Karyawan -->
    <div class="section-title">Rincian Gaji per Karyawan</div>
    <table class="data">
        <thead>
            <tr>
                <th class="text-center" style="width: 24px;">No</th>
                <th style="width: 66px;">Kode</th>
                <th>Nama</th>
                <th>Lokasi</th>
                <th>Department</th>
                <th>Jabatan</th>
                <th class="text-right">Gaji Pokok</th>
                <th class="text-center" style="width: 44px;">Hari Kerja</th>
                <th class="text-center" style="width: 34px;">Hadir</th>
                <th class="text-center" style="width: 30px;">Alfa</th>
                <th class="text-right">Potongan</th>
                <th class="text-right">Gaji Bersih</th>
                <th class="text-center" style="width: 52px;">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($employees as $idx => $emp)
                @php
                    $empSt = strtolower((string) ($emp['status'] ?? 'pending'));
                    $empStLabel = match ($empSt) {
                        'paid' => 'Dibayar',
                        'processing' => 'Diproses',
                        default => 'Draft',
                    };
                    $accSt = $emp['employee_account_status'] ?? 'active';
                    $accBadge = $accSt === 'deleted' ? ' (Dihapus)' : ($accSt === 'inactive' ? ' (Nonaktif)' : '');
                @endphp
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>{{ $emp['code'] ?? '—' }}</td>
                    <td class="font-bold">{{ $emp['name'] ?? '—' }}@if($accBadge)<span class="text-muted" style="font-weight: normal; font-size: 7px;">{{ $accBadge }}</span>@endif</td>
                    <td>{{ $emp['location'] ?? '—' }}</td>
                    <td>{{ $emp['department'] ?: '—' }}</td>
                    <td>{{ $emp['job_title'] ?? '—' }}</td>
                    <td class="text-right">{{ $fmtRp($emp['base_salary'] ?? 0) }}</td>
                    <td class="text-center">{{ (int) ($emp['working_days'] ?? 0) }}</td>
                    <td class="text-center">{{ (int) ($emp['attended_days'] ?? 0) }}</td>
                    <td class="text-center">{{ (int) ($emp['absent_days'] ?? 0) }}</td>
                    <td class="text-right text-danger">{{ $fmtRp($emp['deductions'] ?? 0) }}</td>
                    <td class="text-right font-bold">{{ $fmtRp($emp['net_salary'] ?? 0) }}</td>
                    <td class="text-center">{{ $empStLabel }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <!-- Rekap per Lokasi -->
    @if(!empty($byLocation))
        <div class="section-title">Rekap per Lokasi</div>
        <table class="data neutral-head">
            <thead>
                <tr>
                    <th>Lokasi</th>
                    <th class="text-center">Jumlah Karyawan</th>
                    <th class="text-right">Total Gaji Pokok</th>
                    <th class="text-right">Total Potongan</th>
                    <th class="text-right">Total Gaji Bersih</th>
                </tr>
            </thead>
            <tbody>
                @foreach($byLocation as $loc)
                    <tr>
                        <td class="font-bold">{{ $loc['location'] ?? '—' }}</td>
                        <td class="text-center">{{ (int) ($loc['employees_count'] ?? 0) }}</td>
                        <td class="text-right">{{ $fmtRp($loc['total_base_salary'] ?? 0) }}</td>
                        <td class="text-right text-danger">{{ $fmtRp($loc['total_deductions'] ?? 0) }}</td>
                        <td class="text-right font-bold">{{ $fmtRp($loc['total_net_salary'] ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <!-- Rekap per Department -->
    @if(!empty($byDepartment))
        <div class="section-title">Rekap per Department</div>
        <table class="data neutral-head">
            <thead>
                <tr>
                    <th>Department</th>
                    <th class="text-center">Jumlah Karyawan</th>
                    <th class="text-right">Total Gaji Pokok</th>
                    <th class="text-right">Total Potongan</th>
                    <th class="text-right">Total Gaji Bersih</th>
                </tr>
            </thead>
            <tbody>
                @foreach($byDepartment as $dept)
                    <tr>
                        <td class="font-bold">{{ $dept['department'] ?: '—' }}</td>
                        <td class="text-center">{{ (int) ($dept['employees_count'] ?? 0) }}</td>
                        <td class="text-right">{{ $fmtRp($dept['total_base_salary'] ?? 0) }}</td>
                        <td class="text-right text-danger">{{ $fmtRp($dept['total_deductions'] ?? 0) }}</td>
                        <td class="text-right font-bold">{{ $fmtRp($dept['total_net_salary'] ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endif

<div class="footnote">
    Catatan: Karyawan vendor dikecualikan dari perhitungan payroll. Nomor rekening bank tidak ditampilkan demi menjaga kerahasiaan data finansial.
    Aturan Hari Kerja &amp; Alfa: Kantor/Head Office/Remote = Senin–Jumat tetap (Alfa per tanggal); Toko &amp; Event/Pameran (Shift 6 hari kerja/minggu, 1 hari libur bergilir) = Jatah Libur ceil(hari/7), Hari Kerja = hari - Jatah Libur, Alfa = maks(0, Hari Kerja - (Hadir + Cuti + Sakit + Izin)).
</div>
@endsection
