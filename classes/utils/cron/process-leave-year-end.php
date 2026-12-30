<?php

$projectRoot = dirname(__DIR__, 3);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $projectRoot;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$year = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT) : ((int)date('Y') - 1);
if (!$year || $year < 1 || $year >= 9999) {
    fwrite(STDERR, "Usage: php process-leave-year-end.php [year]\n");
    exit(2);
}

try {
    $connection = new DBController();
    $leaveRequests = new LeaveRequests();
    $yearStart = sprintf('%04d-01-01', $year);
    $yearEnd = sprintf('%04d-12-31', $year);
    $types = $connection->runQuery(
        "SELECT id, leave_type_name FROM tbl_leave_types
         WHERE REPLACE(REPLACE(REPLACE(UPPER(leave_type_name), ' ', ''), '-', ''), '_', '')
             IN ('CL', 'CASUAL', 'CASUALLEAVE', 'CASUALLEAVECL',
                 'SL', 'SICK', 'SICKLEAVE', 'SICKLEAVESL',
                 'MEDICAL', 'MEDICALLEAVE', 'MEDICALLEAVESL')"
    );
    if (!$types) {
        throw new RuntimeException('No Casual Leave or Sick Leave types were found.');
    }

    $employees = $connection->runQuery(
        'SELECT u.id AS user_id FROM tbl_employee e
         INNER JOIN tbl_users u ON u.id = e.user_id
         WHERE e.emp_status = 1'
    );
    $processed = 0;
    foreach ($employees as $employee) {
        foreach ($types as $type) {
            $query = 'SELECT start_date, end_date FROM tbl_leave_requests
                      WHERE user_id = ? AND leave_type = ? AND status = 17 AND is_active = 1
                        AND start_date <= ? AND end_date >= ?';
            $requests = $connection->runQuery($query, [$employee['user_id'], $type['id'], $yearEnd, $yearStart]);
            $usedDays = 0;
            foreach ($requests as $request) {
                $from = max($request['start_date'], $yearStart);
                $to = min($request['end_date'], $yearEnd);
                $usedDays += $leaveRequests->calculateWorkingLeaveDays(new DateTime($from), new DateTime($to));
            }

            $entitlement = 12;
            $expiredDays = max(0, $entitlement - $usedDays);
            $insert = 'INSERT IGNORE INTO tbl_leave_year_end_history
                       (user_id, leave_type, leave_year, entitlement_days, used_days, expired_days, carried_forward_days)
                       VALUES (?, ?, ?, ?, ?, ?, 0)';
            $connection->insert($insert, [
                $employee['user_id'], $type['id'], $year, $entitlement, $usedDays, $expiredDays
            ], 'Leave year-end history recorded');
            $processed++;
        }
    }

    fwrite(STDOUT, "Year-end processing complete for {$year}; {$processed} employee/type records checked. Existing records were left unchanged.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Year-end processing failed: ' . $e->getMessage() . "\n");
    exit(1);
}
