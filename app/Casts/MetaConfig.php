<?php

namespace App\Casts;

use App\Models\Meta;
use App\Models\MetaCalendar;
use App\Models\MetaParam;
use App\Support\MetaLinks;
use App\Support\MetaSettings;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * json_config of a meta or a param, with its links to other metas living in meta_meta_map
 * (see MetaLinks): read, they are put back into the config; set, they are taken out and
 * saved with the model (HasMetaLinks), and a param's old label_field becomes display_field.
 * A calendar meta's settings (meta_calendars) are put in too, and moved out once it is saved
 * (HasCalendarSettings), and so are the settings kept in other tables (MetaSettings: a grid's,
 * form's, app's, drilldowns, a workspace's header).
 *
 * @implements CastsAttributes<array|null, array|null>
 */
class MetaConfig implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        /** @var Meta|MetaParam $model */
        $config = is_string($value) ? json_decode($value, true) : null;
        if (! $model->exists) {
            return $config;
        }
        $forParam = $model instanceof MetaParam;
        if (! $forParam && MetaCalendar::isCalendar($attributes['type_id'] ?? null) && $model->calendar) {
            $config = [...($config ?? []), ...$model->calendar->toConfig()] ?: null;
        }
        if ($forParam) {
            if (! in_array($attributes['data_type'] ?? null, MetaSettings::PARAM_TYPES, true)) {
                $config = MetaSettings::readParam($model, $config ?? []) ?: null;
            }
        } else {
            $config = MetaSettings::read($model, $config ?? [], $attributes) ?: null;
        }
        $links = $model->links;
        $notification = $forParam ? null : $model->notificationLink;
        if ($links->isEmpty() && ! $notification) {
            return $config;
        }

        return MetaLinks::merge($config ?? [], $links, $notification, $forParam);
    }

    /** @return array<string, mixed> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        /** @var Meta|MetaParam $model */
        [$config, $links, $notification, $extra] = MetaLinks::split(is_array($value) ? $value : [], $model instanceof MetaParam);
        $model->pendingLinks = [$links, $notification];
        if ($model instanceof Meta) {
            $model->calendarConfigSet = true;
            $model->settingsConfigSet = true;
        } elseif (MetaSettings::ready() && ! in_array($attributes['data_type'] ?? $model->data_type, MetaSettings::PARAM_TYPES, true)) {
            // A column's drilldown is a param of its own (MetaSettings), saved once the column has an id.
            $model->pendingDrilldown = [is_array($config['drilldown'] ?? null) ? $config['drilldown'] : null];
            unset($config['drilldown']);
        }

        // An old label_field sets display_field; one set after json_config still wins.
        return [$key => $config === [] ? null : json_encode($config)] + $extra;
    }
}
