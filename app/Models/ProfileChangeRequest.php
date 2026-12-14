<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProfileChangeRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    public const SECTION_PERSONAL_IDENTITY = 'personal_identity';

    public const SECTION_TAX_BPJS = 'tax_bpjs';

    public const SECTION_BANK_INFORMATION = 'bank_information';

    public const SECTION_FAMILY_MEMBERS = 'family_members';

    public const SECTION_EDUCATIONS = 'educations';

    public const SECTION_WORK_EXPERIENCES = 'work_experiences';

    public const SECTION_CERTIFICATIONS = 'certifications';

    public const APPROVAL_SECTIONS = [
        self::SECTION_PERSONAL_IDENTITY,
        self::SECTION_TAX_BPJS,
        self::SECTION_BANK_INFORMATION,
    ];

    public const HISTORY_DIRECT_SECTIONS = [
        self::SECTION_FAMILY_MEMBERS,
        self::SECTION_EDUCATIONS,
        self::SECTION_WORK_EXPERIENCES,
        self::SECTION_CERTIFICATIONS,
    ];

    public const SECTIONS = [
        self::SECTION_PERSONAL_IDENTITY,
        self::SECTION_TAX_BPJS,
        self::SECTION_BANK_INFORMATION,
        self::SECTION_FAMILY_MEMBERS,
        self::SECTION_EDUCATIONS,
        self::SECTION_WORK_EXPERIENCES,
        self::SECTION_CERTIFICATIONS,
    ];

    public const REJECT_REASONS = [
        'Document does not match the submitted data',
        'Document is unreadable or incomplete',
        'Invalid NIK/NPWP number',
        'Bank account name does not match employee name',
        'Please attach the supporting document',
    ];

    protected $fillable = [
        'employee_profile_id',
        'requested_by',
        'section',
        'changes',
        'payload',
        'employee_note',
        'status',
        'reviewed_by',
        'review_note',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'payload' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ProfileChangeRequestAttachment::class, 'profile_change_request_id');
    }
}
