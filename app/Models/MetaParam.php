<?php

namespace App\Models;

use App\Casts\MetaConfig;
use App\Models\Concerns\HasMetaLinks;
use App\Support\MetaSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One row of a meta's structure. Its meaning depends on the owner's type:
 *  - owner app   -> menu item (ref_meta_id = the screen it opens)
 *  - owner datagrid -> column (ref_meta_id = lookup meta, if any)
 *  - owner form  -> field     (ref_meta_id = lookup/related meta)
 *  - owner tabs  -> tab       (ref_meta_id = the meta the tab shows)
 * parent_id nests rows inside each other at any level.
 *
 * A lookup (is_select with ref_meta_id) stores its record's value_field (id by default) and
 * shows its display_field (by default the looked-up meta's is_label field, else name).
 * is_label marks the field that names a meta's records; is_parent the field holding the id of
 * a record's parent in the same table, so a grid shows them as a tree. Links to other metas inside
 * json_config live in meta_meta_map (see MetaConfig).
 *
 * Rows of the MetaSettings::PARAM_TYPES (a drilldown, a workspace's header fields) hold settings,
 * not fields: queries leave them out (the "fields" scope), and json_config shows them.
 */
class MetaParam extends Model
{
    use HasMetaLinks;

    /** What a field is to its meta (position): a gantt's or calendar's start, end, title… One field each per meta. */
    public const POSITIONS = ['start', 'end', 'title', 'group', 'detail', 'color', 'progress', 'duration', 'legend', 'row', 'column', 'value', 'weight', 'location'];

    /** How a field takes its value when a consolidate button merges records (Consolidate). */
    public const GROUP_TYPES = ['group', 'sum', 'avg', 'min', 'max', 'count', 'concat', 'first', 'last'];

    protected $table = 'meta_params';

    protected $fillable = [
        'order_number',
        'parent_id',
        'field_path',
        'param_name',
        'column_path',
        'label_name',
        'data_type',
        'data_mask',
        'render_type',
        'position',
        'icon_cls',
        'main_meta_id',
        'ref_meta_id',
        'is_primary',
        'is_show',
        'is_required',
        'is_criteria',
        'is_unique',
        'is_merge',
        'is_select',
        'is_mandatory_criteria',
        'default_value',
        'min_value',
        'max_value',
        'column_width',
        'group_type',
        'expression_string',
        'json_config',
        'display_field',
        'value_field',
        'is_label',
        'is_parent',
    ];

    /** Links and a column's drilldown show inside json_config, as the screens read them. */
    protected $hidden = ['links', 'drilldownSetting'];

    /** Loaded with the params, one query each: json_config reads them for every param. */
    protected $with = ['links', 'drilldownSetting'];

    /**
     * A column's drilldown set with json_config, waiting for the save (see MetaSettings): [the
     * drilldown or null], or null when json_config wasn't set.
     *
     * @var array{0: ?array}|null
     */
    public ?array $pendingDrilldown = null;

    protected static function booted(): void
    {
        static::addGlobalScope('fields', fn (Builder $q) => $q->whereNotIn($q->getModel()->qualifyColumn('data_type'), MetaSettings::PARAM_TYPES));
        static::saved(function (MetaParam $param) {
            // A position is one field's: giving it to this one takes it from the others.
            if ($param->position !== null && $param->wasChanged('position') || $param->wasRecentlyCreated && $param->position !== null) {
                static::query()->where('main_meta_id', $param->main_meta_id)->whereKeyNot($param->id)->where('position', $param->position)->update(['position' => null]);
            }
            if ($param->pendingDrilldown !== null) {
                [$drill] = $param->pendingDrilldown;
                $param->pendingDrilldown = null;
                MetaSettings::storeParamDrilldown($param, $drill);
                $param->unsetRelation('drilldownSetting');
            }
        });
    }

    /** A column's drilldown: the drilldown param under it (see MetaSettings). */
    public function drilldownSetting(): HasOne
    {
        return $this->hasOne(MetaParam::class, 'parent_id')->withoutGlobalScope('fields')->where('data_type', 'drilldown');
    }

    /** For a lookup, the field it shows, so screens needn't load the looked-up meta to know. */
    protected $appends = ['display_as'];

    protected $casts = [
        'order_number' => 'integer',
        'is_primary' => 'boolean',
        'is_show' => 'boolean',
        'is_required' => 'boolean',
        'is_criteria' => 'boolean',
        'is_unique' => 'boolean',
        'is_merge' => 'boolean',
        'is_select' => 'boolean',
        'is_mandatory_criteria' => 'boolean',
        'is_label' => 'boolean',
        'is_parent' => 'boolean',
        'json_config' => MetaConfig::class,
    ];

    /** The meta (app, datagrid, form, ...) this row belongs to. */
    public function main(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'main_meta_id');
    }

    /** The meta this row opens or links to. */
    public function refMeta(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'ref_meta_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(MetaParam::class, 'parent_id');
    }

    /** Links held in this row's json_config: drilldown, subgrid, scope, detail. */
    public function links(): HasMany
    {
        return $this->hasMany(MetaMetaMap::class, 'src_param_id')->orderBy('id');
    }

    /** The looked-up record's column shown for it: display_field, else its meta's is_label field, else name. */
    public function displayField(): string
    {
        return $this->display_field
            ?: ($this->ref_meta_id ? MetaParam::where('main_meta_id', $this->ref_meta_id)->where('is_label', true)->value('field_path') : null)
            ?: 'name';
    }

    public function getDisplayAsAttribute(): ?string
    {
        return $this->is_select && $this->ref_meta_id ? $this->displayField() : null;
    }

    /** The looked-up record's column a lookup stores: value_field, else id. */
    /** What people call this field: its label, else its name. */
    public function label(): string
    {
        return $this->label_name ?: ($this->param_name ?: $this->field_path);
    }

    public function valueField(): string
    {
        return $this->value_field ?: 'id';
    }

    public function children(): HasMany
    {
        return $this->hasMany(MetaParam::class, 'parent_id')->orderBy('order_number');
    }
}
