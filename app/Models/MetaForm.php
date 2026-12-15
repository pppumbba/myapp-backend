<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A form's settings: how its groups are laid out, Save and add, Remove duplicates, the report Save and print opens,
 * and where its own box sits on the process flow canvas. The API still shows them inside the
 * meta's json_config, under the same keys (see MetaSettings).
 */
class MetaForm extends Model
{
    protected $fillable = ['meta_id', 'layout', 'save_and_add', 'remove_duplicates', 'process_main_at', 'print_meta_id'];

    protected $casts = ['save_and_add' => 'boolean', 'remove_duplicates' => 'boolean', 'process_main_at' => 'array', 'print_meta_id' => 'integer'];

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }

    public function printMeta(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'print_meta_id');
    }
}
