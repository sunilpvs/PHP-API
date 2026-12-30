<?php
// Employee self-service attendance.
// GET  /api/hr/attendance?year=2026&month=10   -> month calendar of the logged-in employee
// POST /api/hr/attendance                      -> {date, status: P|HD|A, remarks?} mark / modify own attendance
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../classes/hr/Attendance.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/Logger.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';

authenticateJWT();
rbacAuthorize('attendance.self');

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
$logger = new Logger($debugMode, $logDir);

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];

$attendanceOb = new Attendance();
$auth = new UserLogin();
$userId = $auth->getUserIdFromJWT();
$username = $userId ? $userId : 'Guest user';
$module = 'Human Resource Management';

$employee = $userId ? $attendanceOb->getEmployeeByUserId($userId, $module, $username) : null;
if (!$employee) {
    http_response_code(403);
    $error = ['error' => 'No employee record is linked to the logged-in user'];
    echo json_encode($error);
    $logger->logRequestAndResponse($input, $error);
    exit;
}

switch ($method) {
    case 'GET':
        $logger->log('Received GET request for attendance', 'api', $module, $username);
        $year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
        $month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            http_response_code(400);
            $error = ['error' => 'Invalid month or year format'];
            echo json_encode($error);
            $logger->logRequestAndResponse($_GET, $error);
            break;
        }

        $result = $attendanceOb->getMonthAttendance($employee, $year, $month, $module, $username);
        http_response_code(200);
        echo json_encode($result);
        $logger->logRequestAndResponse($_GET, $result);
        break;

    case 'POST':
        $logger->log('Received POST request for attendance', 'api', $module, $username);
        if (!isset($input['date'], $input['status'])) {
            http_response_code(400);
            $error = ['error' => 'date and status are required'];
            echo json_encode($error);
            $logger->logRequestAndResponse($input, $error);
            break;
        }

        try {
            $result = $attendanceOb->markAttendance(
                $employee,
                (string)$input['date'],
                $input['status'],
                'SELF',
                (int)$userId,
                $input['remarks'] ?? null,
                $auth->getMicrosoftAccessToken(),
                $module,
                $username
            );
            http_response_code(200);
            $response = ['message' => 'Attendance saved successfully', 'attendance' => $result];
            echo json_encode($response);
            $logger->logRequestAndResponse($input, $response);
        } catch (PayrollInputLockedException | PayrollInputBusyException $e) {
            http_response_code(409);
            $error = ['error' => $e->getMessage()];
            echo json_encode($error);
            $logger->logRequestAndResponse($input, $error);
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            $error = ['error' => $e->getMessage()];
            echo json_encode($error);
            $logger->logRequestAndResponse($input, $error);
        } catch (Throwable $e) {
            http_response_code(500);
            $error = ['error' => 'Failed to save attendance'];
            echo json_encode($error);
            $logger->log('Attendance save error: ' . $e->getMessage(), 'api', $module, $username);
            $logger->logRequestAndResponse($input, $error);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        break;
}
