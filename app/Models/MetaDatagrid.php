<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A datagrid's settings: sort, grouping, filters' place, frozen and numbered columns, row height
 * and buttons, paging and size. The API still shows them inside the meta's json_config, under the
 * same keys (see MetaSettings).
 */
class MetaDatagrid extends Model
{
    protected $fillable = [
        'meta_id', 'sort', 'group_by', 'filter_layout', 'frozen_columns', 'row_numbers', 'row_height', 'row_actions',
        'pagination', 'page_size', 'page_sizes', 'height', 'width',
    ];

    protected $casts = [
        'sort' => 'array', 'group_by' => 'array', 'page_sizes' => 'array', 'frozen_columns' => 'integer', 'page_size' => 'integer',
        'height' => 'integer', 'width' => 'integer', 'row_numbers' => 'boolean', 'row_actions' => 'boolean', 'pagination' => 'boolean',
    ];

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }
}
