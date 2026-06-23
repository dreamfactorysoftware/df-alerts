<?php

namespace DreamFactory\Core\Alerts\Models;

use Illuminate\Database\Eloquent\Model;

class AlertLog extends Model
{
    protected $table = 'alert_log';

    // Spec: audit trail keeps created_at only.
    const UPDATED_AT = null;

    protected $fillable = [
        'rule_id',
        'channel_id',
        'event_name',
        'payload_sent',
        'status',
        'response_code',
        'error_message',
    ];
}
