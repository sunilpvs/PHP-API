<?php
// Manager monthly attendance approval. The approver is the manager stored on the approval record.
// GET  /api/hr/attendance-approval?status=P|A|R   -> requests assigned to the logged-in manager
// GET  /api/hr/attendance-approval?id=12                              -> the employee's month for review
// POST /api/hr/attendance-approval {action: approve|reject, id, comments?}
// POST /api/hr/attendance-approval {action: approve_all, year, month, comments?} -> approves all pending employees of that month
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../classes/hr/Attendance.php';
require_once __DIR__ . '/../../classes/hr/AttendanceApproval.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/Logger.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';

authenticateJWT();
rbacAuthorizeAny(['attendance.approve.assigned', 'attendance.approve.all']);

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
$email = $auth->getEmailFromJWT();
$module = 'Human Resource Management';

function respond($code, $body, $logger, $request)
{
    http_response_code($code);
    echo json_encode($body);
    $logger->logRequestAndResponse($request, $body);
}

try {
    $settings = $attendanceOb->getSettingsMap($module, $username);

    switch ($method) {
        case 'GET':
            $logger->log('Received GET request for attendance approval', 'api', $module, $username);

            if (isset($_GET['id'])) {
                $approval = is_numeric($_GET['id']) ? $approvalOb->getApprovalById((int)$_GET['id'], $module, $username) : null;
                if (!$approval || strcasecmp((string)$approval['approver_email'], $email) !== 0) {
                    respond(404, ['error' => 'Attendance approval request not found'], $logger, $_GET);
                    break;
                }
                $employee = $attendanceOb->getEmployeeById((int)$approval['employee_id'], $module, $username);
                $result = $attendanceOb->getMonthAttendance($employee, (int)$approval['year'], (int)$approval['month'], $module, $username);
                $result['can_approve'] = !$result['payslip_locked'] && $approval['status_code'] === 'P'
                    && $approvalOb->isApprovalWindowOpen(
                        (int)$approval['year'],
                        (int)$approval['month'],
                        $settings['APPROVAL_DAY_OF_MONTH'],
                        $settings['APPROVAL_TIME']
                    );
                respond(200, $result, $logger, $_GET);
                break;
            }

            $status = strtoupper($_GET['status'] ?? 'P');
            if (!in_array($status, ['P', 'A', 'R', 'PENDING', 'APPROVED', 'REJECTED'], true)) {
                respond(400, ['error' => 'status must be P, A, R, PENDING, APPROVED or REJECTED'], $logger, $_GET);
                break;
            }
            $rows = $approvalOb->getApprovalsForApprover($email, $status, $module, $username);
            $statusCode = in_array($status, ['PENDING', 'P'], true) ? 'P'
                : (in_array($status, ['APPROVED', 'A'], true) ? 'A' : 'R');
            foreach ($rows as &$row) {
                $row['payslip_locked'] = (bool)$row['payslip_locked'];
                $row['approvable_from'] = $approvalOb->getApprovableFrom((int)$row['year'], (int)$row['month'], $settings['APPROVAL_DAY_OF_MONTH']);
                $row['approvable_at'] = $approvalOb->getApprovableAt(
                    (int)$row['year'],
                    (int)$row['month'],
                    $settings['APPROVAL_DAY_OF_MONTH'],
                    $settings['APPROVAL_TIME']
                )->format('Y-m-d\TH:i:sP');
                $row['can_approve'] = !$row['payslip_locked'] && $statusCode === 'P'
                    && $approvalOb->isApprovalWindowOpen(
                        (int)$row['year'],
                        (int)$row['month'],
                        $settings['APPROVAL_DAY_OF_MONTH'],
                        $settings['APPROVAL_TIME']
                    );
            }
            unset($row);
            respond(200, ['total' => count($rows), 'data' => $rows], $logger, $_GET);
            break;

        case 'POST':
            $logger->log('Received POST request for attendance approval', 'api', $module, $username);
            $action = strtolower((string)($input['action'] ?? ''));

            if ($action === 'approve_all') {
                $year = isset($input['year']) && is_numeric($input['year']) ? (int)$input['year'] : 0;
                $month = isset($input['month']) && is_numeric($input['month']) ? (int)$input['month'] : 0;
                if ($year < 2000 || $month < 1 || $month > 12) {
                    respond(400, ['error' => 'A valid year and month are required'], $logger, $input);
                    break;
                }
                $comments = isset($input['comments']) ? trim((string)$input['comments']) : '';
                $pendingRows = $approvalOb->getApprovalsForApprover($email, 'P', $module, $username);
                $snapshots = [];
                foreach ($pendingRows as $row) {
                    if ((int)$row['year'] !== $year || (int)$row['month'] !== $month) {
                        continue;
                    }
                    $employee = $attendanceOb->getEmployeeById((int)$row['employee_id'], $module, $username);
                    if (!$employee) {
                        throw new RuntimeException('Employee record not found for attendance approval ID ' . (int)$row['id'] . '.');
                    }
                    $monthData = $attendanceOb->getMonthAttendance($employee, $year, $month, $module, $username);
                    $snapshots[(int)$row['id']] = [
                        'employee_id' => (int)$row['employee_id'],
                        'year' => $year,
                        'month' => $month,
                        'summary' => $monthData['summary'],
                    ];
                }
                $blocked = [];
                $count = $approvalOb->approveAll(
                    $email,
                    $year,
                    $month,
                    $comments,
                    (int)$userId,
                    $settings['APPROVAL_DAY_OF_MONTH'],
                    $module,
                    $username,
                    $settings['APPROVAL_TIME'],
                    $snapshots,
                    $blocked
                );
                if ($count === 0 && !$blocked) {
                    respond(404, ['error' => 'No pending attendance approvals found for this month'], $logger, $input);
                } else {
                    $skipped = [];
                    foreach ($blocked as $employeeId => $reason) {
                        $skipped[] = ['employee_id' => (int)$employeeId, 'status' => 'skipped', 'reason' => $reason];
                    }
                    respond(200, [
                        'message' => 'Attendance approval processed.',
                        'approved_count' => $count,
                        'skipped_count' => count($skipped),
                        'skipped' => $skipped,
                    ], $logger, $input);
                }
                break;
            }

            if (!in_array($action, ['approve', 'reject'], true) || !isset($input['id']) || !is_numeric($input['id'])) {
                respond(400, ['error' => 'action (approve or reject) and a numeric id are required'], $logger, $input);
                break;
            }
            $comments = isset($input['comments']) ? trim((string)$input['comments']) : '';

            if ($action === 'approve') {
                $approval = $approvalOb->getApprovalById((int)$input['id'], $module, $username);
                if (!$approval || strcasecmp((string)$approval['approver_email'], $email) !== 0) {
                    respond(404, ['error' => 'Attendance approval request not found for this approver'], $logger, $input);
                    break;
                }
                $employee = $attendanceOb->getEmployeeById((int)$approval['employee_id'], $module, $username);
                if (!$employee) {
                    throw new RuntimeException('Employee record not found for attendance approval ID ' . (int)$input['id'] . '.');
                }
                $monthData = $attendanceOb->getMonthAttendance(
                    $employee,
                    (int)$approval['year'],
                    (int)$approval['month'],
                    $module,
                    $username
                );
                $done = $approvalOb->approve(
                    (int)$input['id'],
                    $email,
                    $comments,
                    (int)$userId,
                    $settings['APPROVAL_DAY_OF_MONTH'],
                    $module,
                    $username,
                    $settings['APPROVAL_TIME'],
                    $monthData['summary']
                );
            } else {
                $done = $approvalOb->reject(
                    (int)$input['id'],
                    $email,
                    $comments,
                    (int)$userId,
                    $settings['APPROVAL_DAY_OF_MONTH'],
                    $module,
                    $username,
                    $settings['APPROVAL_TIME']
                );
            }
            if ($done) {
                respond(200, ['message' => 'Attendance ' . ($action === 'approve' ? 'approved' : 'rejected') . ' successfully'], $logger, $input);
            } else {
                respond(409, ['error' => 'Attendance approval was already processed'], $logger, $input);
            }
            break;

        default:
            respond(405, ['error' => 'Method not allowed'], $logger, $input);
            break;
    }
} catch (PayrollInputLockedException | PayrollInputBusyException $e) {
    respond(409, ['error' => $e->getMessage()], $logger, $input);
} catch (InvalidArgumentException $e) {
    respond(400, ['error' => $e->getMessage()], $logger, $input);
} catch (Throwable $e) {
    $logger->log('Attendance approval error: ' . $e->getMessage(), 'api', $module, $username);
    respond(500, ['error' => 'Unexpected error'], $logger, $input);
}
