<?php

namespace DreamFactory\Core\Alerts\Models;

use Illuminate\Database\Eloquent\Model;

class AlertChannel extends Model
{
    protected $table = 'alert_channels';

    protected $fillable = ['name', 'type', 'config', 'is_active', 'last_test_at', 'last_ok', 'last_error',
        'last_delivered_at', 'last_failed_at', 'failing_since', 'last_server'];

    protected $casts = [
        'config'    => 'array',
        'is_active' => 'boolean',
        'last_ok'   => 'boolean',
        'last_server' => 'array',
    ];
}
