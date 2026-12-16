<?php

namespace App\Models;

use App\Models\Concerns\OnMainSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address an API key asked to be told about record changes at (App\Support\Webhooks): which
 * events, through which of the key's resources (meta_ids). secret signs each delivery.
 */
class ApiWebhook extends Model
{
    use OnMainSchema;

    /** What a webhook may listen for. */
    public const EVENTS = ['record.created', 'record.updated', 'record.deleted', 'record.status_changed'];

    protected $table = 'api_webhooks';

    protected $fillable = [
        'customer_id', 'token_id', 'url', 'secret', 'events', 'meta_ids', 'is_active',
        'failure_count', 'last_delivered_at', 'last_failed_at', 'last_error',
    ];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'meta_ids' => 'array',
        'is_active' => 'boolean',
        'last_delivered_at' => 'datetime',
        'last_failed_at' => 'datetime',
    ];

    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'token_id');
    }
}
