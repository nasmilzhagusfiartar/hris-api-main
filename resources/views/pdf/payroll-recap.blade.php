<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekap Gaji Karyawan</title>
    <style>
        @page {
            margin: 18mm 14mm 18mm 14mm;
        }
        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 9px;
            color: #1F2937;
            margin: 0;
            padding: 0;
        }
        .watermark {
            position: fixed;
            top: 42%;
            left: 20%;
            width: 60%;
            text-align: center;
            font-size: 56px;
            font-weight: bold;
            color: rgba(185, 28, 28, 0.08);
            transform: rotate(-30deg);
            z-index: -1;
            letter-spacing: 8px;
        }
        .header {
            border-bottom: 2px solid #0C51D9;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .company-name {
            font-size: 16px;
            font-weight: bold;
            color: #0C1C3C;
            margin: 0;
        }
        .report-title {
            font-size: 12px;
            font-weight: bold;
            color: #0C51D9;
            margin: 3px 0 0 0;
        }
        .meta-line {
            font-size: 8.5px;
            color: #4B5563;
            margin-top: 4px;
        }
        .summary-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        .summary-grid td {
            border: 1px solid #E5E7EB;
            background: #F9FAFB;
            padding: 6px 8px;
            width: 20%;
        }
        .summary-label {
            font-size: 7.5px;
            color: #6B7280;
            text-transform: uppercase;
        }
        .summary-value {
            font-size: 10.5px;
            font-weight: bold;
            color: #0C1C3C;
            margin-top: 2px;
        }
        h3 {
            font-size: 10px;
            color: #0C1C3C;
            margin: 12px 0 5px 0;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        table.data-table th {
            background: #0C51D9;
            color: #FFFFFF;
            font-weight: bold;
            text-align: left;
            padding: 5px 6px;
            border: 1px solid #0C51D9;
            font-size: 8px;
        }
        table.data-table td {
            padding: 4.5px 6px;
            border: 1px solid #E5E7EB;
            font-size: 8px;
        }
        table.data-table tr:nth-child(even) td {
            background: #F9FAFB;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .badge-paid {
            background: #DCFCE7;
            color: #166534;
            padding: 1px 5px;
            border-radius: 3px;
            font-weight: bold;
            font-size: 7.5px;
        }
        .badge-pending {
            background: #FEF3C7;
            color: #92400E;
            padding: 1px 5px;
            border-radius: 3px;
            font-weight: bold;
            font-size: 7.5px;
        }
        .footer {
            position: fixed;
            bottom: -10mm;
            left: 0;
            right: 0;
            font-size: 7.5px;
            color: #6B7280;
            border-top: 1px solid #E5E7EB;
            padding-top: 4px;
        }
        .page-number:after {
            content: "Page " counter(page) " of " counter(pages);
        }
    </style>
</head>
<body>
    <div class="watermark">CONFIDENTIAL</div>

    <div class="header">
        <p class="company-name">{{ $meta['company_name'] ?? 'PT Hero Intiputra' }}</p>
        <p class="report-title">REKAP GAJI KARYAWAN (READ-ONLY REPORT)</p>
        <p class="meta-line">
            Periode Payroll: <strong>{{ $report['active_period']['label'] ?? '-' }}</strong>
            @if(!empty($meta['filter_summary']))
                &nbsp;|&nbsp; Filter: {{ $meta['filter_summary'] }}
            @endif
        </p>
    </div>

    @php
        $summary = $report['summary'] ?? [];
        $fmtRp = fn ($val) => 'Rp ' . number_format((float) ($val ?? 0), 0, ',', '.');
    @endphp

    <table class="summary-grid">
        <tr>
            <td>
                <div class="summary-label">Karyawan Dibayar</div>
                <div class="summary-value">{{ (int) ($summary['total_employees_paid'] ?? 0) }} orang</div>
            </td>
            <td>
                <div class="summary-label">Total Gaji Pokok</div>
                <div class="summary-value">{{ $fmtRp($summary['total_base_salary'] ?? 0) }}</div>
            </td>
            <td>
                <div class="summary-label">Total Potongan</div>
                <div class="summary-value">{{ $fmtRp($summary['total_deductions'] ?? 0) }}</div>
            </td>
            <td>
                <div class="summary-label">Total Gaji Bersih</div>
                <div class="summary-value">{{ $fmtRp($summary['total_net_salary'] ?? 0) }}</div>
            </td>
            <td>
                <div class="summary-label">Rata-rata Gaji Bersih</div>
                <div class="summary-value">{{ $fmtRp($summary['average_net_salary'] ?? 0) }}</div>
            </td>
        </tr>
    </table>

    <h3>Detail Per Karyawan (Tanpa Karyawan Vendor &amp; Tanpa Nomor Rekening)</h3>
    <table class="data-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 24px;">No</th>
                <th>Kode</th>
                <th>Nama</th>
                <th>Lokasi</th>
                <th>Department</th>
                <th>Jabatan</th>
                <th class="text-right">Gaji Pokok</th>
                <th class="text-center">HK</th>
                <th class="text-center">Hadir</th>
                <th class="text-center">Absen</th>
                <th class="text-right">Potongan</th>
                <th class="text-right">Gaji Bersih</th>
                <th class="text-center">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['employees'] ?? [] as $idx => $emp)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>{{ $emp['code'] ?? '-' }}</td>
                    <td>{{ $emp['name'] ?? '-' }}</td>
                    <td>{{ $emp['location'] ?? '-' }}</td>
                    <td>{{ $emp['department'] ?? '-' }}</td>
                    <td>{{ $emp['job_title'] ?? '-' }}</td>
                    <td class="text-right">{{ $fmtRp($emp['base_salary'] ?? 0) }}</td>
                    <td class="text-center">{{ $emp['working_days'] ?? 0 }}</td>
                    <td class="text-center">{{ $emp['attended_days'] ?? 0 }}</td>
                    <td class="text-center">{{ $emp['absent_days'] ?? 0 }}</td>
                    <td class="text-right">{{ $fmtRp($emp['deductions'] ?? 0) }}</td>
                    <td class="text-right"><strong>{{ $fmtRp($emp['net_salary'] ?? 0) }}</strong></td>
                    <td class="text-center">
                        <span class="{{ ($emp['status'] ?? '') === 'paid' ? 'badge-paid' : 'badge-pending' }}">
                            {{ ucfirst((string) ($emp['status'] ?? 'pending')) }}
                        </span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="13" class="text-center">Tidak ada data payroll untuk periode/filter yang dipilih.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($report['by_location']))
        <h3>Rekap Per Lokasi</h3>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Lokasi</th>
                    <th class="text-center">Karyawan</th>
                    <th class="text-right">Total Gaji Pokok</th>
                    <th class="text-right">Total Potongan</th>
                    <th class="text-right">Total Gaji Bersih</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['by_location'] as $loc)
                    <tr>
                        <td>{{ $loc['location'] }}</td>
                        <td class="text-center">{{ $loc['employees_count'] }}</td>
                        <td class="text-right">{{ $fmtRp($loc['total_base_salary']) }}</td>
                        <td class="text-right">{{ $fmtRp($loc['total_deductions']) }}</td>
                        <td class="text-right"><strong>{{ $fmtRp($loc['total_net_salary']) }}</strong></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($report['by_department']))
        <h3>Rekap Per Department</h3>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Department</th>
                    <th class="text-center">Karyawan</th>
                    <th class="text-right">Total Gaji Pokok</th>
                    <th class="text-right">Total Potongan</th>
                    <th class="text-right">Total Gaji Bersih</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['by_department'] as $dept)
                    <tr>
                        <td>{{ $dept['department'] }}</td>
                        <td class="text-center">{{ $dept['employees_count'] }}</td>
                        <td class="text-right">{{ $fmtRp($dept['total_base_salary']) }}</td>
                        <td class="text-right">{{ $fmtRp($dept['total_deductions']) }}</td>
                        <td class="text-right"><strong>{{ $fmtRp($dept['total_net_salary']) }}</strong></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="footer">
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <td style="text-align: left;">
                    Generated by {{ $meta['actor_name'] ?? 'User' }} ({{ $meta['actor_role'] ?? 'User' }}) on {{ $meta['generated_at_wib'] ?? '' }}
                </td>
                <td style="text-align: right;">
                    <span class="page-number"></span>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
