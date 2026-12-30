<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/GraphAutoMailer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/GraphHelper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveBalance.php';

// At present leave requests are managed by user_id from tbl_users table
// it can be managed by employee_id from tbl_employee table in future if needed. For now, we will keep it simple and use user_id.
// We are checking the user id based on the email from tbl_users


// Status: 16 = Pending, 17 = Approved, 18 = Rejected, 19 = Cancelled.

// -- TABLE STRUCTURE FOR tbl_leave_requests
// CREATE TABLE tbl_leave_requests (
//     id INT PRIMARY KEY AUTO_INCREMENT,
//     leave_title VARCHAR(255) NOT NULL,
//     employee VARCHAR(255) NOT NULL,
//     email_of_employee VARCHAR(255),
//     user_id INT NOT NULL,
//     start_date DATE NOT NULL,
//     end_date DATE NOT NULL,
//     leave_type INT NOT NULL,
//     reason TEXT,
//     status INT NOT NULL,
//     is_active BOOLEAN DEFAULT TRUE,
//     admin_comments TEXT,
//     approver_name VARCHAR(255),
//     approver_email VARCHAR(255),
//     planned_leave_days DECIMAL(5, 2),
//     event_type VARCHAR(32),
//     event_date DATE,
//     expected_delivery_date DATE,
//     previous_children TINYINT UNSIGNED,
//     bereavement_relationship VARCHAR(50),
//     supporting_document_path VARCHAR(512),
//     is_paid_leave BOOLEAN,
//     document_verified BOOLEAN DEFAULT FALSE,
//     document_verified_by INT,
//     document_verified_at DATETIME,
//     balance_exception_required BOOLEAN DEFAULT FALSE,
//     balance_exception_authorized BOOLEAN DEFAULT FALSE,
//     balance_exception_authorized_by INT,
//     balance_exception_authorized_at DATETIME,
//     created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
//     created_by INT NOT NULL,
//     updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
//     updated_by INT NOT NULL
// );
class LeaveRequests
{
    private $conn;
    private $logger;
    private $graphHelper;
    private static $LEAVE_REQUEST_QUERY = 'SELECT lr.*, s.status AS status_name, lt.leave_type_name
        , CASE WHEN lr.supporting_document_path IS NULL THEN NULL
               ELSE CONCAT("/api/lms/leave/document.php?id=", lr.id) END AS supporting_document_url
        , latest_cr.id AS cancellation_request_id
        , latest_cr.status AS cancellation_status_code
        , latest_cr.manager_comments AS cancellation_manager_comments
        FROM tbl_leave_requests lr
        LEFT JOIN tbl_leave_types lt ON lr.leave_type = lt.id
        LEFT JOIN tbl_status s ON lr.status = s.id
        LEFT JOIN (
            SELECT cr.*
            FROM tbl_leave_cancellation_requests cr
            INNER JOIN (
                SELECT leave_request_id, MAX(id) AS id
                FROM tbl_leave_cancellation_requests
                GROUP BY leave_request_id
            ) latest ON latest.id = cr.id
        ) latest_cr ON latest_cr.leave_request_id = lr.id';

    public function __construct()
    {
        $this->conn = new DBController();
        $this->graphHelper = new GraphHelper();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $this->logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
    }

    private function normalizeLeaveRequest(array $leaveRequest)
    {
        $leaveRequest['status_id'] = isset($leaveRequest['status']) ? (int)$leaveRequest['status'] : null;
        $leaveRequest['leave_type_id'] = isset($leaveRequest['leave_type']) ? (int)$leaveRequest['leave_type'] : null;
        $leaveRequest['is_active'] = !empty($leaveRequest['is_active']);
        if (isset($leaveRequest['id'])) {
            $leaveRequest['leave_reference'] = self::formatReference('LR', $leaveRequest['id']);
        }
        if (isset($leaveRequest['cancellation_request_id']) && $leaveRequest['cancellation_request_id'] !== null) {
            $leaveRequest['cancellation_request_id'] = (int)$leaveRequest['cancellation_request_id'];
            $leaveRequest['cancellation_reference'] = self::formatReference('LC', $leaveRequest['cancellation_request_id']);
            $leaveRequest['cancellation_status_code'] = (int)$leaveRequest['cancellation_status_code'];
            $leaveRequest['cancellation_status'] = self::getCancellationStatusLabel($leaveRequest['cancellation_status_code']);
        } else {
            $leaveRequest['cancellation_reference'] = null;
            $leaveRequest['cancellation_status_code'] = null;
            $leaveRequest['cancellation_status'] = null;
        }
        return $leaveRequest;
    }

    private function normalizeLeaveRequests(array $leaveRequests)
    {
        return array_map(fn($leaveRequest) => $this->normalizeLeaveRequest($leaveRequest), $leaveRequests);
    }

    private static function formatReference($prefix, $id)
    {
        return sprintf('%s-%08d', $prefix, (int)$id);
    }

    private static function getCancellationStatusLabel($status)
    {
        $labels = [16 => 'Pending', 17 => 'Approved', 18 => 'Rejected'];
        return $labels[(int)$status] ?? 'Unknown';
    }

    private function normalizeCancellationRequests(array $requests)
    {
        foreach ($requests as &$request) {
            $request['cancellation_request_id'] = (int)$request['cancellation_request_id'];
            $request['leave_request_id'] = (int)$request['leave_request_id'];
            $request['cancellation_reference'] = self::formatReference('LC', $request['cancellation_request_id']);
            $request['leave_reference'] = self::formatReference('LR', $request['leave_request_id']);
            $request['cancellation_status_code'] = (int)$request['status'];
            $request['cancellation_status'] = self::getCancellationStatusLabel($request['cancellation_status_code']);
            $request['leave_status_code'] = isset($request['leave_status']) ? (int)$request['leave_status'] : null;
            $request['leave_status_name'] = $this->getLeaveStatusLabel($request['leave_status_code']);
        }
        unset($request);
        return $requests;
    }

    private function getLeaveStatusLabel($status)
    {
        $labels = [16 => 'Pending', 17 => 'Approved', 18 => 'Rejected', 19 => 'Cancelled'];
        return $labels[(int)$status] ?? 'Unknown';
    }

    private function addPagination(&$query, $limit, $offset)
    {
        if ($limit !== null) {
            $query .= ' LIMIT ' . (int)$limit;
        }
        if ($offset !== null) {
            $query .= ' OFFSET ' . (int)$offset;
        }
    }

    // TODO:
    // Get all leave balances for all employees for a given year. If no year is provided, it defaults to the current year.
    // for hr admin, it will return all employees leave balances for the given year. For other users, it will return only their own leave balance for the given year.
    public function getAllLeaveBalancesForAllEmployees($year = null, $module = 'Leave Management System', $username = 'System')
    {
        $leaveBalanceOb = new LeaveBalance();
        return $leaveBalanceOb->getLeaveBalancesForAllEmployees($year, $module, $username);
    }

    public function getManagerInfoForUser($authToken, $email, $module, $username)
    {
        $manager = $this->graphHelper->getManagerForUser($authToken, $email, $module, $username);
        return [
            'name' => $manager['displayName'] ?? 'Self-Approved',
            'email' => $manager['mail'] ?? null
        ];
    }

    public function createCancellationRequest($leaveRequestId, $userId, $employeeEmail, $reason, $createdBy, $module, $username)
    {
        $query = 'SELECT lr.id, lr.employee, lr.leave_title, lr.start_date, lr.end_date,
                         lr.planned_leave_days, lr.approver_name, lr.approver_email,
                         lt.leave_type_name
                  FROM tbl_leave_requests lr
                  LEFT JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                  WHERE lr.id = ? AND lr.user_id = ? AND lr.status = 17 AND lr.is_active = 1';
        $params = [$leaveRequestId, $userId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $leaveRequest = $this->conn->runSingle($query, $params);
        if (!$leaveRequest) {
            throw new InvalidArgumentException('Only an active approved leave request owned by the employee can be cancelled.');
        }

        $query = 'SELECT id FROM tbl_leave_cancellation_requests
                  WHERE leave_request_id = ? AND status = 16 LIMIT 1';
        $this->logger->logQuery($query, [$leaveRequestId], 'classes', $module, $username);
        if ($this->conn->runSingle($query, [$leaveRequestId])) {
            throw new InvalidArgumentException('A cancellation request is already pending for this leave request.');
        }

        if (empty($leaveRequest['approver_email'])) {
            throw new InvalidArgumentException('The leave request does not have a manager assigned for approval.');
        }

        $query = 'INSERT INTO tbl_leave_cancellation_requests
                  (leave_request_id, employee_user_id, employee_email, approver_email, reason, status, created_by, updated_by)
                  VALUES (?, ?, ?, ?, ?, 16, ?, ?)';
        $params = [$leaveRequestId, $userId, $employeeEmail, $leaveRequest['approver_email'], $reason, $createdBy, $createdBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $insertId = $this->conn->insert($query, $params);
        if ($insertId && $leaveRequest['approver_email']) {
            (new AutoMail())->sendInfoEmail(
                subject: "Leave Cancellation Request: {$leaveRequest['leave_title']}",
                greetings: "Hello {$leaveRequest['approver_name']},",
                name: 'SCBC HR Team',
                keyValueArray: [
                    'Employee' => $leaveRequest['employee'] ?: $employeeEmail,
                    'Leave Type' => $leaveRequest['leave_type_name'] ?? 'Leave',
                    'Leave Dates' => "{$leaveRequest['start_date']} to {$leaveRequest['end_date']}",
                    'Planned Leave Days' => $leaveRequest['planned_leave_days'],
                    'Cancellation Reason' => $reason
                ],
                to: [$leaveRequest['approver_email']], cc: [], bcc: []
            );
        }
        return (int)$insertId;
    }

    public function getCancellationRequestsByUserId($userId, $module, $username, $limit = null, $offset = null)
    {
        $query = 'SELECT cr.id AS cancellation_request_id, cr.leave_request_id, cr.reason,
                         cr.status, cr.manager_comments, cr.created_at, cr.updated_at,
                         lr.leave_title, lr.start_date, lr.end_date, lr.leave_type,
                         lt.leave_type_name, lr.planned_leave_days, lr.status AS leave_status,
                         lr.is_active, lr.approver_name, lr.approver_email
                  FROM tbl_leave_cancellation_requests cr
                  JOIN tbl_leave_requests lr ON lr.id = cr.leave_request_id
                  LEFT JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                  WHERE cr.employee_user_id = ? ORDER BY cr.created_at DESC';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, [$userId], 'classes', $module, $username);
        return $this->normalizeCancellationRequests($this->conn->runQuery($query, [$userId]));
    }

    private function fetchCancellationRequestsForApprover($email, $status, $module, $username, $limit, $offset)
    {
        $query = 'SELECT cr.id AS cancellation_request_id, cr.leave_request_id,
                         cr.employee_user_id, cr.employee_email, cr.reason,
                         concat(tc.f_name, " ", tc.l_name) AS employee_name,
                         cr.status, cr.manager_comments, cr.created_at, cr.updated_at,
                         lr.status AS leave_status, lr.leave_title, lr.start_date,
                         lr.end_date, lr.leave_type, lt.leave_type_name,
                         lr.planned_leave_days, lr.is_active, lr.approver_name,
                         lr.approver_email
                  FROM tbl_leave_cancellation_requests cr
                  JOIN tbl_leave_requests lr ON lr.id = cr.leave_request_id
                  LEFT JOIN tbl_contact tc
                    ON tc.email COLLATE utf8mb4_general_ci = cr.employee_email COLLATE utf8mb4_general_ci
                  LEFT JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                  WHERE LOWER(cr.approver_email) = LOWER(?)';
        $params = [$email];
        if ($status !== null) {
            $query .= ' AND cr.status = ?';
            $params[] = $status;
        }
        $query .= ' ORDER BY cr.created_at DESC, cr.id DESC';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->normalizeCancellationRequests($this->conn->runQuery($query, $params));
    }

    public function getCancellationRequestsForApproverEmail($email, $module, $username, $limit = null, $offset = null)
    {
        return $this->fetchCancellationRequestsForApprover($email, null, $module, $username, $limit, $offset);
    }

    public function getPendingCancellationRequestsForApproverEmail($email, $module, $username, $limit = null, $offset = null)
    {
        return $this->fetchCancellationRequestsForApprover($email, 16, $module, $username, $limit, $offset);
    }

    public function approveCancellationRequest($cancellationRequestId, $comments, $updatedBy, $approverEmail, $module, $username)
    {
        $detailsQuery = 'SELECT cr.reason, lr.employee, lr.email_of_employee, lr.leave_title,
                                lr.start_date, lr.end_date, lr.planned_leave_days,
                                lt.leave_type_name
                         FROM tbl_leave_cancellation_requests cr
                         JOIN tbl_leave_requests lr ON lr.id = cr.leave_request_id
                         LEFT JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                         WHERE cr.id = ? AND cr.approver_email = ? AND cr.status = 16
                           AND lr.status = 17 AND lr.is_active = 1';
        $detailsParams = [$cancellationRequestId, $approverEmail];
        $this->logger->logQuery($detailsQuery, $detailsParams, 'classes', $module, $username);
        $details = $this->conn->runSingle($detailsQuery, $detailsParams);
        if (!$details) {
            return false;
        }

        $query = 'UPDATE tbl_leave_requests lr
                  JOIN tbl_leave_cancellation_requests cr ON cr.leave_request_id = lr.id
                  SET lr.status = 19, lr.is_active = 0, lr.updated_by = ?,
                      cr.status = 17, cr.manager_comments = ?, cr.updated_by = ?
                  WHERE cr.id = ? AND cr.approver_email = ? AND cr.status = 16
                    AND lr.status = 17 AND lr.is_active = 1';
        $params = [$updatedBy, $comments, $updatedBy, $cancellationRequestId, $approverEmail];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $updated = $this->conn->update($query, $params) > 0;
        if ($updated && $details['email_of_employee']) {
            (new AutoMail())->sendInfoEmail(
                subject: "Leave Cancellation Approved: {$details['leave_title']}",
                greetings: "Hello {$details['employee']},",
                name: 'SCBC HR Team',
                keyValueArray: [
                    'Leave Type' => $details['leave_type_name'] ?? 'Leave',
                    'Leave Dates' => "{$details['start_date']} to {$details['end_date']}",
                    'Planned Leave Days' => $details['planned_leave_days'],
                    'Cancellation Reason' => $details['reason'],
                    'Manager Comments' => $comments ?: 'Cancellation approved.'
                ],
                to: [$details['email_of_employee']], cc: [$approverEmail], bcc: []
            );
        }
        return $updated;
    }

    public function rejectCancellationRequest($cancellationRequestId, $comments, $updatedBy, $approverEmail, $module, $username)
    {
        $detailsQuery = 'SELECT cr.reason, lr.employee, lr.email_of_employee, lr.leave_title,
                                lr.start_date, lr.end_date, lt.leave_type_name
                         FROM tbl_leave_cancellation_requests cr
                         JOIN tbl_leave_requests lr ON lr.id = cr.leave_request_id
                         LEFT JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                         WHERE cr.id = ? AND cr.approver_email = ? AND cr.status = 16';
        $detailsParams = [$cancellationRequestId, $approverEmail];
        $this->logger->logQuery($detailsQuery, $detailsParams, 'classes', $module, $username);
        $details = $this->conn->runSingle($detailsQuery, $detailsParams);
        if (!$details) {
            return false;
        }

        $query = 'UPDATE tbl_leave_cancellation_requests
                  SET status = 18, manager_comments = ?, updated_by = ?
                  WHERE id = ? AND approver_email = ? AND status = 16';
        $params = [$comments, $updatedBy, $cancellationRequestId, $approverEmail];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $updated = $this->conn->update($query, $params) > 0;
        if ($updated && $details['email_of_employee']) {
            (new AutoMail())->sendInfoEmail(
                subject: "Leave Cancellation Rejected: {$details['leave_title']}",
                greetings: "Hello {$details['employee']},",
                name: 'SCBC HR Team',
                keyValueArray: [
                    'Leave Type' => $details['leave_type_name'] ?? 'Leave',
                    'Leave Dates' => "{$details['start_date']} to {$details['end_date']}",
                    'Cancellation Reason' => $details['reason'],
                    'Manager Comments' => $comments ?: 'Cancellation rejected.'
                ],
                to: [$details['email_of_employee']], cc: [$approverEmail], bcc: []
            );
        }
        return $updated;
    }

    public function getLeaveRequestById($id, $module, $username, $limit = null, $offset = null)
    {
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE lr.id = ?';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, [$id], 'classes', $module, $username);
        $result = $this->conn->runQuery($query, [$id]);
        return isset($result[0]) ? $this->normalizeLeaveRequest($result[0]) : null;
    }

    public function getLeavesByUserId($userId, $module, $username, $limit = null, $offset = null)
    {
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE (lr.user_id = ? ) ORDER BY lr.created_at DESC';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, [$userId], 'classes', $module, $username);
        return $this->normalizeLeaveRequests($this->conn->runQuery($query, [$userId]));
    }

    public function getLeavesByStatusAndUserId($userId, $status, $module, $username, $limit = null, $offset = null)
    {
        if (!in_array((int)$status, [16, 17, 18, 19], true)) {
            return [];
        }
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE lr.user_id = ? AND lr.status = ? ORDER BY lr.created_at DESC';
        $this->addPagination($query, $limit, $offset);
        $params = [$userId, $status];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->normalizeLeaveRequests($this->conn->runQuery($query, $params));
    }

    public function getActiveLeavesByUserId($userId, $module, $username, $limit = null, $offset = null)
    {
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE lr.user_id = ? AND lr.status = 17 AND lr.is_active = 1 ORDER BY lr.start_date ASC';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, [$userId], 'classes', $module, $username);
        return $this->normalizeLeaveRequests($this->conn->runQuery($query, [$userId]));
    }

    private function getLeavesForApprover($approverEmail, $status, $module, $username, $limit, $offset)
    {
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE lr.approver_email = ?';
        $params = [$approverEmail];
        if ($status !== null) {
            $query .= ' AND lr.status = ?';
            $params[] = $status;
        }
        if ($status === 17) {
            $query .= ' AND lr.is_active = 1';
        }
        $query .= ' ORDER BY lr.created_at DESC';
        $this->addPagination($query, $limit, $offset);
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->normalizeLeaveRequests($this->conn->runQuery($query, $params));
    }

    public function getPendingLeavesForApproverEmail($email, $module, $username, $limit = null, $offset = null)
    {
        return $this->getLeavesForApprover($email, 16, $module, $username, $limit, $offset);
    }

    public function getApprovedLeavesForApproverEmail($email, $module, $username, $limit = null, $offset = null)
    {
        return $this->getLeavesForApprover($email, 17, $module, $username, $limit, $offset);
    }

    public function getRejectedLeavesForApproverEmail($email, $module, $username, $limit = null, $offset = null)
    {
        return $this->getLeavesForApprover($email, 18, $module, $username, $limit, $offset);
    }

    public function getLeaveReportByUserId($userId, $module, $username)
    {
        $query = 'SELECT COUNT(CASE WHEN status = 16 THEN 1 END) AS pending_count,
                         COUNT(CASE WHEN status = 17 THEN 1 END) AS approved_count,
                         COUNT(CASE WHEN status = 18 THEN 1 END) AS rejected_count,
                         COUNT(CASE WHEN status = 19 THEN 1 END) AS cancelled_count
                  FROM tbl_leave_requests WHERE user_id = ?';
        $this->logger->logQuery($query, [$userId], 'classes', $module, $username);
        return $this->conn->runSingle($query, [$userId]);
    }

    public function calculateLeaveBalance($email, $module, $username)
    {
        $leaveBalance = new LeaveBalance();
        return $leaveBalance->getLeaveBalanceByEmail($email, null, $module, $username);
    }

    public function hasDuplicateNewLeaveRequest($email, $startDate, $endDate, $module, $username)
    {
                $startDateString = $startDate instanceof DateTimeInterface ? $startDate->format('Y-m-d') : (string)$startDate;
                $endDateString = $endDate instanceof DateTimeInterface ? $endDate->format('Y-m-d') : (string)$endDate;
                $params = [$email, $endDateString, $startDateString];
                $query = 'SELECT 1 FROM tbl_leave_requests
                                    WHERE email_of_employee = ?
                                        AND start_date <= ?
                                        AND end_date >= ?
                                        AND (status = 16 OR (status = 17 AND is_active = 1))
                                    LIMIT 1';
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runSingle($query, $params) !== false;
    }

    private function getLeavePolicyCode($leaveType, $module, $username)
    {
        $query = 'SELECT leave_type_name FROM tbl_leave_types WHERE id = ?';
        $this->logger->logQuery($query, [$leaveType], 'classes', $module, $username);
        $row = $this->conn->runSingle($query, [$leaveType]);
        if (!$row) {
            throw new InvalidArgumentException('The selected leave type does not exist.');
        }

        $name = strtoupper(preg_replace('/[^A-Z0-9]/', '', $row['leave_type_name']));
        $aliases = [
            'CL' => ['CL', 'CASUAL', 'CASUALLEAVE', 'CASUALLEAVECL'],
            'SL' => ['SL', 'SICK', 'SICKLEAVE', 'SICKLEAVESL', 'MEDICAL', 'MEDICALLEAVE', 'MEDICALLEAVESL'],
            'AL' => ['AL', 'ANNUAL', 'ANNUALLEAVE', 'ANNUALLEAVEAL'],
            'ML' => ['ML', 'MATERNITY', 'MATERNITYLEAVE', 'MATERNITYLEAVEML'],
            'PL' => ['PL', 'PATERNITY', 'PATERNITYLEAVE', 'PATERNITYLEAVEPL'],
            'BL' => ['BL', 'BEREAVEMENT', 'BEREAVEMENTLEAVE', 'BEREAVEMENTLEAVEBL']
        ];
        foreach ($aliases as $code => $names) {
            if (in_array($name, $names, true)) {
                return $code;
            }
        }
        return null;
    }

    public function calculateWorkingLeaveDays(DateTimeInterface $startDate, DateTimeInterface $endDate)
    {
        $from = new DateTime($startDate->format('Y-m-d'));
        $to = new DateTime($endDate->format('Y-m-d'));
        $query = 'SELECT DISTINCT holiday_date FROM hr_holiday_calendar WHERE holiday_date BETWEEN ? AND ?';
        $holidayParams = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        $this->logger->logQuery($query, $holidayParams, 'classes', 'Leave Management System');
        $holidays = [];
        foreach ($this->conn->runQuery($query, $holidayParams) as $holiday) {
            $holidays[$holiday['holiday_date']] = true;
        }

        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
        $weekendDays = array_map('trim', explode(',', $config['excluded-weekends']['days'] ?? 'Saturday'));
        $weekendWeeks = array_map('intval', array_map('trim', explode(',', $config['excluded-weekends']['weeks'] ?? '1,2,3,4,5')));
        $days = 0;
        while ($from <= $to) {
            $weekday = $from->format('l');
            $isWeekend = $weekday === 'Sunday';
            if ($weekday === 'Saturday' && in_array('Saturday', $weekendDays, true)) {
                $occurrence = (int)ceil((int)$from->format('j') / 7);
                $isWeekend = in_array($occurrence, $weekendWeeks, true);
            } elseif ($weekday !== 'Saturday' && in_array($weekday, $weekendDays, true)) {
                $isWeekend = true;
            }
            if (!$isWeekend && !isset($holidays[$from->format('Y-m-d')])) {
                $days++;
            }
            $from->modify('+1 day');
        }
        return $days;
    }

    private function getAnnualLeaveUsage($userId, $leaveType, $year, $module, $username)
    {
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);
        $query = 'SELECT start_date, end_date FROM tbl_leave_requests
                  WHERE user_id = ? AND leave_type = ? AND status IN (16, 17) AND is_active = 1
                    AND start_date <= ? AND end_date >= ?';
        $params = [$userId, $leaveType, $yearEnd, $yearStart];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $usage = 0;
        foreach ($this->conn->runQuery($query, $params) as $request) {
            $from = max($request['start_date'], $yearStart);
            $to = min($request['end_date'], $yearEnd);
            $usage += $this->calculateWorkingLeaveDays(new DateTime($from), new DateTime($to));
        }
        return $usage;
    }

    private function storeLeaveDocument(array $file, $userId)
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('A valid supporting document upload is required.');
        }
        if ((int)$file['size'] < 1 || (int)$file['size'] > 10485760) {
            throw new InvalidArgumentException('Supporting documents must be no larger than 10 MB.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
        if (!isset($extensions[$mimeType])) {
            throw new InvalidArgumentException('Supporting documents must be PDF, JPG, or PNG files.');
        }

        $relativeDirectory = 'lms/documents/' . (int)$userId;
        $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the employee document directory.');
        }
        $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
        $target = $directory . DIRECTORY_SEPARATOR . $fileName;
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            throw new RuntimeException('Unable to store the supporting document.');
        }
        return $relativeDirectory . '/' . $fileName;
    }

    private function validatePolicyRequest($policyCode, array $policyData, array $employee, $userId, $leaveType, $startDate, $endDate, $plannedDays, $module, $username)
    {
        $eventType = strtoupper(trim((string)($policyData['eventType'] ?? '')));
        $eventDate = $policyData['eventDate'] ?? null;
        $expectedDate = $policyData['expectedDeliveryDate'] ?? null;
        $previousChildren = $policyData['previousChildren'] ?? null;
        $relationship = trim((string)($policyData['relationship'] ?? ''));
        $documentRequired = false;
        $balanceExceptionRequired = false;

        if ($policyCode === 'CL' || $policyCode === 'SL') {
            if ($startDate->format('Y') !== $endDate->format('Y')) {
                $cursor = new DateTime($startDate->format('Y-m-d'));
                while ($cursor <= $endDate) {
                    $year = (int)$cursor->format('Y');
                    $yearEnd = new DateTime(sprintf('%04d-12-31', $year));
                    $segmentEnd = $yearEnd < $endDate ? $yearEnd : $endDate;
                    $segmentStart = $cursor;
                    $requested = $this->calculateWorkingLeaveDays($segmentStart, $segmentEnd);
                    $used = $this->getAnnualLeaveUsage($userId, $leaveType, $year, $module, $username);
                    if ($used + $requested > 12) {
                        $balanceExceptionRequired = true;
                    }
                    $cursor = (clone $segmentEnd)->modify('+1 day');
                }
            } else {
                $year = (int)$startDate->format('Y');
                $used = $this->getAnnualLeaveUsage($userId, $leaveType, $year, $module, $username);
                if ($used + $plannedDays > 12) {
                    $balanceExceptionRequired = true;
                }
            }
            $documentRequired = $policyCode === 'SL' && $plannedDays > 3;
        } elseif ($policyCode === 'ML') {
            $eventType = $eventType ?: 'MATERNITY_BIRTH';
            if (!in_array($eventType, ['MATERNITY_BIRTH', 'MATERNITY_MISCARRIAGE', 'MATERNITY_TERMINATION'], true)) {
                throw new InvalidArgumentException('Maternity event type must be birth, miscarriage, or termination.');
            }
            $eligibilityDate = $eventType === 'MATERNITY_BIRTH' ? $expectedDate : $eventDate;
            if (!$eligibilityDate || empty($employee['join_date'])) {
                throw new InvalidArgumentException('Employee service dates and the maternity event date are required to validate maternity leave eligibility.');
            }
            $eligibilityReference = new DateTime($eligibilityDate);
            $serviceWindowStart = (clone $eligibilityReference)->modify('-12 months');
            $serviceStart = new DateTime(max($employee['join_date'], $serviceWindowStart->format('Y-m-d')));
            $serviceDays = $serviceStart <= $eligibilityReference
                ? $serviceStart->diff($eligibilityReference)->days + 1
                : 0;
            if ($serviceDays < 80) {
                throw new InvalidArgumentException('Maternity leave requires at least 80 days of service in the 12 months before the event date.');
            }
            if ($eventType === 'MATERNITY_BIRTH') {
                $previousChildrenCount = filter_var($previousChildren, FILTER_VALIDATE_INT);
                if (!$expectedDate || $previousChildrenCount === false || $previousChildrenCount < 0 || $previousChildrenCount > 255) {
                    throw new InvalidArgumentException('Expected delivery date and number of previous children are required for birth-related maternity leave.');
                }
                $maximumDays = $previousChildrenCount >= 2 ? 84 : 182;
                $latestStart = (new DateTime($expectedDate))->modify('-8 weeks');
                if ($startDate < $latestStart) {
                    throw new InvalidArgumentException('Maternity leave cannot begin more than 8 weeks before the expected delivery date.');
                }
            } else {
                if (!$eventDate) {
                    throw new InvalidArgumentException('The miscarriage or termination date is required.');
                }
                $maximumDays = 42;
            }
            $calendarDays = $startDate->diff($endDate)->days + 1;
            if ($calendarDays > $maximumDays) {
                throw new InvalidArgumentException('The requested maternity leave exceeds the entitlement for this event.');
            }
            $documentRequired = true;
        } elseif ($policyCode === 'PL') {
            $eventType = $eventType ?: 'PATERNITY_BIRTH';
            if (!in_array($eventType, ['PATERNITY_BIRTH', 'PATERNITY_ADOPTION'], true) || !$eventDate) {
                throw new InvalidArgumentException('Paternity leave requires a birth or adoption event and its date.');
            }
            $event = new DateTime($eventDate);
            $lastEligibleDay = (clone $event)->modify('+30 days');
            if ($startDate < $event || $startDate > $lastEligibleDay) {
                throw new InvalidArgumentException('Paternity leave must start within 30 days following the birth or adoption.');
            }
            if (empty($employee['join_date']) || $startDate <= (new DateTime($employee['join_date']))->modify('+1 year')) {
                throw new InvalidArgumentException('Paternity leave requires more than one year of continuous service.');
            }
            if ($plannedDays > 3) {
                throw new InvalidArgumentException('Paternity leave is limited to 3 working days per event.');
            }
            $query = 'SELECT COUNT(*) AS total FROM tbl_leave_requests
                      WHERE user_id = ? AND leave_type = ? AND status IN (16, 17, 19)';
            $params = [$userId, $leaveType];
            $this->logger->logQuery($query, $params, 'classes', $module, $username);
            if ((int)($this->conn->runSingle($query, $params)['total'] ?? 0) >= 2) {
                throw new InvalidArgumentException('Paternity leave is limited to two events during the employee’s tenure.');
            }
            $documentRequired = true;
        } elseif ($policyCode === 'BL') {
            $relationships = [
                'PARENT' => 'Parent', 'PARENTS' => 'Parent',
                'SIBLING' => 'Sibling', 'SIBLINGS' => 'Sibling',
                'SPOUSE' => 'Spouse',
                'CHILD' => 'Child', 'CHILDREN' => 'Child'
            ];
            $normalizedRelationship = strtoupper(trim($relationship));
            if (!isset($relationships[$normalizedRelationship])) {
                throw new InvalidArgumentException('Bereavement leave is available only for a parent, sibling, spouse, or child.');
            }
            $relationship = $relationships[$normalizedRelationship];
            if ($startDate->diff($endDate)->days + 1 > 11) {
                throw new InvalidArgumentException('Bereavement leave for a first-degree relative is limited to 11 continuous calendar days.');
            }
            $eventType = 'BEREAVEMENT';
            $plannedDays = $startDate->diff($endDate)->days + 1;
        }

        if ($documentRequired && empty($policyData['supportingDocument'])) {
            throw new InvalidArgumentException('A supporting document is required for this leave request.');
        }

        return [
            'eventType' => $eventType ?: null,
            'eventDate' => $eventDate ?: null,
            'expectedDeliveryDate' => $expectedDate ?: null,
            'previousChildren' => isset($previousChildrenCount) ? $previousChildrenCount : null,
            'relationship' => $relationship ?: null,
            'documentRequired' => $documentRequired,
            'balanceExceptionRequired' => $balanceExceptionRequired
        ];
    }

    public function getLeaveDocumentPath($requestId, $email, $module, $username)
    {
        $query = 'SELECT supporting_document_path FROM tbl_leave_requests
                  WHERE id = ? AND (LOWER(email_of_employee) = LOWER(?) OR LOWER(approver_email) = LOWER(?))
                    AND supporting_document_path IS NOT NULL';
        $params = [$requestId, $email, $email];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $request = $this->conn->runSingle($query, $params);
        return $request['supporting_document_path'] ?? null;
    }

    public function createNewLeaveRequest($authToken, $title, $employeeEmail, $startDate, $endDate, $leaveType, $reason, $createdBy, $module, $username, array $policyData = [])
    {
        $start = $startDate->format('Y-m-d');
        $end = $endDate->format('Y-m-d');
        $userQuery = 'SELECT tu.id, te.id AS employee_id, CONCAT(tc.f_name, " ", tc.l_name) AS employee,
                             tc.join_date, tc.exit_date
                      FROM tbl_users tu
                      JOIN tbl_contact tc ON tu.contact_id = tc.id
                      LEFT JOIN tbl_employee te ON te.user_id = tu.id
                      WHERE tu.email = ?';
        $user = $this->conn->runSingle($userQuery, [$employeeEmail]);
        $userId = $user['id'] ?? null;
        $employeeId = $user['employee_id'] ?? null;
        $employee = $user['employee'] ?? null;
        if (!$userId) {
            throw new InvalidArgumentException('The employee account could not be found.');
        }
        $policyCode = $this->getLeavePolicyCode($leaveType, $module, $username);
        $manager = $this->getManagerInfoForUser($authToken, $employeeEmail, $module, $username);
        $approverName = $manager['name'];
        $approverEmail = $manager['email'];
        if (!$approverEmail) {
            $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
            $approverName = $config['leave-management']['FALLBACK_APPROVER_NAME'] ?? 'HR Team';
            $approverEmail = $config['leave-management']['FALLBACK_APPROVER_EMAIL'] ?? null;
        }
        if (in_array($policyCode, ['ML', 'BL'], true)) {
            $plannedDays = $startDate->diff($endDate)->days + 1;
        } elseif (in_array($policyCode, ['CL', 'SL', 'PL'], true)) {
            $plannedDays = $this->calculateWorkingLeaveDays($startDate, $endDate);
        } else {
            $plannedDays = $this->calculateActualLeaveDays($authToken, $startDate, $endDate);
        }
        if (!in_array($policyCode, ['CL', 'SL', 'ML', 'PL', 'BL'], true)) {
            $remainingLeavesForType = $this->getActiveLeavesCountForUserWithLeaveType($userId, $leaveType, $module, $username);
            if ($plannedDays > $remainingLeavesForType) {
                throw new InvalidArgumentException('You have requested more leave days than your active leave balance for the given leave type.');
            }
        }

        if (isset($policyData['supportingDocument']['error'])
            && $policyData['supportingDocument']['error'] === UPLOAD_ERR_NO_FILE) {
            $policyData['supportingDocument'] = null;
        }
        $validatedPolicy = $this->validatePolicyRequest(
            $policyCode, $policyData, $user, $userId, $leaveType, $startDate, $endDate, $plannedDays, $module, $username
        );

        $documentPath = null;
        if (is_array($policyData['supportingDocument'] ?? null)) {
            if (!$employeeId) {
                throw new InvalidArgumentException('An employee record is required before uploading leave documents.');
            }
            $documentPath = $this->storeLeaveDocument($policyData['supportingDocument'], $employeeId);
        }

        $query = 'INSERT INTO tbl_leave_requests
            (leave_title, employee, email_of_employee, user_id, start_date, end_date, leave_type, reason,
             status, approver_name, approver_email, planned_leave_days, event_type, event_date,
             expected_delivery_date, previous_children, bereavement_relationship, supporting_document_path,
             is_paid_leave, balance_exception_required, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 16, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $isPaidLeave = in_array($policyCode, ['ML', 'PL', 'BL'], true) ? 1 : null;
        $params = [$title, $employee, $employeeEmail, $userId, $start, $end, $leaveType, $reason,
            $approverName, $approverEmail, $plannedDays, $validatedPolicy['eventType'], $validatedPolicy['eventDate'],
            $validatedPolicy['expectedDeliveryDate'], $validatedPolicy['previousChildren'], $validatedPolicy['relationship'],
            $documentPath, $isPaidLeave, (int)$validatedPolicy['balanceExceptionRequired'], $createdBy, $createdBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        try {
            $insertId = $this->conn->insert($query, $params);
        } catch (Throwable $e) {
            if ($documentPath !== null) {
                $storedPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $documentPath);
                if (is_file($storedPath)) {
                    unlink($storedPath);
                }
            }
            throw $e;
        }
        if ($insertId && $approverEmail) {
            $mailer = new AutoMail();
            $mailer->sendInfoEmail(
                subject: "New Leave Request: {$title}",
                greetings: "Hello {$approverName},",
                name: 'SCBC HR Team',
                keyValueArray: ['Message' => "A new leave request titled '{$title}' has been created by {$employee} from {$start} to {$end}.", 'Planned Leave Days' => $plannedDays],
                to: [$approverEmail], cc: [], bcc: []
            );
        }
        return (int)$insertId;
    }

    public function getLeaveRequestByIdForApprover($id, $email, $module, $username)
    {
        $query = self::$LEAVE_REQUEST_QUERY . ' WHERE lr.id = ? AND lr.approver_email = ?';
        $params = [$id, $email];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $result = $this->conn->runQuery($query, $params);
        return isset($result[0]) ? $this->normalizeLeaveRequest($result[0]) : null;
    }

    public function getLeaveRequestByIdForOwnerOrApprover($id, $userId, $email, $module, $username)
    {
        $query = self::$LEAVE_REQUEST_QUERY . '
                  WHERE lr.id = ?
                    AND (lr.user_id = ? OR LOWER(lr.approver_email) = LOWER(?))';
        $params = [$id, $userId, $email];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $result = $this->conn->runQuery($query, $params);
        return isset($result[0]) ? $this->normalizeLeaveRequest($result[0]) : null;
    }

    public function approveLeaveRequest($id, $comments, $updatedBy, $module, $username, $approverEmail = null)
    {
        $userId = $this->getUserIdByLeaveRequestId($id, $module, $username);
        if (!$userId) {
            return false;
        }
        $request = $this->getLeaveRequestByIdForApprover($id, $approverEmail, $module, $username);
        if (!$request || (int)$request['status'] !== 16) {
            return false;
        }
        if (!empty($request['balance_exception_required']) && trim((string)$comments) === '') {
            throw new InvalidArgumentException('Manager comments are required to authorize a casual or sick leave balance exception.');
        }
        if (in_array($request['event_type'] ?? '', ['PATERNITY_BIRTH', 'PATERNITY_ADOPTION'], true)) {
            $query = 'SELECT COUNT(*) AS total FROM tbl_leave_requests
                      WHERE user_id = ? AND leave_type = ? AND id <> ? AND status IN (17, 19)';
            $params = [$userId, $request['leave_type'], $id];
            $this->logger->logQuery($query, $params, 'classes', $module, $username);
            if ((int)($this->conn->runSingle($query, $params)['total'] ?? 0) >= 2) {
                throw new InvalidArgumentException('The employee has already used the maximum two paternity leave events.');
            }
        }
        $oldActiveLeave = $this->getActiveLeaveForUserWithOverlappingDates($request, $userId, $module, $username);
        // If there's an existing active leave for the user, we need to deactivate it before approving the new one. This ensures that only one leave is active at a time for a user.
        if ($oldActiveLeave) {
            $query = 'UPDATE tbl_leave_requests SET status = 19, is_active = 0, updated_by = ? WHERE id = ? AND is_active = 1';
            $params = [$updatedBy, $oldActiveLeave['id']];
            $this->logger->logQuery($query, $params, 'classes', $module, $username);
            $updated = $this->conn->update($query, $params);
            if ($updated && $oldActiveLeave['approver_email']) {
                (new AutoMail())->sendInfoEmail(
                    subject: "Previous Leave Request Deactivated: {$oldActiveLeave['leave_title']}",
                    greetings: "Hello {$oldActiveLeave['employee']},",
                    name: 'SCBC HR Team',
                    keyValueArray: ['Message' => "Your previous leave request from {$oldActiveLeave['start_date']} to {$oldActiveLeave['end_date']} has been deactivated due to a new approved leave request.", 'Admin Comments' => $comments],
                    to: [$oldActiveLeave['email_of_employee']], cc: [$oldActiveLeave['approver_email']], bcc: []
                );
            }
        }
        $request = $this->getLeaveRequestByIdForApprover($id, $approverEmail, $module, $username);
        if (!$request || (int)$request['status'] !== 16) {
            return false;
        }
        // Approve the new leave request and set it as active
        $query = 'UPDATE tbl_leave_requests
                  SET status = 17, is_active = 1, admin_comments = ?, updated_by = ?,
                      document_verified = IF(supporting_document_path IS NULL, 0, 1),
                      document_verified_by = IF(supporting_document_path IS NULL, NULL, ?),
                      document_verified_at = IF(supporting_document_path IS NULL, NULL, NOW()),
                      balance_exception_authorized = IF(balance_exception_required = 1, 1, 0),
                      balance_exception_authorized_by = IF(balance_exception_required = 1, ?, NULL),
                      balance_exception_authorized_at = IF(balance_exception_required = 1, NOW(), NULL)
                  WHERE id = ? AND status = 16';
        $params = [$comments, $updatedBy, $updatedBy, $updatedBy, $id];
        $updated = $this->conn->update($query, $params);
        if ($updated && $request['approver_email']) {
            (new AutoMail())->sendInfoEmail(
                subject: "Leave Request Approved: {$request['leave_title']}",
                greetings: "Hello {$request['employee']},",
                name: 'SCBC HR Team',
                keyValueArray: ['Message' => "Your leave request from {$request['start_date']} to {$request['end_date']} has been approved.", 'Admin Comments' => $comments],
                to: [$request['email_of_employee']], cc: [$request['approver_email']], bcc: []
            );
        }
        return $updated > 0;
    }

    public function rejectLeaveRequest($id, $comments, $updatedBy, $module, $username, $approverEmail = null)
    {
        $request = $this->getLeaveRequestByIdForApprover($id, $approverEmail, $module, $username);
        if (!$request || (int)$request['status'] !== 16) {
            return false;
        }
        $query = 'UPDATE tbl_leave_requests SET status = 18, admin_comments = ?, updated_by = ? WHERE id = ? AND status = 16';
        $params = [$comments, $updatedBy, $id];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $updated = $this->conn->update($query, $params);
        if ($updated && $request['approver_email']) {
            (new AutoMail())->sendInfoEmail(
                subject: "Leave Request Rejected: {$request['leave_title']}",
                greetings: "Hello {$request['employee']},",
                name: 'SCBC HR Team',
                keyValueArray: ['Message' => "Your leave request from {$request['start_date']} to {$request['end_date']} has been rejected.", 'Admin Comments' => $comments],
                to: [$request['email_of_employee']], cc: [$request['approver_email']], bcc: []
            );
        }
        return $updated > 0;
    }

    public function calculateActualLeaveDays($authToken, $startDate, $endDate)
    {
        $start = new DateTime($startDate->format('Y-m-d'));
        $end = new DateTime($endDate->format('Y-m-d'));
        $days = $start->diff($end)->days + 1;
        return max(0, $days - $this->getHolidays($authToken, $startDate, $endDate) - $this->getWeekends($startDate, $endDate));
    }

    public function getHolidays($authToken, $startDate, $endDate)
    {
        $query = 'SELECT COUNT(DISTINCT holiday_date) AS total FROM hr_holiday_calendar WHERE holiday_date BETWEEN ? AND ?';
        $params = [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')];
        $this->logger->logQuery($query, $params, 'classes', 'Leave Management System');
        $result = $this->conn->runSingle($query, $params);
        return (int)($result['total'] ?? 0);
    }

    public function getWeekends($startDate, $endDate)
    {
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
        $weekendDays = array_map('trim', explode(',', $config['excluded-weekends']['days'] ?? 'Saturday'));
        $weekendWeeks = array_map('intval', array_map('trim', explode(',', $config['excluded-weekends']['weeks'] ?? '1,2,3,4,5')));
        $date = new DateTime($startDate->format('Y-m-d'));
        $end = new DateTime($endDate->format('Y-m-d'));
        $end->modify('+1 day');
        $count = 0;
        while ($date < $end) {
            if ($date->format('l') === 'Sunday') {
                $count++;
            } elseif ($date->format('l') === 'Saturday' && in_array('Saturday', $weekendDays, true)) {
                $occurrence = (int)$date->format('W') - (int)(new DateTime($date->format('Y-m-01')))->format('W') + 1;
                if (in_array($occurrence, $weekendWeeks, true)) {
                    $count++;
                }
            }
            $date->modify('+1 day');
        }
        return $count;
    }

    public function getUserIdByLeaveRequestId($leaveRequestId, $module, $username)
    {
        $query = 'SELECT user_id FROM tbl_leave_requests WHERE id = ?';
        $this->logger->logQuery($query, [$leaveRequestId], 'classes', $module, $username);
        $result = $this->conn->runSingle($query, [$leaveRequestId]);
        return $result['user_id'] ?? null;
    }

    public function getActiveLeaveForUserWithOverlappingDates($newRequest, $userId, $module, $username)
    {
        $query = 'SELECT * FROM tbl_leave_requests
                  WHERE user_id = ? AND status = 17 AND is_active = 1
                    AND start_date <= ? AND end_date >= ?';
        $params = [$userId, $newRequest['end_date'], $newRequest['start_date']];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $result = $this->conn->runQuery($query, $params);
        return isset($result[0]) ? $result[0] : null;
    }

    // Get the active leaves for a user with the specific leave type
    // This function is used to add the validation
    // If the user requested for more than the actual leaves he has, then we will reject the leave request
    public function getActiveLeavesCountForUserWithLeaveType($userId, $leaveTypeId, $module, $username)
    {
        $query = 'SELECT count(*) AS total FROM tbl_leave_requests
                  WHERE user_id = ? AND leave_type = ? AND status = 17 AND is_active = 1';
        $params = [$userId, $leaveTypeId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return (int)($this->conn->runSingle($query, $params)['total'] ?? 0);
    }
}
