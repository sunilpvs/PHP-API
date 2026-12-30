<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

class AdminDirectory
{
    private $conn;
    private $logger;

    public function __construct($connection = null, $logger = null)
    {
        $this->conn = $connection ?: new DBController();
        if ($logger !== null) {
            $this->logger = $logger;
        } else {
            $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
            $debugMode = isset($config['generic']['DEBUG_MODE'])
                && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
            $this->logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
        }
    }

    public function getContacts(int $offset, int $limit, string $search = '', string $contactType = ''): array
    {
        [$conditions, $params] = $this->contactFilters($search, $contactType);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);

        $query = "SELECT c.f_name AS first_name,
                         c.l_name AS last_name,
                         c.gender,
                         c.email,
                         c.personal_email,
                         c.mobile,
                         c.dob,
                         c.add1 AS address_1,
                         c.add2 AS address_2,
                         city.city,
                         state.state,
                         country.country,
                         c.pin,
                         ct.name AS contact_type,
                         status.status AS status,
                         entity.entity_name AS entity,
                         department.name AS department,
                         designation.name AS designation,
                         c.join_date,
                         c.exit_date
                  FROM tbl_contact c
                  LEFT JOIN tbl_city city ON city.id = c.city
                  LEFT JOIN tbl_state state ON state.id = c.state
                  LEFT JOIN tbl_country country ON country.id = c.country
                  LEFT JOIN tbl_contacttype ct ON ct.id = c.contacttype_id
                  LEFT JOIN tbl_status status ON status.id = c.emp_status
                  LEFT JOIN tbl_entity entity ON entity.id = c.entity_id
                  LEFT JOIN tbl_department department ON department.id = c.department
                  LEFT JOIN tbl_designation designation ON designation.id = c.designation
                  WHERE $conditions
                  ORDER BY c.f_name ASC, c.l_name ASC, c.email ASC
                  LIMIT $limit OFFSET $offset";

        $this->logQuery($query, $params);
        return $this->conn->runQuery($query, $params);
    }

    public function countContacts(string $search = '', string $contactType = ''): int
    {
        [$conditions, $params] = $this->contactFilters($search, $contactType);
        $query = "SELECT COUNT(*) AS total
                  FROM tbl_contact c
                  LEFT JOIN tbl_contacttype ct ON ct.id = c.contacttype_id
                  WHERE $conditions";

        $this->logQuery($query, $params);
        $result = $this->conn->runSingle($query, $params);
        return (int) ($result['total'] ?? 0);
    }

    public function getUsers(int $offset, int $limit, string $search = '', string $contactType = ''): array
    {
        [$conditions, $params] = $this->userFilters($search, $contactType);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);

        $query = "SELECT u.user_name AS username,
                         u.email,
                         CONCAT(TRIM(c.f_name), ' ', TRIM(c.l_name)) AS contact_name,
                         c.mobile,
                         ct.name AS contact_type,
                         entity.entity_name AS entity,
                         status.status AS status,
                         u.manager,
                         u.manager_email,
                         (
                             SELECT GROUP_CONCAT(
                                 DISTINCT module.module_name
                                 ORDER BY module.module_name
                                 SEPARATOR ', '
                             )
                             FROM tbl_user_modules user_module
                             INNER JOIN tbl_module module ON module.module_id = user_module.module_id
                             WHERE user_module.user_id = u.id
                               AND user_module.enabled = 1
                         ) AS modules,
                         (
                             SELECT GROUP_CONCAT(
                                 DISTINCT role.user_role
                                 ORDER BY role.user_role
                                 SEPARATOR ', '
                             )
                             FROM tbl_user_modules user_module
                             INNER JOIN tbl_user_role role ON role.id = user_module.user_role_id
                             WHERE user_module.user_id = u.id
                               AND user_module.enabled = 1
                         ) AS roles
                  FROM tbl_users u
                  INNER JOIN tbl_contact c ON c.id = u.contact_id
                  LEFT JOIN tbl_contacttype ct ON ct.id = c.contacttype_id
                  LEFT JOIN tbl_entity entity ON entity.id = u.entity_id
                  LEFT JOIN tbl_status status ON status.id = u.user_status
                  WHERE $conditions
                  ORDER BY contact_name ASC, u.email ASC
                  LIMIT $limit OFFSET $offset";

        $this->logQuery($query, $params);
        return $this->conn->runQuery($query, $params);
    }

    public function countUsers(string $search = '', string $contactType = ''): int
    {
        [$conditions, $params] = $this->userFilters($search, $contactType);
        $query = "SELECT COUNT(*) AS total
                  FROM tbl_users u
                  INNER JOIN tbl_contact c ON c.id = u.contact_id
                  LEFT JOIN tbl_contacttype ct ON ct.id = c.contacttype_id
                  WHERE $conditions";

        $this->logQuery($query, $params);
        $result = $this->conn->runSingle($query, $params);
        return (int) ($result['total'] ?? 0);
    }

    public function getContactTypes(): array
    {
        $query = 'SELECT DISTINCT ct.name
                  FROM tbl_contacttype ct
                  ORDER BY ct.name ASC';
        $rows = $this->conn->runQuery($query);
        return array_values(array_filter(array_column($rows, 'name'), static fn($name) => $name !== null));
    }

    private function contactFilters(string $search, string $contactType): array
    {
        $conditions = [
            'NOT EXISTS (
                SELECT 1
                FROM tbl_users super_user
                INNER JOIN tbl_user_modules super_mapping
                    ON super_mapping.user_id = super_user.id
                   AND super_mapping.user_role_id = 1
                WHERE super_user.contact_id = c.id
            )',
        ];
        $params = [];

        if ($search !== '') {
            $conditions[] = '(
                LOWER(c.f_name) LIKE ?
                OR LOWER(c.l_name) LIKE ?
                OR LOWER(c.email) LIKE ?
                OR LOWER(c.personal_email) LIKE ?
                OR LOWER(c.mobile) LIKE ?
            )';
            $term = '%' . strtolower(trim($search)) . '%';
            array_push($params, $term, $term, $term, $term, $term);
        }

        if ($contactType !== '') {
            $conditions[] = 'LOWER(TRIM(ct.name)) = LOWER(TRIM(?))';
            $params[] = trim($contactType);
        }

        return [implode(' AND ', $conditions), $params];
    }

    private function userFilters(string $search, string $contactType): array
    {
        $conditions = [
            'NOT EXISTS (
                SELECT 1
                FROM tbl_users super_user
                INNER JOIN tbl_user_modules super_mapping
                    ON super_mapping.user_id = super_user.id
                   AND super_mapping.user_role_id = 1
                WHERE super_user.id = u.id
                   OR super_user.contact_id = u.contact_id
                   OR LOWER(TRIM(super_user.email)) = LOWER(TRIM(u.email))
            )',
        ];
        $params = [];

        if ($search !== '') {
            $conditions[] = '(
                LOWER(u.user_name) LIKE ?
                OR LOWER(u.email) LIKE ?
                OR LOWER(c.f_name) LIKE ?
                OR LOWER(c.l_name) LIKE ?
                OR LOWER(c.mobile) LIKE ?
            )';
            $term = '%' . strtolower(trim($search)) . '%';
            array_push($params, $term, $term, $term, $term, $term);
        }

        if ($contactType !== '') {
            $conditions[] = 'LOWER(TRIM(ct.name)) = LOWER(TRIM(?))';
            $params[] = trim($contactType);
        }

        return [implode(' AND ', $conditions), $params];
    }

    private function logQuery(string $query, array $params): void
    {
        if ($this->logger !== null) {
            $this->logger->logQuery($query, $params, 'classes', 'Admin Directory');
        }
    }
}
