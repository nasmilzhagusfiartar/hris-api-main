@extends('pdf.layouts.report')

@section('content')
@php
    $fmtRp = fn ($val) => 'Rp ' . number_format((float) $val, 0, ',', '.');
@endphp

<div class="section-title">Ringkasan Kehadiran</div>
<table class="data neutral-head">
    <thead>
        <tr>
            <th class="text-center">Hari Kerja</th>
            <th class="text-center">Hadir</th>
            <th class="text-center">Cuti</th>
            <th class="text-center">Sakit</th>
            <th class="text-center">Izin</th>
            <th class="text-center">Alfa</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td class="text-center font-bold">{{ (int) ($workingDays ?? 0) }}</td>
            <td class="text-center">{{ (int) ($attendedDays ?? 0) }}</td>
            <td class="text-center">{{ (int) ($leaveDays ?? 0) }}</td>
            <td class="text-center">{{ (int) ($sickDays ?? 0) }}</td>
            <td class="text-center">{{ (int) ($permissionDays ?? 0) }}</td>
            <td class="text-center {{ ((int) ($absentDays ?? 0)) > 0 ? 'text-danger font-bold' : '' }}">{{ (int) ($absentDays ?? 0) }}</td>
        </tr>
    </tbody>
</table>

<div class="section-title">Rincian Gaji</div>
<table class="data">
    <thead>
        <tr>
            <th>Keterangan</th>
            <th class="text-right" style="width: 32%;">Jumlah (IDR)</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td>Gaji Pokok</td>
            <td class="text-right">{{ $fmtRp($grossSalary ?? 0) }}</td>
        </tr>
        <tr>
            <td>Potongan Kehadiran / Lainnya</td>
            <td class="text-right text-danger">- {{ $fmtRp($totalDeductions ?? 0) }}</td>
        </tr>
        <tr class="total-row">
            <td>GAJI BERSIH (TAKE-HOME PAY)</td>
            <td class="text-right">{{ $fmtRp($netSalary ?? 0) }}</td>
        </tr>
    </tbody>
</table>

@if(!empty($bankName) || !empty($maskedBankAccount))
<div class="section-title">Informasi Pembayaran</div>
<table class="data neutral-head">
    <tbody>
        <tr>
            <td class="font-bold" style="width: 28%;">Nama Bank</td>
            <td>{{ $bankName ?: '—' }}</td>
            <td class="font-bold" style="width: 22%;">No. Rekening</td>
            <td>{{ $maskedBankAccount ?: '—' }}</td>
        </tr>
    </tbody>
</table>
@endif

@if(!empty($notes))
    <div class="footnote">
        <strong>Catatan:</strong> {{ $notes }}
    </div>
@endif

<div class="footnote">
    Slip gaji ini diterbitkan secara elektronik oleh sistem TC HRIS dan bersifat rahasia. Nomor rekening bank disamarkan sebagian demi keamanan data.
</div>
@endsection
