<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileChangeRequestAttachment extends Model
{
    protected $fillable = [
        'profile_change_request_id',
        'original_name',
        'stored_path',
        'disk',
        'mime_type',
        'size_bytes',
    ];

    public function changeRequest(): BelongsTo
    {
        return $this->belongsTo(ProfileChangeRequest::class, 'profile_change_request_id');
    }
}
