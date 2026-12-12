<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An app's settings: its menu's side, its phone app, and whether its icon, cover and background
 * picture show. Its menu style is metas.style, its menu style meta metas.ref_meta_id and a link
 * app's page metas.path. The API still shows them all inside the meta's json_config (see MetaSettings).
 */
class MetaApp extends Model
{
    protected $fillable = ['meta_id', 'menu_side', 'mobile', 'show_icon', 'show_cover', 'show_background'];

    protected $casts = ['mobile' => 'array', 'show_icon' => 'boolean', 'show_cover' => 'boolean', 'show_background' => 'boolean'];

    public function meta(): BelongsTo
    {
        return $this->belongsTo(Meta::class);
    }
}
