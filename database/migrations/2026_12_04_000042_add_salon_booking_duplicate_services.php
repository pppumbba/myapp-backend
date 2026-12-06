<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New booking: a service picked twice in its lines is taken out again (the first line stays),
 * with a note saying which. Runs first in the form's event script, so the stylist check after it
 * sees the lines without the duplicates. Uses the removeLine(detail, i) script helper.
 */
return new class extends Migration
{
    private const FORM = 'salon_crm_booking_form';

    private const MARK = '// Duplicate services:';

    private const SCRIPT = <<<'JS'
        // Duplicate services: one client gets each service once, so a repeat line is taken out (the first stays).
        if (detail === 'lines') {
          const seen = new Set();
          const repeated = [];
          lines('lines').forEach((line, i) => {
            const service = String(line.service || '').trim();
            if (!service) return;
            if (seen.has(service)) repeated.push(i);
            else seen.add(service);
          });
          if (repeated.length) {
            const names = [...new Set(repeated.map((i) => line('lines', i).service))];
            // From the end, so the indexes still to go don't move.
            repeated.reverse().forEach((i) => removeLine('lines', i));
            message(`${names.join(', ')} ${names.length === 1 ? 'was' : 'were'} already in the lines, so the repeat was taken out.`);
          }
        }
        // End duplicate services.

        JS;

    public function up(): void
    {
        $script = DB::table('metas')->where('code', self::FORM)->value('event_expression_string');
        if ($script === null || str_contains($script, self::MARK)) {
            return;
        }

        DB::table('metas')->where('code', self::FORM)->update(['event_expression_string' => self::SCRIPT.$script]);
    }

    public function down(): void
    {
        $script = DB::table('metas')->where('code', self::FORM)->value('event_expression_string');
        if ($script === null) {
            return;
        }

        DB::table('metas')->where('code', self::FORM)->update(['event_expression_string' => str_replace(self::SCRIPT, '', $script)]);
    }
};
