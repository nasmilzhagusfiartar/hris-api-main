<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title ?? 'Laporan TC HRIS' }}</title>
    <style>
        @page {
            margin: 14mm 12mm 16mm 12mm;
        }
        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 8.5px;
            color: #1F2937;
            margin: 0;
            padding: 0;
            line-height: 1.35;
        }
        .letterhead {
            border-bottom: 3px double #D71920;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .letterhead table {
            width: 100%;
            border-collapse: collapse;
        }
        .letterhead td {
            vertical-align: top;
            padding: 0;
        }
        .logo-cell {
            width: 68px;
            padding-right: 10px !important;
        }
        .logo-img {
            height: 58px;
            width: auto;
            display: block;
        }
        .company-name {
            font-size: 15px;
            font-weight: bold;
            color: #111827;
            margin: 0 0 2px 0;
            letter-spacing: 0.3px;
        }
        .company-detail {
            font-size: 8.5px;
            color: #4B5563;
            margin: 1px 0;
        }
        .confidential-cell {
            width: 85px;
            text-align: right;
        }
        .confidential-tag {
            display: inline-block;
            border: 1px solid #D71920;
            color: #D71920;
            font-size: 7.5px;
            font-weight: bold;
            padding: 2px 7px;
            letter-spacing: 0.8px;
            text-transform: uppercase;
        }
        .report-title-wrap {
            text-align: center;
            margin: 4px 0 10px 0;
        }
        .report-title {
            font-size: 12.5px;
            font-weight: bold;
            color: #111827;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0;
        }
        .info-box {
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            border-left: 3px solid #D71920;
            padding: 6px 10px;
            margin-bottom: 12px;
            font-size: 8.3px;
        }
        .info-box table {
            width: 100%;
            border-collapse: collapse;
        }
        .info-box td {
            padding: 2px 4px;
            vertical-align: top;
        }
        .info-label {
            font-weight: bold;
            color: #374151;
            width: 105px;
        }
        .section-title {
            font-size: 9.5px;
            font-weight: bold;
            color: #111827;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            margin: 12px 0 5px 0;
            padding-bottom: 2px;
            border-bottom: 1px solid #E5E7EB;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        table.data thead th {
            background: #B91C1C;
            color: #FFFFFF;
            font-size: 7.8px;
            font-weight: bold;
            text-align: left;
            padding: 5px 5px;
            border: 1px solid #991B1B;
        }
        table.data.neutral-head thead th {
            background: #374151;
            border-color: #374151;
        }
        table.data tbody td {
            padding: 4.5px 5px;
            border: 1px solid #E5E7EB;
            font-size: 7.8px;
            vertical-align: top;
        }
        table.data tbody tr:nth-child(even) td {
            background: #F9FAFB;
        }
        table.summary-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        table.summary-grid td {
            border: 1px solid #E5E7EB;
            background: #F9FAFB;
            padding: 6px 8px;
            vertical-align: top;
        }
        .summary-label {
            font-size: 7.2px;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .summary-value {
            font-size: 10px;
            font-weight: bold;
            color: #111827;
            margin-top: 2px;
        }
        .text-center { text-align: center !important; }
        .text-right { text-align: right !important; }
        .font-bold { font-weight: bold; }
        .text-muted { color: #6B7280; }
        .text-danger { color: #B91C1C; }
        .text-success { color: #166534; }
        .empty-box {
            border: 1px dashed #D1D5DB;
            background: #F9FAFB;
            padding: 14px;
            text-align: center;
            font-size: 8.5px;
            color: #4B5563;
            margin: 10px 0;
        }
        .footnote {
            font-size: 7.5px;
            color: #4B5563;
            margin-top: 6px;
            padding: 5px 8px;
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
        }
        .signature-block {
            margin-top: 18px;
            page-break-inside: avoid;
        }
        .signature-table {
            width: 100%;
            border-collapse: collapse;
        }
        .signature-box {
            width: 215px;
            text-align: center;
            font-size: 8.5px;
            color: #1F2937;
        }
        .signature-space {
            height: 50px;
        }
        .signature-line {
            border-top: 1px solid #374151;
            padding-top: 3px;
            font-weight: bold;
            color: #111827;
        }
        .footer-bar {
            position: fixed;
            bottom: -10mm;
            left: 0;
            right: 0;
            border-top: 1px solid #D1D5DB;
            padding-top: 4px;
            font-size: 7.2px;
            color: #6B7280;
        }
    </style>
</head>
<body>
@php
    $companyName = config('company.name', 'PT Toys City');
    $companyAddress = trim((string) config('company.address', ''));
    $companyPhone = trim((string) config('company.phone', ''));
    $companyEmail = trim((string) config('company.email', ''));
    $companyCity = config('company.city', 'Bekasi');
    $logoPath = config('company.logo_path');
    $logoDataUri = null;
    if ($logoPath && file_exists($logoPath)) {
        $logoDataUri = 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath));
    }
    $printedDate = $meta['printed_date_id'] ?? \App\Helpers\IndonesianDateHelper::formatDate(now('Asia/Jakarta'));
    $printedAtWib = $meta['generated_at_wib'] ?? \App\Helpers\IndonesianDateHelper::formatDateTimeWib(now('Asia/Jakarta'));
    $actorName = $meta['actor_name'] ?? 'Pengguna';
    $actorRole = $meta['actor_role'] ?? 'User';
    $signerTitle = $meta['signer_title'] ?? 'HR Manager';
@endphp

<!-- Kop Surat -->
<div class="letterhead">
    <table>
        <tr>
            @if($logoDataUri)
                <td class="logo-cell">
                    <img src="{{ $logoDataUri }}" alt="{{ $companyName }}" class="logo-img">
                </td>
            @endif
            <td>
                <div class="company-name">{{ $companyName }}</div>
                @if($companyAddress)
                    <div class="company-detail">{{ $companyAddress }}</div>
                @endif
                @if($companyPhone)
                    <div class="company-detail">Telp. {{ $companyPhone }}</div>
                @endif
                @if($companyEmail !== '')
                    <div class="company-detail">Email: {{ $companyEmail }}</div>
                @endif
            </td>
            <td class="confidential-cell">
                <span class="confidential-tag">RAHASIA</span>
            </td>
        </tr>
    </table>
</div>

<!-- Judul Laporan -->
<div class="report-title-wrap">
    <h1 class="report-title">{{ strtoupper($title ?? 'LAPORAN') }}</h1>
</div>

<!-- Blok Informasi Laporan -->
@if(!empty($infoRows))
    <div class="info-box">
        <table>
            @foreach(array_chunk($infoRows, 2) as $pair)
                <tr>
                    <td class="info-label">{{ $pair[0]['label'] }}</td>
                    <td>: {{ $pair[0]['value'] }}</td>
                    @if(isset($pair[1]))
                        <td class="info-label">{{ $pair[1]['label'] }}</td>
                        <td>: {{ $pair[1]['value'] }}</td>
                    @else
                        <td class="info-label"></td>
                        <td></td>
                    @endif
                </tr>
            @endforeach
        </table>
    </div>
@endif

<!-- Isi Laporan -->
@yield('content')

<!-- Blok Tanda Tangan -->
@if($showSignature ?? true)
    <div class="signature-block">
        <table class="signature-table">
            <tr>
                <td></td>
                <td class="signature-box">
                    <div>{{ $companyCity }}, {{ $printedDate }}</div>
                    <div style="margin-top: 2px;">Mengetahui,</div>
                    <div class="font-bold" style="margin-top: 2px;">{{ $signerTitle }}</div>
                    <div class="signature-space"></div>
                    <div class="signature-line">( ____________________________ )</div>
                </td>
            </tr>
        </table>
    </div>
@endif

<!-- Footer Kiri (dicetak di setiap halaman) -->
<div class="footer-bar">
    Dicetak oleh {{ $actorName }} ({{ $actorRole }}) pada {{ $printedAtWib }} &mdash; TC HRIS
</div>

<!-- Nomor Halaman Akurat ("Halaman X dari Y") via DomPDF page_text -->
<script type="text/php">
    if (isset($pdf)) {
        $font = $fontMetrics->get_font("Helvetica", "normal");
        $size = 7.2;
        $text = "Halaman {PAGE_NUM} dari {PAGE_COUNT}";
        $width = $fontMetrics->get_text_width("Halaman 99 dari 99", $font, $size);
        $x = $pdf->get_width() - $width - 34;
        $y = $pdf->get_height() - 25;
        $pdf->page_text($x, $y, $text, $font, $size, [0.42, 0.45, 0.50]);
    }
</script>
</body>
</html>
