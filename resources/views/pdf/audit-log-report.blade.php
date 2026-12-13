@extends('pdf.layouts.report')

@section('content')
<table class="kpi-table">
    <tr>
        <td class="kpi-card">
            <div class="kpi-label">Total Aktivitas</div>
            <div class="kpi-value">{{ number_format((int) ($summary['total_events'] ?? 0)) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-label">Login Berhasil</div>
            <div class="kpi-value">{{ number_format((int) ($summary['login_success'] ?? 0)) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-label">Login Gagal</div>
            <div class="kpi-value {{ ((int) ($summary['login_failed'] ?? 0)) > 0 ? 'accent' : '' }}">{{ number_format((int) ($summary['login_failed'] ?? 0)) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-label">Aktivitas MFA</div>
            <div class="kpi-value">{{ number_format((int) ($summary['mfa_events'] ?? 0)) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-label">Aksi Sensitif</div>
            <div class="kpi-value {{ ((int) ($summary['sensitive_events'] ?? 0)) > 0 ? 'accent' : '' }}">{{ number_format((int) ($summary['sensitive_events'] ?? 0)) }}</div>
        </td>
    </tr>
</table>

<div class="section-title">Rincian Audit Log</div>
<table class="data">
    <thead>
        <tr>
            <th class="text-center" style="width: 4%;">No</th>
            <th style="width: 13%;">Waktu (WIB)</th>
            <th style="width: 16%;">Pengguna</th>
            <th style="width: 11%;">Peran</th>
            <th style="width: 14%;">Aktivitas</th>
            <th style="width: 10%;">Modul</th>
            <th style="width: 18%;">Deskripsi</th>
            <th style="width: 14%;">IP &amp; Perangkat</th>
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $idx => $row)
            @php
                $device = $row['device'] ?? [];
                $deviceStr = trim(($device['browser_label'] ?? 'Unknown') . ' / ' . ($device['os_label'] ?? 'Unknown'));
            @endphp
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td>{{ $row['accessed_at_formatted'] ?? '—' }}</td>
                <td>
                    <strong>{{ $row['user']['name'] ?? 'Tamu' }}</strong>
                    @if(!empty($row['user']['email']))
                        <div style="font-size: 7px; color: #6B7280;">{{ $row['user']['email'] }}</div>
                    @endif
                </td>
                <td>{{ $row['user']['role'] ?? 'Tamu' }}</td>
                <td class="font-bold">{{ $row['activity']['label'] ?? '—' }}</td>
                <td>{{ $row['activity']['module'] ?? '—' }}</td>
                <td>{{ $row['activity']['description'] ?? '—' }}</td>
                <td>
                    <div>{{ $row['ip_address'] ?? '—' }}</div>
                    <div style="font-size: 7px; color: #6B7280;">{{ $deviceStr }}</div>
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="8" class="empty-msg">Tidak ada data audit log untuk periode dan filter yang dipilih.</td>
            </tr>
        @endforelse
    </tbody>
</table>

<div class="footnote">
    Laporan ini dihasilkan secara otomatis dari sistem pencatatan keamanan TC HRIS dan bersifat rahasia.
</div>
@endsection
