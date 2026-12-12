<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One style rule of a datagrid: when a row meets its criteria, one column (param_id) or the whole
 * row (none) is drawn in a text style (bold, italic, underline: a comma list) and colours. Later
 * rules (order_number) win where they clash. The API still shows them as json_config.styles (see MetaSettings).
 */
class MetaStyle extends Model
{
    protected $fillable = ['meta_id', 'param_id', 'order_number', 'criteria', 'text_style', 'text_color', 'background_color'];

    protected $casts = ['order_number' => 'integer', 'param_id' => 'integer'];

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }

    public function param(): BelongsTo
    {
        return $this->belongsTo(MetaParam::class, 'param_id')->withoutGlobalScopes();
    }
}
