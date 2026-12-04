<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Employee Profile - {{ $employee->code }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 18mm 14mm 20mm 14mm;
        }

        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9.5pt;
            color: #1f2937;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }

        .watermark {
            position: fixed;
            top: 40%;
            left: 8%;
            width: 84%;
            text-align: center;
            font-size: 56pt;
            font-weight: bold;
            color: #dc2626;
            opacity: 0.08;
            transform: rotate(-35deg);
            z-index: -1;
            letter-spacing: 8px;
        }

        .footer {
            position: fixed;
            bottom: -12mm;
            left: 0;
            right: 0;
            border-top: 1px solid #d1d5db;
            padding-top: 4px;
            font-size: 7.5pt;
            color: #6b7280;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid #0c51d9;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }

        .header-table td {
            vertical-align: middle;
        }

        .company-name {
            font-size: 13pt;
            font-weight: bold;
            color: #0c1c3c;
            margin: 0;
        }

        .doc-title {
            font-size: 16pt;
            font-weight: bold;
            color: #0c51d9;
            margin: 2px 0 0 0;
        }

        .doc-meta {
            text-align: right;
            font-size: 8.5pt;
            color: #4b5563;
        }

        .doc-meta strong {
            color: #111827;
        }

        .profile-banner {
            width: 100%;
            border-collapse: collapse;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            margin-bottom: 14px;
        }

        .profile-banner td {
            padding: 10px 12px;
            vertical-align: middle;
        }

        .avatar {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #cbd5e1;
        }

        .avatar-placeholder {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            background: #0c51d9;
            color: #ffffff;
            text-align: center;
            line-height: 68px;
            font-size: 20pt;
            font-weight: bold;
        }

        .emp-name {
            font-size: 14pt;
            font-weight: bold;
            color: #0c1c3c;
            margin: 0 0 2px 0;
        }

        .emp-subtitle {
            font-size: 9.5pt;
            color: #4b5563;
            margin: 0;
        }

        .badge {
            display: inline-block;
            padding: 2px 8px;
            font-size: 7.5pt;
            font-weight: bold;
            border-radius: 4px;
            text-transform: uppercase;
            background: #dbeafe;
            color: #1e40af;
        }

        .section-title {
            font-size: 10.5pt;
            font-weight: bold;
            color: #0c1c3c;
            background: #eff6ff;
            border-left: 4px solid #0c51d9;
            padding: 5px 10px;
            margin: 14px 0 8px 0;
        }

        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }

        .info-table td {
            padding: 4px 8px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
        }

        .info-label {
            width: 22%;
            font-weight: bold;
            color: #4b5563;
            font-size: 8.5pt;
        }

        .info-value {
            width: 28%;
            color: #111827;
            font-size: 9pt;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
            margin-bottom: 8px;
        }

        .data-table th {
            background: #f3f4f6;
            color: #374151;
            font-size: 8pt;
            font-weight: bold;
            text-align: left;
            padding: 6px 8px;
            border: 1px solid #d1d5db;
        }

        .data-table td {
            font-size: 8.5pt;
            padding: 5px 8px;
            border: 1px solid #e5e7eb;
            vertical-align: top;
        }

        .muted {
            color: #6b7280;
            font-style: italic;
            font-size: 8.5pt;
        }

        .sensitive-note {
            font-size: 7.5pt;
            color: #991b1b;
            margin-top: 2px;
        }

        .company-logo {
            max-height: 36px;
            max-width: 120px;
            margin-bottom: 4px;
        }
    </style>
</head>
<body>
    <div class="watermark">CONFIDENTIAL</div>

    <div class="footer">
        {{ $footerText }}
    </div>

    <!-- Header -->
    <table class="header-table">
        <tr>
            <td style="width: 60%;">
                @if($companyLogoDataUri)
                    <img src="{{ $companyLogoDataUri }}" alt="Company Logo" class="company-logo"><br>
                @endif
                <p class="company-name">{{ $company['name'] ?? 'HIP HRIS' }}</p>
                <p class="doc-title">Employee Profile</p>
            </td>
            <td class="doc-meta" style="width: 40%;">
                <div>Employee Code: <strong>{{ $employee->code ?: '-' }}</strong></div>
                <div>Print Date: <strong>{{ $printDateWib }}</strong></div>
                <div>Classification: <strong>CONFIDENTIAL</strong></div>
            </td>
        </tr>
    </table>

    <!-- Profile Summary Banner -->
    <table class="profile-banner">
        <tr>
            <td style="width: 82px;">
                @if($photoDataUri)
                    <img src="{{ $photoDataUri }}" alt="Photo" class="avatar">
                @else
                    <div class="avatar-placeholder">
                        {{ strtoupper(mb_substr($employee->user?->name ?? 'E', 0, 1)) }}
                    </div>
                @endif
            </td>
            <td>
                <p class="emp-name">{{ $employee->user?->name ?? '-' }}</p>
                <p class="emp-subtitle">
                    {{ $job?->job_title ?: '-' }}
                    @if($job?->department)
                        &middot; {{ ucwords(str_replace('_', ' ', (string) $job->department)) }}
                    @endif
                </p>
                <div style="margin-top: 5px;">
                    <span class="badge">{{ strtoupper((string) ($job?->status instanceof \BackedEnum ? $job->status->value : ($job?->status ?? 'active'))) }}</span>
                    @if($job?->employment_type)
                        <span class="badge" style="background: #f3e8ff; color: #6b21a8; margin-left: 4px;">
                            {{ ucwords(str_replace('_', ' ', (string) $job->employment_type)) }}
                            @if($job->employment_type === 'vendor' && $job->vendor_name)
                                ({{ $job->vendor_name }})
                            @endif
                        </span>
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <!-- 1. Personal Information -->
    <div class="section-title">1. Personal Information</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Full Name</td>
            <td class="info-value">{{ $employee->user?->name ?? '-' }}</td>
            <td class="info-label">Email</td>
            <td class="info-value">{{ $employee->user?->email ?? '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Phone</td>
            <td class="info-value">{{ \App\Helpers\PhoneNumberHelper::formatForDisplay($employee->phone) }}</td>
            <td class="info-label">Gender</td>
            <td class="info-value">{{ $employee->gender ? ucfirst((string) $employee->gender) : '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Place &amp; Date of Birth</td>
            <td class="info-value">
                {{ $employee->place_of_birth ?: '-' }}@if($employee->date_of_birth), {{ $employee->date_of_birth->format('d M Y') }}@endif
            </td>
            <td class="info-label">Identity Number (NIK)</td>
            <td class="info-value">
                {{ $identityDisplay }}
                @if($showFullSensitive)
                    <div class="sensitive-note">Unmasked (authorized)</div>
                @endif
            </td>
        </tr>
        <tr>
            <td class="info-label">NPWP</td>
            <td class="info-value">{{ $npwpDisplay ?? '-' }}</td>
            <td class="info-label">Tax Status (PTKP)</td>
            <td class="info-value">{{ $employee->tax_status ?: '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">BPJS Health</td>
            <td class="info-value">{{ $bpjsHealthDisplay ?? '-' }}</td>
            <td class="info-label">BPJS Employment</td>
            <td class="info-value">{{ $bpjsEmploymentDisplay ?? '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Marital Status</td>
            <td class="info-value">{{ $employee->marital_status ? ucfirst((string) $employee->marital_status) : '-' }} ({{ (int) ($employee->number_of_dependents ?? 0) }} dep.)</td>
            <td class="info-label">Nationality</td>
            <td class="info-value">{{ $employee->nationality ?: 'Indonesia' }}</td>
        </tr>
        @if($canViewReligionBlood ?? false)
            <tr>
                <td class="info-label">Religion</td>
                <td class="info-value">{{ $employee->religion ?: '-' }}</td>
                <td class="info-label">Blood Type</td>
                <td class="info-value">{{ $employee->blood_type ?: '-' }}</td>
            </tr>
        @endif
        <tr>
            <td class="info-label">ID Card Address</td>
            <td class="info-value" colspan="3">
                {{ implode(', ', array_filter([$employee->address, $employee->city, $employee->postal_code])) ?: '-' }}
            </td>
        </tr>
        @if($employee->domicile_address)
            <tr>
                <td class="info-label">Domicile Address</td>
                <td class="info-value" colspan="3">{{ $employee->domicile_address }}</td>
            </tr>
        @endif
    </table>

    <!-- 2. Job Information -->
    <div class="section-title">2. Job Information</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Job Title</td>
            <td class="info-value">{{ $job?->job_title ?: '-' }}</td>
            <td class="info-label">Department</td>
            <td class="info-value">{{ $job?->department ? ucwords(str_replace('_', ' ', (string) $job->department)) : '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Location / Store</td>
            <td class="info-value">{{ $job?->store?->name ?: 'Head Office' }}</td>
            <td class="info-label">Team(s)</td>
            <td class="info-value">{{ !empty($activeTeamNames) ? implode(', ', $activeTeamNames) : '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Employment Type</td>
            <td class="info-value">
                {{ $job?->employment_type ? ucwords(str_replace('_', ' ', (string) $job->employment_type)) : '-' }}
                @if($job?->employment_type === 'vendor' && $job?->vendor_name)
                    ({{ $job->vendor_name }})
                @endif
            </td>
            <td class="info-label">Work Location</td>
            <td class="info-value">{{ $job?->work_location ? ucfirst((string) ($job->work_location instanceof \BackedEnum ? $job->work_location->value : $job->work_location)) : '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Status</td>
            <td class="info-value">{{ $job?->status ? ucfirst((string) ($job->status instanceof \BackedEnum ? $job->status->value : $job->status)) : '-' }}</td>
            <td class="info-label">Tenure at HIP</td>
            <td class="info-value">{{ $tenure }}</td>
        </tr>
        <tr>
            <td class="info-label">Start Date</td>
            <td class="info-value">{{ $job?->start_date ? $job->start_date->format('d M Y') : '-' }}</td>
            <td class="info-label">End Date</td>
            <td class="info-value">{{ $job?->end_date ? $job->end_date->format('d M Y') : '-' }}</td>
        </tr>
    </table>

    <!-- 3. Education History -->
    <div class="section-title">3. Education History</div>
    @if($employee->educations && $employee->educations->count() > 0)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 14%;">Level</th>
                    <th style="width: 34%;">Institution</th>
                    <th style="width: 24%;">Major</th>
                    <th style="width: 16%;">Period</th>
                    <th style="width: 12%;">GPA</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employee->educations as $edu)
                    <tr>
                        <td>
                            {{ strtoupper(str_replace('_', '/', (string) $edu->level)) }}
                            @if($edu->is_highest)
                                <br><span style="font-size: 7pt; color: #0c51d9; font-weight: bold;">(Highest)</span>
                            @endif
                        </td>
                        <td>{{ $edu->institution ?: '-' }}</td>
                        <td>{{ $edu->major ?: '-' }}</td>
                        <td>{{ $edu->start_year ?: '-' }} &ndash; {{ $edu->end_year ?: 'Present' }}</td>
                        <td>{{ $edu->gpa !== null ? number_format((float) $edu->gpa, 2) : '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="muted">No education history recorded.</p>
    @endif

    <!-- 4. Work Experience -->
    <div class="section-title">4. Work Experience</div>
    @if($employee->workExperiences && $employee->workExperiences->count() > 0)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 24%;">Company</th>
                    <th style="width: 20%;">Position</th>
                    <th style="width: 18%;">Period</th>
                    <th style="width: 22%;">Job Description</th>
                    <th style="width: 16%;">Reason for Leaving</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employee->workExperiences as $exp)
                    @php
                        $formatYm = function ($ym) {
                            $raw = trim((string) $ym);
                            if ($raw === '') return '';
                            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $raw)) {
                                return \Carbon\Carbon::createFromFormat('Y-m', $raw)->format('M Y');
                            }
                            return $raw;
                        };
                        $startFormatted = $formatYm($exp->start_month_year) ?: '-';
                        $endFormatted = $formatYm($exp->end_month_year) ?: 'Present';
                    @endphp
                    <tr>
                        <td>{{ $exp->company_name ?: '-' }}</td>
                        <td>{{ $exp->position ?: '-' }}</td>
                        <td>{{ $startFormatted }} &ndash; {{ $endFormatted }}</td>
                        <td>{{ $exp->job_description ?: '-' }}</td>
                        <td>{{ $exp->reason_for_leaving ?: '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="muted">No prior work experience recorded.</p>
    @endif

    <!-- 5. Family Members & Certifications -->
    @if($employee->familyMembers && $employee->familyMembers->count() > 0)
        <div class="section-title">Family Members</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30%;">Name</th>
                    <th style="width: 18%;">Relationship</th>
                    <th style="width: 18%;">Date of Birth</th>
                    <th style="width: 22%;">Occupation</th>
                    <th style="width: 12%;">Dependent</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employee->familyMembers as $fam)
                    <tr>
                        <td>{{ $fam->name }}</td>
                        <td>{{ ucfirst((string) $fam->relationship) }}</td>
                        <td>{{ $fam->date_of_birth ? $fam->date_of_birth->format('d M Y') : '-' }}</td>
                        <td>{{ $fam->occupation ?: '-' }}</td>
                        <td>{{ $fam->is_dependent ? 'Yes' : 'No' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($employee->certifications && $employee->certifications->count() > 0)
        <div class="section-title">Certifications</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 28%;">Certification</th>
                    <th style="width: 24%;">Issuer</th>
                    <th style="width: 16%;">Issued</th>
                    <th style="width: 16%;">Expiry</th>
                    <th style="width: 16%;">Cert. Number</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employee->certifications as $cert)
                    <tr>
                        <td>{{ $cert->name }}</td>
                        <td>{{ $cert->issuer }}</td>
                        <td>{{ $cert->issued_date ? $cert->issued_date->format('d M Y') : '-' }}</td>
                        <td>{{ $cert->expiry_date ? $cert->expiry_date->format('d M Y') : 'No Expiry' }}</td>
                        <td>{{ $cert->certificate_number ?: '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <!-- 5. Emergency Contacts -->
    <div class="section-title">5. Emergency Contacts</div>
    @if($employee->emergencyContacts && $employee->emergencyContacts->count() > 0)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30%;">Full Name</th>
                    <th style="width: 22%;">Relationship</th>
                    <th style="width: 24%;">Phone</th>
                    <th style="width: 24%;">Email</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employee->emergencyContacts as $contact)
                    <tr>
                        <td>{{ $contact->full_name ?: '-' }}</td>
                        <td>{{ $contact->relationship ?: '-' }}</td>
                        <td>{{ \App\Helpers\PhoneNumberHelper::formatForDisplay($contact->phone) }}</td>
                        <td>{{ $contact->email ?: '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="muted">No emergency contacts recorded.</p>
    @endif

    <!-- 6. Bank Information -->
    <div class="section-title">6. Bank Information</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Bank Name</td>
            <td class="info-value">{{ $employee->bankInformation?->bank_name ?: '-' }}</td>
            <td class="info-label">Account Holder</td>
            <td class="info-value">{{ $employee->bankInformation?->account_holder_name ?: '-' }}</td>
        </tr>
        <tr>
            <td class="info-label">Account Number</td>
            <td class="info-value">
                {{ $bankAccountDisplay }}
                @if($showFullSensitive)
                    <div class="sensitive-note">Unmasked (authorized)</div>
                @endif
            </td>
            <td class="info-label">Branch / Type</td>
            <td class="info-value">
                {{ implode(' / ', array_filter([$employee->bankInformation?->bank_branch, $employee->bankInformation?->account_type ? ucwords(str_replace('_', ' ', (string) $employee->bankInformation->account_type)) : null])) ?: '-' }}
            </td>
        </tr>
    </table>

    @if($includeSalary)
        <!-- 7. Compensation (Restricted to Payroll-Authorized Users) -->
        <div class="section-title">7. Compensation Information</div>
        <table class="info-table">
            <tr>
                <td class="info-label">Monthly Salary</td>
                <td class="info-value" colspan="3">
                    <strong>Rp {{ number_format((float) ($job?->monthly_salary ?? 0), 0, ',', '.') }}</strong>
                </td>
            </tr>
        </table>
    @endif
</body>
</html>
