<?php

class PayrollInputLockedException extends RuntimeException
{
}

class PayrollInputBusyException extends RuntimeException
{
}

class PayrollInputGuard
{
    public static function acquireEmployeeLock($connection, int $employeeId): string
    {
        $name = 'hr_payroll_input_' . $employeeId;
        $result = $connection->runSingle('SELECT GET_LOCK(?, 10) AS acquired', [$name]);
        if ((int)($result['acquired'] ?? 0) !== 1) {
            throw new PayrollInputBusyException('Payroll records are busy. Please retry.');
        }
        return $name;
    }

    public static function releaseEmployeeLock($connection, string $name): void
    {
        $result = $connection->runSingle('SELECT RELEASE_LOCK(?) AS released', [$name]);
        if ((int)($result['released'] ?? 0) !== 1) {
            throw new RuntimeException('Could not release the payroll operation lock.');
        }
    }

    public static function assertNoLockedPayslipFrom($connection, int $employeeId, string $effectiveFrom, string $component = 'salary components'): void
    {
        $row = $connection->runSingle(
            "SELECT payroll_period FROM hr_payslip
             WHERE employee_id = ? AND status = 'LOCKED'
               AND LAST_DAY(payroll_period) >= ?
             ORDER BY payroll_period LIMIT 1",
            [$employeeId, $effectiveFrom]
        );
        if ($row) {
            throw new PayrollInputLockedException(
                'Unlock the employee payslip for ' . $row['payroll_period'] . ' before changing ' . $component . '.'
            );
        }
    }

    public static function isMonthLocked($connection, int $employeeId, string $period): bool
    {
        $row = $connection->runSingle(
            "SELECT id FROM hr_payslip WHERE employee_id = ? AND payroll_period = ? AND status = 'LOCKED'",
            [$employeeId, $period]
        );
        return (bool)$row;
    }

    public static function assertMonthOpen($connection, int $employeeId, string $period, string $component): void
    {
        if (self::isMonthLocked($connection, $employeeId, $period)) {
            throw new PayrollInputLockedException(
                'Unlock the employee payslip for ' . $period . ' before changing ' . $component . '.'
            );
        }
    }
}
