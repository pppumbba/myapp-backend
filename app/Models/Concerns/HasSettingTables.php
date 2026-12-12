<?php

namespace App\Models\Concerns;

use App\Models\Meta;
use App\Models\MetaApp;
use App\Models\MetaDatagrid;
use App\Models\MetaForm;
use App\Models\MetaParam;
use App\Models\MetaStyle;
use App\Support\MetaSettings;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A meta's settings kept in their own tables and columns (see MetaSettings). Its json_config is
 * set with them inside, as the API shows it; once saved (when its type is known) they move out.
 */
trait HasSettingTables
{
    /** Whether json_config was set since the last save, so its settings are to be moved. */
    public bool $settingsConfigSet = false;

    public static function bootHasSettingTables(): void
    {
        static::saved(function (Meta $meta) {
            if (! $meta->settingsConfigSet) {
                return;
            }
            $meta->settingsConfigSet = false;
            if (! MetaSettings::ready()) {
                return;
            }
            MetaSettings::store($meta->id, true);
            $stored = $meta->newQuery()->whereKey($meta->id)->first(['json_config', 'path', 'style', 'ref_meta_id', ...(MetaSettings::hasFilterLayout() ? ['filter_layout'] : [])]);
            if ($stored) {
                $meta->setRawAttributes([...$meta->getAttributes(), ...$stored->getAttributes()], true);
            }
            $meta->unsetRelation('gridSettings')->unsetRelation('formSettings')->unsetRelation('appSettings')
                ->unsetRelation('styleRules')->unsetRelation('settingParams');
        });
    }

    public function gridSettings(): HasOne
    {
        return $this->hasOne(MetaDatagrid::class);
    }

    public function formSettings(): HasOne
    {
        return $this->hasOne(MetaForm::class);
    }

    public function appSettings(): HasOne
    {
        return $this->hasOne(MetaApp::class);
    }

    public function styleRules(): HasMany
    {
        return $this->hasMany(MetaStyle::class)->orderBy('order_number')->with('param:id,field_path');
    }

    /**
     * A chart's params: its values (group_type), what it groups by (is_label), its split (is_parent)
     * and its filters (is_criteria). See MetaSettings::chartConfig.
     */
    public function chartParams(): HasMany
    {
        return MetaSettings::chartRoles($this->hasMany(MetaParam::class, 'main_meta_id')->whereNull('parent_id'))->orderBy('order_number')->orderBy('id');
    }

    /** The params with a position: a gantt's start, end, title… fields (MetaSettings::GANTT_FIELDS). */
    public function positionParams(): HasMany
    {
        return $this->hasMany(MetaParam::class, 'main_meta_id')->whereNotNull('position')->orderBy('order_number')->orderBy('id');
    }

    /** The top-level fields marked is_label: an Excel import's columns that match a record to update. */
    public function labelParams(): HasMany
    {
        return $this->hasMany(MetaParam::class, 'main_meta_id')->whereNull('parent_id')->where('is_label', true)
            ->whereNotIn('data_type', MetaSettings::PARAM_TYPES)->orderBy('order_number')->orderBy('id');
    }

    /** The meta's own setting params: its drilldown and a workspace's header fields. */
    public function settingParams(): HasMany
    {
        return $this->hasMany(MetaParam::class, 'main_meta_id')->withoutGlobalScope('fields')
            ->whereNull('parent_id')->whereIn('data_type', MetaSettings::PARAM_TYPES)->orderBy('order_number')->orderBy('id');
    }
}
