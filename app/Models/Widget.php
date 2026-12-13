<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Support\WidgetSettings;

/**
 * One kind of widget in the page builder's library. renderer picks the built-in component
 * that draws it; props lists the settings it takes ({key, label, type, default, ...}).
 * Several library entries may share a renderer with different props or defaults, e.g.
 * "Data grid" and "Chart" both embed a meta. Placed widgets are metas (metas.widget_id).
 *
 * A composite widget is made of other widgets: its parts are laid out on its template meta
 * (template_meta_id, type widget_template) like a page, and "{{key}}" in a part's settings
 * takes the value of the composite's own setting with that key. A records widget shows the
 * rows of a grid through lines with "{field}" placeholders.
 *
 * Its settings (props) are the params of its settings meta (type widget_def, metas.widget_id =
 * this widget); see WidgetSettings. A datagrid can show its rows as widgets: meta_meta_map
 * type widget_view links the grid to the settings meta, and meta_param_map the grid's columns
 * to the settings.
 *
 * A drawing widget is drawn freehand in the drawing editor: its shapes live in its template
 * meta's json_config.drawing (frame size, shapes, optional record source). Text and colours
 * there take "{{key}}" settings and "{field}" values of a record.
 */
class Widget extends Model
{
    /** The renderers the frontend draws; section is the only one that holds other widgets. */
    public const RENDERERS = [
        'section', 'divider', 'spacer', 'heading', 'text', 'image', 'callout', 'button',
        'links', 'stat', 'hero', 'list', 'meta', 'chart', 'iframe', 'composite', 'records',
        'photo', 'table', 'schedule', 'carousel', 'gallery', 'accordion', 'collapse', 'tabs', 'quote', 'webform', 'social',
        'drawing',
    ];

    public const CONTAINERS = ['section'];

    /** What a prop's type may be. meta picks a meta; list is rows of the prop's fields. */
    public const PROP_TYPES = ['text', 'textarea', 'number', 'select', 'boolean', 'url', 'image', 'meta', 'list'];

    protected $fillable = ['code', 'name', 'category', 'renderer', 'template_meta_id', 'icon', 'description', 'props', 'is_active', 'order_number'];

    protected $casts = [
        'is_active' => 'boolean',
        'order_number' => 'integer',
    ];

    /** The settings, read from the settings meta's params (see WidgetSettings): the API's shape. */
    protected $appends = ['props'];

    /** The settings meta is internal; props shows what it holds. */
    protected $hidden = ['settingsMeta'];

    /**
     * props set on the model, saved to the settings meta's params once the widget is saved
     * (null: not set).
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $pendingProps = null;

    protected static function booted(): void
    {
        static::saved(function (Widget $widget) {
            if ($widget->pendingProps !== null) {
                WidgetSettings::save($widget, $widget->pendingProps);
                $widget->pendingProps = null;
            }
        });
        // Its settings go with it (metas.widget_id would only be emptied).
        static::deleting(fn (Widget $widget) => $widget->settingsMeta()->first()?->delete());
    }

    /** The widget metas placed on pages from this entry (not its settings meta). */
    public function metas(): HasMany
    {
        return $this->hasMany(Meta::class, 'widget_id')->whereIn('type_id', MetaType::where('code', 'widget')->select('id'));
    }

    /** The meta whose params are this widget's settings (type widget_def). */
    public function settingsMeta(): HasOne
    {
        return $this->hasOne(Meta::class, 'widget_id')->whereIn('type_id', MetaType::where('code', WidgetSettings::META_TYPE)->select('id'));
    }

    /** @return list<array<string, mixed>> */
    public function getPropsAttribute(): array
    {
        return $this->pendingProps ?? WidgetSettings::props($this);
    }

    /** @param list<array<string, mixed>>|null $props */
    public function setPropsAttribute(?array $props): void
    {
        $this->pendingProps = array_values($props ?? []);
    }

    /** A composite's parts, laid out like a page. */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'template_meta_id');
    }

    /** Renderers whose entry owns a widget_template meta: composite (its parts) and drawing (its shapes). */
    public const WITH_TEMPLATE = ['composite', 'drawing'];

    public function isContainer(): bool
    {
        return in_array($this->renderer, self::CONTAINERS, true);
    }

    /**
     * The prop values a new widget starts with: each prop's default.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        $values = [];
        foreach ($this->props ?? [] as $prop) {
            if (isset($prop['key']) && array_key_exists('default', $prop)) {
                $values[$prop['key']] = $prop['default'];
            }
        }

        return $values;
    }
}
