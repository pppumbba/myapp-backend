<?php

use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New booking: "Add a whole category" above the service lines. Picking one adds a line for every
 * offered service in that category (form script fill() from salon_crm_services_grid, skipping
 * services already in the lines and dropping blank lines first), then the pick clears. It is
 * only a picker: salon_bookings has no column for it, so it is never saved.
 *
 * Also fixes the phone and email checks in the same script (000039), which had lost their
 * backslashes: /D/g counted letters as digits and the email pattern took any character for dots.
 */
return new class extends Migration
{
    private const FORM = 'salon_crm_booking_form';

    private const FIELD = 'add_category';

    private const CATEGORIES = ['Cuts', 'Colour', 'Styling', 'Treatments', 'Other'];

    private const MARK = '// Add a category:';

    private const SCRIPT = <<<'JS'
        // Add a category: every offered service in the picked category becomes a line (ones already there are skipped).
        if (field === 'add_category' && value) {
          lines('lines').map((l, i) => (String(l.service || '').trim() ? -1 : i)).filter((i) => i >= 0).reverse().forEach((i) => removeLine('lines', i));
          const added = await fill('salon_crm_services_grid', { category: value, is_active: 1 }, 'lines', { service: 'name', duration_min: 'duration_min', price: 'price' }, 'service');
          message(added ? `Added ${added} ${value} service${added === 1 ? '' : 's'}.` : `Every ${value} service is already in the lines.`);
          set('add_category', '');
          return;
        }
        // End add a category.

        JS;

    /** Broken check => fixed check, in the phone/email lookup block. */
    private const FIXES = [
        "typed.replace(/D/g, '').length >= 6 : /.+@.+..+/.test(typed)" => "typed.replace(/\\D/g, '').length >= 6 : /.+@.+\\..+/.test(typed)",
    ];

    public function up(): void
    {
        $form = Meta::where('code', self::FORM)->first();
        $lines = $form ? MetaParam::where('main_meta_id', $form->id)->where('field_path', 'lines')->first() : null;
        if (! $form || ! $lines) {
            return;
        }

        DB::transaction(function () use ($form, $lines) {
            if (! MetaParam::where('main_meta_id', $form->id)->where('field_path', self::FIELD)->exists()) {
                MetaParam::where('main_meta_id', $form->id)->whereNull('parent_id')->where('order_number', '>=', $lines->order_number)->increment('order_number');
                MetaParam::create([
                    'main_meta_id' => $form->id, 'order_number' => $lines->order_number, 'field_path' => self::FIELD, 'param_name' => self::FIELD,
                    'label_name' => 'Add a whole category', 'data_type' => 'string', 'is_show' => true, 'render_type' => 'select',
                    'json_config' => ['options' => self::CATEGORIES, 'group' => 'Services'],
                ]);
            }

            $script = (string) $form->event_expression_string;
            if (! str_contains($script, self::MARK)) {
                $script = self::SCRIPT.$script;
            }
            $form->update(['event_expression_string' => strtr($script, self::FIXES)]);
        });
    }

    public function down(): void
    {
        $form = Meta::where('code', self::FORM)->first();
        if (! $form) {
            return;
        }

        DB::transaction(function () use ($form) {
            $param = MetaParam::where('main_meta_id', $form->id)->where('field_path', self::FIELD)->first();
            if ($param) {
                $param->delete();
                MetaParam::where('main_meta_id', $form->id)->whereNull('parent_id')->where('order_number', '>', $param->order_number)->decrement('order_number');
            }
            $script = str_replace(self::SCRIPT, '', (string) $form->event_expression_string);
            $form->update(['event_expression_string' => strtr($script, array_flip(self::FIXES))]);
        });
    }
};
