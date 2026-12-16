<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Surat Keterangan Kerja - {{ $employeeCode }}</title>
    <style>
        @page {
            margin: 25mm 25mm 25mm 25mm;
        }
        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 11.5pt;
            color: #1F2937;
            margin: 0;
            padding: 0;
            line-height: 1.5;
        }
        .letterhead {
            border-bottom: 3px double #D71920;
            padding-bottom: 10px;
            margin-bottom: 24px;
        }
        .letterhead table {
            width: 100%;
            border-collapse: collapse;
        }
        .letterhead td {
            vertical-align: middle;
            padding: 0;
        }
        .logo-cell {
            width: 66px;
            padding-right: 12px !important;
        }
        .logo-img {
            height: 56px;
            width: auto;
            display: block;
        }
        .company-name {
            font-size: 15pt;
            font-weight: bold;
            color: #111827;
            margin: 0 0 2px 0;
            letter-spacing: 0.3px;
        }
        .company-detail {
            font-size: 9pt;
            color: #4B5563;
            margin: 1px 0;
            line-height: 1.4;
        }
        .title-block {
            text-align: center;
            margin: 10px 0 24px 0;
        }
        .doc-title {
            font-size: 13.5pt;
            font-weight: bold;
            color: #111827;
            text-transform: uppercase;
            letter-spacing: 0.7px;
            text-decoration: underline;
            margin: 0 0 4px 0;
        }
        .doc-number {
            font-size: 10.5pt;
            color: #374151;
            margin: 0;
        }
        p {
            margin: 0 0 12px 0;
            text-align: justify;
        }
        table.info-table {
            width: 100%;
            border-collapse: collapse;
            margin: 4px 0 16px 18px;
        }
        table.info-table td {
            padding: 2.5px 4px;
            vertical-align: top;
            font-size: 11.5pt;
            line-height: 1.5;
        }
        table.info-table td.label {
            width: 145px;
            color: #374151;
        }
        table.info-table td.colon {
            width: 14px;
            text-align: center;
        }
        table.info-table td.value {
            font-weight: bold;
            color: #111827;
        }
        .signature-wrap {
            margin-top: 32px;
            width: 100%;
        }
        .signature-box {
            width: 245px;
            margin-left: auto;
            text-align: left;
        }
        .signature-place {
            margin: 0 0 4px 0;
            text-align: left;
        }
        .signature-regards {
            margin: 0 0 2px 0;
            text-align: left;
        }
        .signature-company {
            font-weight: bold;
            margin: 0;
            text-align: left;
        }
        .signature-space {
            height: 25mm;
        }
        .signature-name {
            font-weight: bold;
            text-decoration: underline;
            margin: 0 0 2px 0;
            text-align: left;
        }
        .signature-title {
            margin: 0;
            color: #374151;
            text-align: left;
        }
    </style>
</head>
<body>
    <div class="letterhead">
        <table>
            <tr>
                @if(!empty($logoDataUri))
                <td class="logo-cell">
                    <img src="{{ $logoDataUri }}" alt="{{ $companyName }}" class="logo-img">
                </td>
                @endif
                <td>
                    <div class="company-name">{{ $companyName }}</div>
                    @if(!empty($companyAddress))
                        <div class="company-detail">{{ $companyAddress }}</div>
                    @endif
                    @if(!empty($companyPhone))
                        <div class="company-detail">Telp: {{ $companyPhone }}</div>
                    @endif
                    @if(!empty($companyEmail))
                        <div class="company-detail">Email: {{ $companyEmail }}</div>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="title-block">
        <div class="doc-title">SURAT KETERANGAN KERJA</div>
        <div class="doc-number">Nomor: {{ $letterNumber }}</div>
    </div>

    <p>Yang bertanda tangan di bawah ini:</p>
    <table class="info-table">
        <tr>
            <td class="label">Nama</td>
            <td class="colon">:</td>
            <td class="value">{{ $signerName }}</td>
        </tr>
        <tr>
            <td class="label">Jabatan</td>
            <td class="colon">:</td>
            <td class="value">{{ $signerTitle }}</td>
        </tr>
    </table>

    <p>Dengan ini menerangkan bahwa:</p>
    <table class="info-table">
        <tr>
            <td class="label">Nama</td>
            <td class="colon">:</td>
            <td class="value">{{ $employeeName }}</td>
        </tr>
        <tr>
            <td class="label">Kode Karyawan</td>
            <td class="colon">:</td>
            <td class="value">{{ $employeeCode }}</td>
        </tr>
        <tr>
            <td class="label">Jabatan Terakhir</td>
            <td class="colon">:</td>
            <td class="value">{{ $lastJobTitle }}</td>
        </tr>
        <tr>
            <td class="label">Lokasi Kerja</td>
            <td class="colon">:</td>
            <td class="value">{{ $workLocation }}</td>
        </tr>
    </table>

    <p>
        Adalah benar pernah bekerja di {{ $companyName }} sejak {{ $startDateFormatted }} sampai dengan {{ $endDateFormatted }}.
        Selama bekerja, yang bersangkutan telah menunjukkan dedikasi dan tanggung jawab yang baik.
        Perusahaan mengucapkan terima kasih atas kontribusinya dan mendoakan kesuksesan di masa mendatang.
    </p>

    <p>Demikian surat keterangan ini dibuat untuk dipergunakan sebagaimana mestinya.</p>

    <div class="signature-wrap">
        <div class="signature-box">
            <p class="signature-place">{{ $companyCity }}, {{ $issuedDateFormatted }}</p>
            <p class="signature-regards">Hormat kami,</p>
            <p class="signature-company">{{ $companyName }}</p>
            <div class="signature-space"></div>
            <p class="signature-name">{{ $signerName }}</p>
            <p class="signature-title">{{ $signerTitle }}</p>
        </div>
    </div>
</body>
</html>
