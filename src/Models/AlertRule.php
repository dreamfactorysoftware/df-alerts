<?php

namespace DreamFactory\Core\Alerts\Models;

use Illuminate\Database\Eloquent\Model;

class AlertRule extends Model
{
    protected $table = 'alert_rules';

    protected $fillable = [
        'name', 'description', 'event_pattern', 'conditions', 'channel_id',
        'template', 'rate_limit_seconds', 'digest_mode', 'severity', 'is_active',
    ];

    protected $casts = [
        'conditions'  => 'array',
        'template'    => 'array',
        'is_active'   => 'boolean',
        'digest_mode' => 'boolean',
    ];
}
