<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DnsMonitorSnapshot extends Model
{
    protected $fillable = [
        'domain',
        'resolved_ip',
        'records',
        'status',
        'error_message',
        'last_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'records' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }
}
