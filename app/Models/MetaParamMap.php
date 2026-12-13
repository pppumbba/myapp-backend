<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One column → setting pair of a link between metas (meta_meta_map): for a widget_view link, the
 * grid's column (src_param_id) whose value fills the widget's setting (trg_param_id).
 */
class MetaParamMap extends Model
{
    protected $table = 'meta_param_map';

    protected $fillable = ['meta_map_id', 'src_param_id', 'trg_param_id'];

    public function link(): BelongsTo
    {
        return $this->belongsTo(MetaMetaMap::class, 'meta_map_id');
    }

    public function sourceParam(): BelongsTo
    {
        return $this->belongsTo(MetaParam::class, 'src_param_id');
    }

    public function targetParam(): BelongsTo
    {
        return $this->belongsTo(MetaParam::class, 'trg_param_id');
    }
}
