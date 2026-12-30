<?php
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
	http_response_code(200);
	exit;
}

require_once __DIR__ . '/../../../classes/lms/LeaveBalance.php';
require_once __DIR__ . '/../../../classes/authentication/middle.php';
require_once __DIR__ . '/../../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../../classes/Logger.php';

authenticateLmsJWT();

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$auth = new UserLogin();
$email = $auth->getEmailFromJWT() ?: 'Guest';
$username = $auth->getUserIdFromJWT() ?: 'Guest user';
$module = 'Leave Management System';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
	http_response_code(405);
	echo json_encode(['error' => 'Method not allowed. Only GET requests are allowed.']);
	exit;
}

try {
	$leaveBalance = new LeaveBalance();
	$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');

	if ($year < 1) {
		http_response_code(400);
		echo json_encode(['error' => 'Year must be a valid positive number.']);
		exit;
	}

	// if type is all-employees, then check if the user is an HR admin. If yes, return all employees leave balances for the given year. If not, return 403 error.
	if (isset($_GET['type']) && $_GET['type'] === 'all-employees') {
		rbacAuthorize('leave.read.all');
		$data = $leaveBalance->getLeaveBalancesForAllEmployees($year, $module, $username);
		http_response_code(200);
		echo json_encode(['year' => $year, 'data' => $data]);
		exit;
	}

	if (isset($_GET['id'])) {
		if (!ctype_digit((string)$_GET['id']) || (int)$_GET['id'] < 1) {
			http_response_code(400);
			echo json_encode(['error' => 'Employee ID must be a valid positive number.']);
			exit;
		}

		$requestedEmployee = $leaveBalance->getLeaveBalanceForEmployee((int)$_GET['id'], $year, $module, $username);
		rbacAuthorizeEmployee((int)$_GET['id'], 'leave.read.all', 'leave.read.assigned', 'leave.self');
		if ($requestedEmployee === []) {
			http_response_code(404);
			echo json_encode(['error' => 'Leave balance was not found for this employee.']);
			exit;
		}
		$data = $requestedEmployee;
		http_response_code(200);
		echo json_encode(['year' => $year, 'employee_id' => (int)$_GET['id'], 'data' => $data]);
		exit;
	}

	if (isset($_GET['email'])) {
		$email = trim((string)$_GET['email']);
		if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			http_response_code(400);
			echo json_encode(['error' => 'A valid employee email is required.']);
			exit;
		}

		$userRow = (new DBController())->runSingle(
			'SELECT employee.id AS employee_id
			 FROM tbl_employee employee
			 INNER JOIN tbl_users users ON users.id = employee.user_id
			 WHERE users.email = ?
			 LIMIT 1',
			[$email]
		);
		if (!$userRow) {
			http_response_code(404);
			echo json_encode(['error' => 'Employee not found.']);
			exit;
		}
		rbacAuthorizeEmployee((int)$userRow['employee_id'], 'leave.read.all', 'leave.read.assigned', 'leave.self');

		$data = $leaveBalance->getLeaveBalanceByEmail($email, $year, $module, $username);
		http_response_code(200);
		echo json_encode(['year' => $year, 'employee_email' => $email, 'data' => $data]);
		exit;
	}

	rbacAuthorize('leave.self');
	$data = $leaveBalance->getLeaveBalanceByEmail($email, $year, $module, $username);
	http_response_code(200);
	echo json_encode(['year' => $year, 'data' => $data]);
} catch (Throwable $e) {
	$logger->log('Error retrieving leave balances: ' . $e->getMessage(), 'api', $module, $username);
	http_response_code(500);
	echo json_encode(['error' => 'Failed to retrieve leave balances.']);
}
