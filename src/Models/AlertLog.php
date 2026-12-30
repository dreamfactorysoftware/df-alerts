<?php

namespace DreamFactory\Core\Alerts\Models;

use Illuminate\Database\Eloquent\Model;

class AlertLog extends Model
{
    protected $table = 'alert_log';

    /** The event_name of a test message. */
    public const TEST = 'test';

    // Why a message was not sent (payload_sent.skipped).
    /** There was no address to send it to. */
    public const NOBODY = 'nobody';
    public const CHANNEL_OFF = 'channel_off';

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
