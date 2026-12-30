<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';

class Rbac
{
    public const SUPER_USER_ROLE_ID = 1;
    public const IT_ADMIN_ROLE_ID = 2;
    public const BASE_EMPLOYEE_ROLE_ID = 5;
    public const HRMS_OPERATOR_ROLE_ID = 11;
    public const HRMS_ADMIN_ROLE_ID = 12;
    public const FINANCE_ADMIN_ROLE_ID = 13;
    public const EMP_MANAGER_ROLE_ID = 14;

    private DBController $conn;
    private int $userId;
    private string $email;
    private ?array $roles = null;
    private ?array $permissions = null;

    public function __construct(?int $userId = null, ?string $email = null)
    {
        $auth = new UserLogin();
        $this->userId = $userId ?? (int) $auth->getUserIdFromJWT();
        $this->email = strtolower(trim($email ?? $auth->getEmailFromJWT()));
        $this->conn = new DBController();
    }

    public static function current(): self
    {
        return new self();
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getEmployeeId(): ?int
    {
        $row = $this->conn->runSingle(
            'SELECT id FROM tbl_employee WHERE user_id = ? LIMIT 1',
            [$this->userId]
        );
        return $row ? (int) $row['id'] : null;
    }

    public function getRoles(): array
    {
        if ($this->roles !== null) {
            return $this->roles;
        }

        $this->roles = $this->conn->runQuery(
            'SELECT DISTINCT r.id, r.user_role, r.module_id, m.module_name
             FROM tbl_user_modules um
             INNER JOIN tbl_user_role r ON r.id = um.user_role_id
             INNER JOIN tbl_module m ON m.module_id = um.module_id
             WHERE um.user_id = ?
               AND um.enabled = 1
               AND r.enabled = 1
               AND m.enabled = 1
             ORDER BY r.id',
            [$this->userId]
        );

        return $this->roles;
    }

    public function getRoleIds(): array
    {
        return array_map(
            static fn(array $role): int => (int) $role['id'],
            $this->getRoles()
        );
    }

    public function hasRole(int $roleId): bool
    {
        return in_array($roleId, $this->getRoleIds(), true);
    }

    public function isSuperUser(): bool
    {
        return $this->hasRole(self::SUPER_USER_ROLE_ID);
    }

    public function isItAdmin(): bool
    {
        return $this->hasRole(self::IT_ADMIN_ROLE_ID);
    }

    public function getPermissions(): array
    {
        if ($this->permissions !== null) {
            return $this->permissions;
        }

        if ($this->isSuperUser()) {
            $rows = $this->conn->runQuery(
                "SELECT code FROM tbl_permission WHERE enabled = 1 ORDER BY code"
            );
            $this->permissions = array_column($rows, 'code');
            $this->permissions[] = '*';
            return $this->permissions;
        }

        $rows = $this->conn->runQuery(
            'SELECT DISTINCT p.code
             FROM tbl_user_modules um
             INNER JOIN tbl_user_role r ON r.id = um.user_role_id AND r.enabled = 1
             INNER JOIN tbl_role_permission rp ON rp.role_id = r.id
             INNER JOIN tbl_permission p ON p.id = rp.permission_id AND p.enabled = 1
             WHERE um.user_id = ?
               AND um.enabled = 1
             ORDER BY p.code',
            [$this->userId]
        );
        $this->permissions = array_column($rows, 'code');

        return $this->permissions;
    }

    public function can(string $permission): bool
    {
        $permissions = $this->getPermissions();
        return in_array('*', $permissions, true)
            || in_array($permission, $permissions, true);
    }

    public function canAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return true;
            }
        }

        return false;
    }

    public function canAssignRole(int $roleId): bool
    {
        if ($this->isSuperUser()) {
            return true;
        }

        if ($roleId === self::SUPER_USER_ROLE_ID) {
            return false;
        }

        return $this->can('access.roles.assign.standard');
    }

    public function visibleRoles(): array
    {
        if (!$this->isSuperUser() && !$this->can('access.roles.assign.standard')) {
            return [];
        }

        $params = [];
        $condition = 'r.enabled = 1';
        if (!$this->isSuperUser()) {
            $condition .= ' AND r.id <> ?';
            $params[] = self::SUPER_USER_ROLE_ID;
        }

        return $this->conn->runQuery(
            "SELECT r.id, r.user_role, r.module_id, m.module_name
             FROM tbl_user_role r
             INNER JOIN tbl_module m ON m.module_id = r.module_id
             WHERE $condition
             ORDER BY r.id",
            $params
        );
    }

    public function canAccessEmployee(
        int $employeeId,
        string $allPermission,
        ?string $assignedPermission = null,
        ?string $selfPermission = null
    ): bool {
        if ($this->isSuperUser() || $this->can($allPermission)) {
            return true;
        }

        $employee = $this->conn->runSingle(
            'SELECT e.id, e.user_id, u.email, u.manager_email
             FROM tbl_employee e
             INNER JOIN tbl_users u ON u.id = e.user_id
             WHERE e.id = ?
             LIMIT 1',
            [$employeeId]
        );
        if (!$employee) {
            return false;
        }

        if ($selfPermission !== null
            && $this->can($selfPermission)
            && (int) $employee['user_id'] === $this->userId
        ) {
            return true;
        }

        if ($assignedPermission === null || !$this->can($assignedPermission)) {
            return false;
        }

        if (strcasecmp((string) $employee['manager_email'], $this->email) === 0) {
            return true;
        }

        $approval = $this->conn->runSingle(
            'SELECT 1
             FROM tbl_attendance_approval
             WHERE employee_id = ?
               AND LOWER(approver_email) = LOWER(?)
             LIMIT 1',
            [$employeeId, $this->email]
        );
        return (bool)$approval;
    }
}

function rbacCurrent(): Rbac
{
    static $instance;
    if ($instance === null) {
        $instance = Rbac::current();
    }

    return $instance;
}

function rbacAuthorize(string $permission): Rbac
{
    $rbac = rbacCurrent();
    if (!$rbac->can($permission)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => 'You do not have permission to perform this action.',
            'code' => 'FORBIDDEN',
            'required_permission' => $permission,
        ]);
        exit;
    }

    return $rbac;
}

function rbacAuthorizeAny(array $permissions): Rbac
{
    $rbac = rbacCurrent();
    if (!$rbac->canAny($permissions)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => 'You do not have permission to perform this action.',
            'code' => 'FORBIDDEN',
            'required_permissions' => $permissions,
        ]);
        exit;
    }

    return $rbac;
}

function rbacAuthorizeEmployee(
    int $employeeId,
    string $allPermission,
    ?string $assignedPermission = null,
    ?string $selfPermission = null
): Rbac {
    $rbac = rbacCurrent();
    if (!$rbac->canAccessEmployee($employeeId, $allPermission, $assignedPermission, $selfPermission)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => 'You do not have access to this employee.',
            'code' => 'EMPLOYEE_SCOPE_FORBIDDEN',
        ]);
        exit;
    }

    return $rbac;
}