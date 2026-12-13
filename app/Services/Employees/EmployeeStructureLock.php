<?php

namespace App\Services\Employees;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

class EmployeeStructureLock
{
    private const NAME = 'eev_workforce_employee_structure_v1';

    public function run(Closure $operation): mixed
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() !== 0) {
            $lockState = $connection->selectOne(
                'SELECT IS_USED_LOCK(?) AS lock_owner, CONNECTION_ID() AS connection_id',
                [self::NAME],
            );

            if ((string) ($lockState->lock_owner ?? '') !== (string) ($lockState->connection_id ?? '')) {
                throw new LogicException('Employee structure mutations must use the active structure lock.');
            }

            return $operation();
        }

        $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [self::NAME]);

        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('Employee structure is busy; retry the operation.');
        }

        try {
            return $connection->transaction($operation, 5);
        } finally {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::NAME]);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
