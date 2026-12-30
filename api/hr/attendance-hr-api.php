<?php
// HR attendance management.
// TODO: restrict this endpoint to HR users once the HR role is defined (same as the other HR APIs for now).
//
// GET    ?year=&month=&employee_id=            -> one employee's month (same shape as the employee API, with hr_can_mark)
// GET    ?type=grid&year=&month=[&office_location_id=&attendance_mode=&entity_id=]  -> all employees, one row each
// GET    ?export=true&year=&month=[filters]    -> Excel download
// GET    ?type=settings | ?type=week-off-rules
// POST   {employee_id, date | from_date+to_date, status, remarks?}   -> mark one day or a range
// POST   ?action=reopen {employee_id, year, month, comments?}        -> reopen an approved month
// POST   ?action=approve_selected|approve_all {employee_ids?, year, month, comments?}
// POST   ?action=reopen_selected|reopen_all {employee_ids?, year, month, comments?}
// POST   ?type=week-off-rules {day_of_week, weeks_of_month}
// PUT    ?type=settings {setting_key, setting_value}
// PUT    ?type=week-off-rules {id, day_of_week, weeks_of_month, is_active}
// DELETE ?type=week-off-rules&id=
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../classes/hr/Attendance.php';
require_once __DIR__ . '/../../classes/hr/AttendanceApproval.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/Logger.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../classes/utils/ExportExcelHelper.php';

authenticateJWT();

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
$logger = new Logger($debugMode, $logDir);

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];

$attendanceOb = new Attendance();
$approvalOb = new AttendanceApproval();
$auth = new UserLogin();
$userId = $auth->getUserIdFromJWT();
$username = $userId ? $userId : 'Guest user';
$module = 'Human Resource Management';

function respond($code, $body, $logger, $request)
{
    http_response_code($code);
    echo json_encode($body);
    $logger->logRequestAndResponse($request, $body);
}

function readYearMonth()
{
    $year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    $month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
    return ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) ? null : [$year, $month];
}

$type = $_GET['type'] ?? null;

try {
    switch ($method) {
        case 'GET':
            $logger->log('Received GET request for HR attendance', 'api', $module, $username);

            if ($type === 'settings') {
                rbacAuthorize('attendance.read.all');
                respond(200, $attendanceOb->getSettings($module, $username), $logger, $_GET);
                break;
            }
            if ($type === 'week-off-rules') {
                rbacAuthorize('attendance.read.all');
                respond(200, $attendanceOb->getWeekOffRules($module, $username), $logger, $_GET);
                break;
            }

            $period = readYearMonth();
            if ($period === null) {
                respond(400, ['error' => 'Invalid month or year format'], $logger, $_GET);
                break;
            }
            [$year, $month] = $period;
            $filters = [
                'office_location_id' => $_GET['office_location_id'] ?? null,
                'attendance_mode' => in_array($_GET['attendance_mode'] ?? '', ['SELF', 'HR'], true) ? $_GET['attendance_mode'] : null,
                'entity_id' => $_GET['entity_id'] ?? null,
            ];
            $rbac = rbacCurrent();
            $canReadAll = $rbac->can('attendance.read.all');
            if (!$canReadAll) {
                rbacAuthorize('attendance.approve.assigned');
                $filters['manager_email'] = $rbac->getEmail();
            }

            if (isset($_GET['export']) && $_GET['export'] === 'true') {
                $rows = $attendanceOb->getReportRows($year, $month, $filters, $module, $username);
                $exportHelper = new ExportExcelHelper(sprintf('Attendance-%04d-%02d', $year, $month));
                $exportHelper->generateExportFromRows($rows);
                break;
            }

            if ($type === 'grid') {
                $data = $attendanceOb->getMonthlyGrid($year, $month, $filters, $module, $username);
                respond(200, ['year' => $year, 'month' => $month, 'total' => count($data), 'data' => $data], $logger, $_GET);
                break;
            }

            if (!isset($_GET['employee_id']) || !is_numeric($_GET['employee_id'])) {
                respond(400, ['error' => 'employee_id is required'], $logger, $_GET);
                break;
            }
            $employee = $attendanceOb->getEmployeeById((int)$_GET['employee_id'], $module, $username);
            if (!$employee) {
                respond(404, ['error' => 'Employee not found'], $logger, $_GET);
                break;
            }
            rbacAuthorizeEmployee(
                (int)$employee['id'],
                'attendance.read.all',
                'attendance.approve.assigned'
            );
            respond(200, $attendanceOb->getMonthAttendance($employee, $year, $month, $module, $username), $logger, $_GET);
            break;

        case 'POST':
            $logger->log('Received POST request for HR attendance', 'api', $module, $username);

            $approvalAction = $_GET['action'] ?? null;
            if (in_array($approvalAction, ['approve_selected', 'approve_all', 'reopen_selected', 'reopen_all'], true)) {
                rbacAuthorize('attendance.approve.all');
                $year = filter_var($input['year'] ?? null, FILTER_VALIDATE_INT);
                $month = filter_var($input['month'] ?? null, FILTER_VALIDATE_INT);
                if ($year === false || $year < 2000 || $year > 2100 || $month === false || $month < 1 || $month > 12) {
                    respond(400, ['error' => 'A valid year and month are required'], $logger, $input);
                    break;
                }

                if (isset($input['comments']) && !is_string($input['comments'])) {
                    respond(400, ['error' => 'comments must be a string'], $logger, $input);
                    break;
                }
                $comments = isset($input['comments']) ? trim($input['comments']) : '';
                $isApprove = strpos($approvalAction, 'approve_') === 0;
                $isAll = substr($approvalAction, -4) === '_all';
                $approvalSettings = $attendanceOb->getSettingsMap($module, $username);
                $employeeIds = null;
                if (!$isAll) {
                    if (!isset($input['employee_ids']) || !is_array($input['employee_ids']) || empty($input['employee_ids'])) {
                        respond(400, ['error' => 'employee_ids must be a non-empty array of positive integers'], $logger, $input);
                        break;
                    }
                    if (count($input['employee_ids']) > 500) {
                        respond(400, ['error' => 'employee_ids must contain no more than 500 employees'], $logger, $input);
                        break;
                    }
                    if (array_keys($input['employee_ids']) !== range(0, count($input['employee_ids']) - 1)) {
                        respond(400, ['error' => 'employee_ids must be a non-empty array of positive integers'], $logger, $input);
                        break;
                    }
                    $employeeIds = [];
                    foreach ($input['employee_ids'] as $employeeId) {
                        if ((!is_int($employeeId) && !(is_string($employeeId) && ctype_digit($employeeId))) || (int)$employeeId < 1) {
                            respond(400, ['error' => 'employee_ids must be a non-empty array of positive integers'], $logger, $input);
                            break 2;
                        }
                        $employeeIds[] = (int)$employeeId;
                    }
                    $employeeIds = array_values(array_unique($employeeIds));
                }

                $blocked = [];
                if ($isApprove) {
                    $approvalOb->assertApprovalWindowOpen(
                        $year,
                        $month,
                        $approvalSettings['APPROVAL_DAY_OF_MONTH'],
                        $approvalSettings['APPROVAL_TIME']
                    );
                }

                $targetStatus = $isApprove ? 'P' : 'A';
                $approvalRows = $approvalOb->getEmployeeMonthApprovals(
                    $year,
                    $month,
                    $isAll ? $targetStatus : null,
                    $employeeIds,
                    $module,
                    $username
                );
                if ($isAll && empty($approvalRows)) {
                    $message = $isApprove
                        ? 'No pending attendance approvals found for this month'
                        : 'No approved attendance records found for this month';
                    respond(404, ['error' => $message], $logger, $input);
                    break;
                }

                $resultByEmployeeId = [];
                $eligibleRows = [];
                if ($isAll) {
                    foreach ($approvalRows as $approvalRow) {
                        $eligibleRows[] = $approvalRow;
                    }
                } else {
                    $rowsByEmployeeId = [];
                    foreach ($approvalRows as $approvalRow) {
                        $rowsByEmployeeId[(int)$approvalRow['employee_id']] = $approvalRow;
                    }
                    foreach ($employeeIds as $employeeId) {
                        $approvalRow = $rowsByEmployeeId[$employeeId] ?? null;
                        if (!$approvalRow) {
                            $resultByEmployeeId[$employeeId] = [
                                'employee_id' => $employeeId,
                                'status' => 'skipped',
                                'reason' => 'No attendance approval record exists for this employee and month.',
                            ];
                        } elseif ($approvalRow['status_code'] !== $targetStatus) {
                            $resultByEmployeeId[$employeeId] = [
                                'employee_id' => $employeeId,
                                'status' => 'skipped',
                                'reason' => $isApprove
                                    ? 'Only pending attendance can be approved.'
                                    : 'Only approved attendance can be reopened.',
                            ];
                        } else {
                            $eligibleRows[] = $approvalRow;
                        }
                    }
                }

                $snapshots = [];
                $eligibleEmployeeIds = [];
                foreach ($eligibleRows as $approvalRow) {
                    $employeeId = (int)$approvalRow['employee_id'];
                    if ($isApprove) {
                        $employee = $attendanceOb->getEmployeeById($employeeId, $module, $username);
                        if (!$employee) {
                            $resultByEmployeeId[$employeeId] = [
                                'employee_id' => $employeeId,
                                'status' => 'skipped',
                                'reason' => 'Employee record not found.',
                            ];
                            continue;
                        }
                        $monthData = $attendanceOb->getMonthAttendance($employee, $year, $month, $module, $username);
                        $snapshots[] = [
                            'approval_id' => (int)$approvalRow['id'],
                            'employee_id' => $employeeId,
                            'year' => $year,
                            'month' => $month,
                            'summary' => $monthData['summary'],
                        ];
                    } else {
                        $eligibleEmployeeIds[] = $employeeId;
                    }
                    $resultByEmployeeId[$employeeId] = [
                        'employee_id' => $employeeId,
                        'status' => 'processing',
                    ];
                }

                if ($isApprove) {
                    $approvedEmployeeIds = $approvalOb->approveForHr(
                        $snapshots,
                        $comments,
                        (int)$userId,
                        $year,
                        $month,
                        $approvalSettings['APPROVAL_DAY_OF_MONTH'],
                        $approvalSettings['APPROVAL_TIME'],
                        $module,
                        $username,
                        $blocked
                    );
                    $approvedMap = array_fill_keys($approvedEmployeeIds, true);
                    foreach ($eligibleRows as $approvalRow) {
                        $employeeId = (int)$approvalRow['employee_id'];
                        if (($resultByEmployeeId[$employeeId]['status'] ?? null) !== 'processing') {
                            continue;
                        }
                        $resultByEmployeeId[$employeeId]['status'] = isset($approvedMap[$employeeId]) ? 'approved' : 'skipped';
                        if (!isset($approvedMap[$employeeId])) {
                            $resultByEmployeeId[$employeeId]['reason'] = $blocked[$employeeId] ?? 'Attendance approval was already processed.';
                        }
                    }
                } else {
                    $reopenedEmployeeIds = $approvalOb->reopenMany(
                        $eligibleEmployeeIds,
                        $year,
                        $month,
                        $comments,
                        (int)$userId,
                        $module,
                        $username,
                        $blocked
                    );
                    $reopenedMap = array_fill_keys($reopenedEmployeeIds, true);
                    foreach ($eligibleEmployeeIds as $employeeId) {
                        $resultByEmployeeId[$employeeId]['status'] = isset($reopenedMap[$employeeId]) ? 'reopened' : 'skipped';
                        if (!isset($reopenedMap[$employeeId])) {
                            $resultByEmployeeId[$employeeId]['reason'] = $blocked[$employeeId] ?? 'Attendance was already reopened.';
                        }
                    }
                    foreach ($reopenedEmployeeIds as $employeeId) {
                        if (!isset($resultByEmployeeId[$employeeId])) {
                            $resultByEmployeeId[$employeeId] = [
                                'employee_id' => (int)$employeeId,
                                'status' => 'reopened',
                            ];
                        }
                    }
                }

                $results = array_values($resultByEmployeeId);
                $successStatus = $isApprove ? 'approved' : 'reopened';
                $successCount = count(array_filter($results, function ($result) use ($successStatus) {
                    return $result['status'] === $successStatus;
                }));
                $skippedCount = count($results) - $successCount;
                $actionLabel = $isApprove ? 'approved' : 'reopened';
                $scopeLabel = $isAll ? 'all eligible employees' : 'selected employees';
                respond(200, [
                    'message' => 'Attendance ' . $actionLabel . ' for ' . $scopeLabel,
                    $isApprove ? 'approved_count' : 'reopened_count' => $successCount,
                    'skipped_count' => $skippedCount,
                    'results' => $results,
                ], $logger, $input);
                break;
            }

            if ($type === 'week-off-rules') {
                rbacAuthorize('attendance.settings.manage');
                if (!isset($input['day_of_week'])) {
                    respond(400, ['error' => 'day_of_week is required'], $logger, $input);
                    break;
                }
                $id = $attendanceOb->addWeekOffRule($input['day_of_week'], $input['weeks_of_month'] ?? 'ALL', (int)$userId, $module, $username);
                respond(201, ['message' => 'Week-off rule added successfully', 'id' => (int)$id], $logger, $input);
                break;
            }

            if (!isset($input['employee_id']) || !is_numeric($input['employee_id'])) {
                respond(400, ['error' => 'employee_id is required'], $logger, $input);
                break;
            }
            rbacAuthorizeEmployee(
                (int)$input['employee_id'],
                'attendance.prepare',
                'attendance.edit.assigned'
            );
            $employee = $attendanceOb->getEmployeeById((int)$input['employee_id'], $module, $username);
            if (!$employee) {
                respond(404, ['error' => 'Employee not found'], $logger, $input);
                break;
            }

            if (($_GET['action'] ?? null) === 'reopen') {
                rbacAuthorize('attendance.approve.all');
                if (!isset($input['year'], $input['month'])) {
                    respond(400, ['error' => 'year and month are required'], $logger, $input);
                    break;
                }
                $reopened = $approvalOb->reopen($employee['id'], (int)$input['year'], (int)$input['month'], $input['comments'] ?? null, (int)$userId, $module, $username);
                if ($reopened) {
                    respond(200, ['message' => 'Attendance month reopened successfully'], $logger, $input);
                } else {
                    respond(400, ['error' => 'Only an approved month can be reopened'], $logger, $input);
                }
                break;
            }

            if (!isset($input['status'])) {
                respond(400, ['error' => 'status is required'], $logger, $input);
                break;
            }
            $token = $auth->getMicrosoftAccessToken();

            if (isset($input['from_date'], $input['to_date'])) {
                $result = $attendanceOb->markRange($employee, (string)$input['from_date'], (string)$input['to_date'], $input['status'], (int)$userId, $input['remarks'] ?? null, $token, $module, $username);
                respond(200, ['message' => 'Attendance updated', 'applied_dates' => $result['applied_dates'], 'skipped_dates' => $result['skipped_dates']], $logger, $input);
                break;
            }
            if (!isset($input['date'])) {
                respond(400, ['error' => 'date (or from_date and to_date) is required'], $logger, $input);
                break;
            }
            $result = $attendanceOb->markAttendance($employee, (string)$input['date'], $input['status'], 'HR', (int)$userId, $input['remarks'] ?? null, $token, $module, $username);
            respond(200, ['message' => 'Attendance saved successfully', 'attendance' => $result], $logger, $input);
            break;

        case 'PUT':
            $logger->log('Received PUT request for HR attendance', 'api', $module, $username);

            if ($type === 'settings') {
                rbacAuthorize('attendance.settings.manage');
                if (!isset($input['setting_key'], $input['setting_value'])) {
                    respond(400, ['error' => 'setting_key and setting_value are required'], $logger, $input);
                    break;
                }
                $attendanceOb->updateSetting($input['setting_key'], $input['setting_value'], (int)$userId, $module, $username);
                respond(200, ['message' => 'Setting updated successfully'], $logger, $input);
                break;
            }
            if ($type === 'week-off-rules') {
                rbacAuthorize('attendance.settings.manage');
                if (!isset($input['id'], $input['day_of_week']) || !is_numeric($input['id'])) {
                    respond(400, ['error' => 'id and day_of_week are required'], $logger, $input);
                    break;
                }
                $updated = $attendanceOb->updateWeekOffRule((int)$input['id'], $input['day_of_week'], $input['weeks_of_month'] ?? 'ALL', !isset($input['is_active']) || $input['is_active'], (int)$userId, $module, $username);
                respond($updated ? 200 : 404, $updated ? ['message' => 'Week-off rule updated successfully'] : ['error' => 'Week-off rule not found or unchanged'], $logger, $input);
                break;
            }
            respond(400, ['error' => 'type must be settings or week-off-rules'], $logger, $input);
            break;

        case 'DELETE':
            rbacAuthorize('attendance.settings.manage');
            $logger->log('Received DELETE request for HR attendance', 'api', $module, $username);
            if ($type !== 'week-off-rules' || !isset($_GET['id']) || !is_numeric($_GET['id'])) {
                respond(400, ['error' => 'type=week-off-rules and a numeric id are required'], $logger, $_GET);
                break;
            }
            $deleted = $attendanceOb->deleteWeekOffRule((int)$_GET['id'], $module, $username);
            respond($deleted ? 200 : 404, $deleted ? ['message' => 'Week-off rule deleted successfully'] : ['error' => 'Week-off rule not found'], $logger, $_GET);
            break;

        default:
            respond(405, ['error' => 'Method not allowed'], $logger, $input);
            break;
    }
} catch (PayrollInputLockedException | PayrollInputBusyException $e) {
    respond(409, ['error' => $e->getMessage()], $logger, $input);
} catch (InvalidArgumentException $e) {
    respond(400, ['error' => $e->getMessage()], $logger, $input);
} catch (PDOException $e) {
    $logger->log('HR attendance DB error: ' . $e->getMessage(), 'api', $module, $username);
    $message = $e->getCode() === '23000' ? 'Duplicate entry' : 'Database error';
    respond($e->getCode() === '23000' ? 409 : 500, ['error' => $message], $logger, $input);
} catch (Throwable $e) {
    $logger->log('HR attendance error: ' . $e->getMessage(), 'api', $module, $username);
    respond(500, ['error' => $e->getMessage() === 'No data available to export.' ? $e->getMessage() : 'Unexpected error'], $logger, $input);
}
