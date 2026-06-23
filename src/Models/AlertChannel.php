<?php

namespace DreamFactory\Core\Alerts\Models;

use Illuminate\Database\Eloquent\Model;

class AlertChannel extends Model
{
    protected $table = 'alert_channels';

    protected $fillable = ['name', 'type', 'config', 'is_active'];

    protected $casts = [
        'config'    => 'array',
        'is_active' => 'boolean',
    ];
}
