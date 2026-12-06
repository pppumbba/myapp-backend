<?php

namespace Tests\Feature;

use App\Models\MetaParam;
use App\Support\DateLimit;
use App\Support\ParamRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Min/max on date, datetime and time params: now/today with offsets, {field}, fixed values. */
class DateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('dl_events', function ($table) {
            $table->id();
            $table->date('day')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->time('opens')->nullable();
        });
    }

    /** @return array<string, list<string>> errors by field */
    private function errors(array $values, ?int $id = null, string $prefix = ''): array
    {
        $params = collect([
            new MetaParam(['field_path' => 'day', 'param_name' => 'day', 'label_name' => 'Day', 'data_type' => 'date', 'min_value' => 'today+1', 'max_value' => '2099-12-31']),
            new MetaParam(['field_path' => 'starts_at', 'param_name' => 'starts_at', 'label_name' => 'Starts', 'data_type' => 'datetime', 'min_value' => 'now']),
            new MetaParam(['field_path' => 'ends_at', 'param_name' => 'ends_at', 'label_name' => 'Ends', 'data_type' => 'datetime', 'min_value' => '{starts_at}']),
            new MetaParam(['field_path' => 'opens', 'param_name' => 'opens', 'label_name' => 'Opens', 'data_type' => 'time', 'min_value' => '07:00', 'max_value' => '12:00']),
        ]);
        $params->each(fn ($p) => $p->is_required = false);
        $rules = ParamRules::for($params, 'dl_events', 'id', $id, $prefix);

        return Validator::make($values, $rules)->errors()->toArray();
    }

    public function test_now_and_today_with_an_offset_refuse_earlier_values(): void
    {
        $errors = $this->errors(['starts_at' => now()->subHour()->format('Y-m-d H:i:s'), 'day' => now()->toDateString()]);
        $this->assertSame(['Starts can’t be before now.'], $errors['starts_at']);
        $this->assertStringStartsWith('Day can’t be before ', $errors['day'][0]);

        $this->assertSame([], $this->errors(['starts_at' => now()->addHour()->format('Y-m-d\TH:i'), 'day' => now()->addDay()->toDateString()]));
    }

    public function test_another_field_and_fixed_values_limit_it(): void
    {
        $start = now()->addDay()->setTime(10, 0);
        $errors = $this->errors(['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->copy()->subMinutes(30)->format('Y-m-d H:i:s'), 'opens' => '13:30']);
        $this->assertSame(['Ends can’t be before Starts.'], $errors['ends_at']);
        $this->assertSame(['Opens can’t be after 12:00.'], $errors['opens']);
        $this->assertArrayNotHasKey('starts_at', $errors);
    }

    public function test_a_saved_record_keeps_a_value_now_has_moved_past_but_cannot_move_to_another(): void
    {
        $past = now()->subDays(3)->setTime(9, 0)->format('Y-m-d H:i:s');
        $id = DB::table('dl_events')->insertGetId(['starts_at' => $past]);

        $this->assertArrayNotHasKey('starts_at', $this->errors(['starts_at' => $past], $id));
        $this->assertArrayHasKey('starts_at', $this->errors(['starts_at' => now()->subDays(2)->format('Y-m-d H:i:s')], $id));
    }

    public function test_lines_compare_with_fields_of_the_same_line(): void
    {
        $start = now()->addDay()->setTime(10, 0);
        $errors = $this->errors(['lines' => [
            ['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->copy()->addHour()->format('Y-m-d H:i:s')],
            ['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->copy()->subHour()->format('Y-m-d H:i:s')],
        ]], null, 'lines.*.');

        $this->assertSame(['lines.1.ends_at'], array_keys($errors));
    }

    public function test_only_readable_limits_are_accepted(): void
    {
        foreach (['now', 'today', 'today+1', 'now+2h', 'now - 30min', 'today+1mo', '{starts_at}', '2026-01-01', '09:00', '', null] as $ok) {
            $this->assertTrue(DateLimit::readable($ok), "{$ok} should be readable");
        }
        foreach (['tomorrowish', 'now+2x', '{}'] as $bad) {
            $this->assertFalse(DateLimit::readable($bad), "{$bad} should not be readable");
        }
    }
}
