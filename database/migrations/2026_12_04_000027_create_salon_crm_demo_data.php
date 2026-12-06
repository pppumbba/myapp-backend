<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo clients and appointments for the salon CRM (fictional people, phone numbers in the 555
 * range), spread from six weeks ago to two weeks ahead of the day this runs, so Today, the
 * calendar and the dashboard have something to show. Demo appointments carry the note "demo"
 * and are removed again by down(), with the demo clients.
 */
return new class extends Migration
{
    private const CLIENTS = [
        ['Maya Okafor', '+1 555 0201', 'maya@example.test', 'Canal Street', 'Ines', 'Instagram', true, 'Fine, straight. Likes a blunt bob just above the jaw.', null],
        ['Leo Brandt', '+1 555 0202', 'leo@example.test', 'Hillside', 'Rowan', 'Walk-in', false, 'Short back and sides, number 2 clipper.', null],
        ['Sofia Reyes', '+1 555 0203', 'sofia@example.test', 'Hillside', 'Marisol', 'Referral', true, 'Type 3B curls, cut dry. No heat styling.', null],
        ['Hannah Kim', '+1 555 0204', 'hannah@example.test', 'Canal Street', 'Theo', 'Website', true, 'Balayage every 12 weeks, toner 9V.', 'Patch test done; no reaction.'],
        ['Omar Haddad', '+1 555 0205', 'omar@example.test', 'Canal Street', 'Calum', 'Phone', false, 'Long layers, keeps length.', null],
        ['Grace Liu', '+1 555 0206', 'grace@example.test', 'Hillside', 'Dev', 'Website', false, 'Blending grey at the temples.', 'Sensitive scalp: use the gentle lightener.'],
        ['Ellie Moss', '+1 555 0207', 'ellie@example.test', 'Canal Street', 'Priya', 'Instagram', true, 'Copper fashion colour, refreshes monthly.', null],
        ['Ravi Shah', '+1 555 0208', 'ravi@example.test', 'Hillside', 'Juno', 'Referral', false, 'Wedding in spring: trial updo booked.', null],
    ];

    /** [client index, days from today, hour, service, stylist, studio, minutes, price, status] */
    private const APPOINTMENTS = [
        [0, -40, 10, 'Haircut', 'Ines', 'Canal Street', 60, 75, 'completed'],
        [1, -35, 12, 'Clipper cut', 'Rowan', 'Hillside', 30, 45, 'completed'],
        [3, -33, 11, 'Balayage', 'Theo', 'Canal Street', 180, 240, 'completed'],
        [2, -28, 14, 'Haircut', 'Marisol', 'Hillside', 75, 85, 'completed'],
        [6, -26, 16, 'Single process colour', 'Priya', 'Canal Street', 90, 110, 'completed'],
        [4, -21, 15, 'Haircut', 'Calum', 'Canal Street', 60, 75, 'completed'],
        [1, -14, 12, 'Clipper cut', 'Rowan', 'Hillside', 30, 45, 'completed'],
        [5, -12, 11, 'Highlights', 'Dev', 'Hillside', 120, 150, 'completed'],
        [0, -10, 10, 'Fringe trim', 'Ines', 'Canal Street', 15, 15, 'completed'],
        [7, -8, 13, 'Updo or event styling', 'Juno', 'Hillside', 75, 95, 'no_show'],
        [6, -5, 17, 'Gloss', 'Priya', 'Canal Street', 30, 55, 'completed'],
        [2, -3, 14, 'Bond repair treatment', 'Ada', 'Hillside', 20, 40, 'completed'],
        [4, -2, 18, 'Blow-dry', 'Calum', 'Canal Street', 45, 55, 'cancelled'],
        [3, 0, 10, 'Gloss', 'Theo', 'Canal Street', 30, 55, 'confirmed'],
        [1, 0, 12, 'Clipper cut', 'Rowan', 'Hillside', 30, 45, 'confirmed'],
        [5, 0, 15, 'Scalp treatment', 'Dev', 'Hillside', 30, 45, 'requested'],
        [7, 3, 11, 'Updo or event styling', 'Juno', 'Hillside', 75, 95, 'confirmed'],
        [0, 6, 10, 'Haircut', 'Ines', 'Canal Street', 60, 75, 'requested'],
        [6, 9, 16, 'Single process colour', 'Priya', 'Canal Street', 90, 110, 'requested'],
        [2, 13, 14, 'Haircut', 'Marisol', 'Hillside', 75, 85, 'confirmed'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('salon_appointments') || DB::table('salon_appointments')->where('notes', 'like', 'demo%')->exists()) {
            return;
        }
        $today = Carbon::today();
        $ids = [];
        foreach (self::CLIENTS as $i => [$name, $phone, $email, $studio, $stylist, $source, $marketing, $hair, $allergies]) {
            $ids[$i] = DB::table('salon_clients')->insertGetId([
                'name' => $name, 'phone' => $phone, 'email' => $email, 'preferred_studio' => $studio, 'preferred_stylist' => $stylist,
                'source' => $source, 'marketing_ok' => $marketing, 'hair_notes' => $hair, 'allergies' => $allergies,
                'created_at' => $today->copy()->subDays(60 - $i * 6), 'updated_at' => now(),
            ]);
        }
        foreach (self::APPOINTMENTS as [$client, $days, $hour, $service, $stylist, $studio, $minutes, $price, $status]) {
            DB::table('salon_appointments')->insert([
                'client_id' => $ids[$client], 'service' => $service, 'stylist' => $stylist, 'studio' => $studio,
                'starts_at' => $today->copy()->addDays($days)->setTime($hour, 0), 'duration_min' => $minutes,
                'price' => $price, 'status' => $status, 'source' => $days < 0 ? 'phone' : 'website',
                'notes' => 'demo', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('salon_clients')) {
            return;
        }
        DB::table('salon_appointments')->where('notes', 'demo')->delete();
        DB::table('salon_clients')->whereIn('email', array_column(self::CLIENTS, 2))->delete();
    }
};
