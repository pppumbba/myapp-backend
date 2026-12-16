<?php

namespace App\Models;

use App\Support\CustomerSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A picture brought in from Figma or Canva (see App\Support\DesignImports). */
class DesignImport extends Model
{
    protected $fillable = ['uid', 'integration_id', 'provider', 'source_key', 'source_node', 'source_url', 'name', 'format', 'scale', 'path', 'mime', 'size', 'width', 'height', 'synced_at', 'last_error', 'created_by'];

    protected function casts(): array
    {
        return ['synced_at' => 'datetime', 'scale' => 'float', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** The address anyone opens it at: the company's code and the random uid, never the id. */
    public function url(): string
    {
        $customer = CustomerSchema::current()?->code ?? (string) config('customers.first_code');

        return url('/api/design-images/'.rawurlencode($customer).'/'.$this->uid);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'uid' => $this->uid,
            'url' => $this->url(),
            'provider' => $this->provider,
            'integration_id' => $this->integration_id,
            'source_key' => $this->source_key,
            'source_node' => $this->source_node,
            'source_url' => $this->source_url,
            'name' => $this->name,
            'format' => $this->format,
            'scale' => $this->scale,
            'mime' => $this->mime,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'synced_at' => $this->synced_at?->toIso8601String(),
            'last_error' => $this->last_error,
        ];
    }
}
