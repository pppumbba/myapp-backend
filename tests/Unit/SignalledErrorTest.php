<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\MetaDataController;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\TestCase;

class SignalledErrorTest extends TestCase
{
    private function queryException(string $state, string $message): QueryException
    {
        $pdo = new PDOException("SQLSTATE[{$state}]: {$message}");
        $pdo->errorInfo = [$state, 1644, $message];

        return new QueryException('mysql', 'INSERT INTO t VALUES (1)', [], $pdo);
    }

    public function test_a_trigger_refusal_reads_as_its_own_message(): void
    {
        $this->assertSame(
            'Ines is already booked 10:00–11:00 on Sat 5 Dec (Haircut). Pick another time or stylist.',
            MetaDataController::failure($this->queryException('45000', 'Ines is already booked 10:00–11:00 on Sat 5 Dec (Haircut). Pick another time or stylist.')),
        );
        $this->assertStringStartsWith('Something went wrong: ', MetaDataController::failure($this->queryException('23000', 'Duplicate entry')));
    }

    public function test_a_postgres_trigger_refusal_reads_without_its_error_prefix_and_context(): void
    {
        $this->assertSame(
            'This setting takes a whole number.',
            MetaDataController::failure($this->queryException('45000', "ERROR:  This setting takes a whole number.\nCONTEXT:  PL/pgSQL function config_user_value_check() line 6 at RAISE")),
        );
    }
}
