<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The salon CRM's own lists (metas: 2026_12_04_000029), filled with what the website shows:
 *  - salon_services: name, menu category, usual length and price ("from" when it can be more);
 *  - salon_stylists: first name, title, studio, what they are best at.
 * Appointments keep the service and stylist by name, so renaming one here leaves old
 * appointments as they were; is_active takes one off the pick lists without losing history.
 */
return new class extends Migration
{
    /** [name, category, minutes, price, price is "from"] */
    private const SERVICES = [
        ['Haircut', 'Cuts', 60, 75, true],
        ['Clipper cut', 'Cuts', 30, 45, true],
        ['Fringe trim', 'Cuts', 15, 15, false],
        ['Children under 12', 'Cuts', 30, 35, false],
        ['Single process colour', 'Colour', 90, 110, true],
        ['Highlights', 'Colour', 120, 150, true],
        ['Full highlights', 'Colour', 150, 190, true],
        ['Balayage', 'Colour', 180, 240, true],
        ['Gloss', 'Colour', 30, 55, false],
        ['Blow-dry', 'Styling', 45, 55, false],
        ['Curls or waves', 'Styling', 45, 60, false],
        ['Updo or event styling', 'Styling', 75, 95, true],
        ['Bond repair treatment', 'Treatments', 20, 40, false],
        ['Scalp treatment', 'Treatments', 30, 45, false],
        ['Deep conditioning', 'Treatments', 20, 30, false],
        ['Not sure yet: a consultation', 'Other', 15, 0, false],
    ];

    /** [name, title, studio, best at] */
    private const STYLISTS = [
        ['Ines', 'Founder and senior stylist', 'Canal Street', 'Precision bobs'],
        ['Theo', 'Colour director', 'Canal Street', 'Blondes and balayage'],
        ['Marisol', 'Senior stylist', 'Hillside', 'Curly and coily hair'],
        ['Rowan', 'Stylist', 'Hillside', 'Short cuts and clipper work'],
        ['Priya', 'Colourist', 'Canal Street', 'Bold and fashion colour'],
        ['Calum', 'Stylist', 'Canal Street', 'Long layers'],
        ['Juno', 'Stylist', 'Hillside', 'Event styling and updos'],
        ['Dev', 'Colourist', 'Hillside', 'Grey blending'],
        ['Ada', 'Junior stylist', 'Both studios', 'Blow-dries and treatments'],
    ];

    public function up(): void
    {
        Schema::create('salon_services', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('category')->nullable();
            $table->unsignedSmallInteger('duration_min')->default(60);
            $table->decimal('price', 10, 2)->nullable();
            $table->boolean('price_from')->default(false);
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('salon_stylists', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('title')->nullable();
            $table->string('studio')->nullable();
            $table->string('specialty')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (self::SERVICES as $i => [$name, $category, $minutes, $price, $from]) {
            DB::table('salon_services')->insert([
                'name' => $name, 'category' => $category, 'duration_min' => $minutes, 'price' => $price, 'price_from' => $from,
                'sort_order' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (self::STYLISTS as $i => [$name, $title, $studio, $specialty]) {
            DB::table('salon_stylists')->insert([
                'name' => $name, 'title' => $title, 'studio' => $studio, 'specialty' => $specialty,
                'sort_order' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('salon_stylists');
        Schema::dropIfExists('salon_services');
    }
};
