<?php

namespace Tests\Unit;

use App\Models\MetaParam;
use App\Support\ParamRules;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ParamRulesTest extends TestCase
{
    public function test_a_time_param_takes_hours_and_minutes_with_or_without_seconds(): void
    {
        $param = new MetaParam(['field_path' => 'opens_at', 'param_name' => 'opens_at', 'data_type' => 'time', 'is_required' => false]);
        $rules = ParamRules::for(collect([$param]), 'shops', 'id');
        $passes = fn (?string $value) => Validator::make(['opens_at' => $value], $rules)->passes();

        foreach (['09:30', '23:59', '00:00:00', null] as $good) {
            $this->assertTrue($passes($good), "{$good} should pass");
        }
        foreach (['24:00', '9:30', '09:60', '2026-11-29 09:30', 'noon'] as $bad) {
            $this->assertFalse($passes($bad), "{$bad} should fail");
        }
    }
}
