<?php

class UserManagerSync
{
    private $connection;

    public function __construct($connection)
    {
        $this->connection = $connection;
    }

    public function syncFromM365ByUserId($userId): int
    {
        $manager = $this->runSingle(
            'SELECT m.manager_name, m.manager_upn
             FROM tbl_users u
             INNER JOIN tbl_entity e ON e.id = u.entity_id
             INNER JOIN tbl_m365_users m
                ON LOWER(TRIM(COALESCE(NULLIF(m.mail, \'\'), m.user_principal_name))) = LOWER(TRIM(u.email))
               AND (
                    LOWER(TRIM(m.entity)) = LOWER(TRIM(e.entity_code))
                    OR LOWER(TRIM(m.entity)) = LOWER(TRIM(e.entity_name))
               )
             WHERE u.id = ?
             LIMIT 1',
            [(int) $userId]
        );

        if (!$manager) {
            return 0;
        }

        return $this->syncValuesByUserId(
            (int) $userId,
            $manager['manager_name'] ?? '',
            $manager['manager_upn'] ?? ''
        );
    }

    public function syncValuesByUserId($userId, $managerName, $managerEmail): int
    {
        return $this->executeUpdate(
            'UPDATE tbl_users
             SET manager = ?, manager_email = ?, Last_UpdatedDateTime = NOW()
             WHERE id = ?',
            [
                trim((string) $managerName),
                trim((string) $managerEmail),
                (int) $userId,
            ],
            'Employee manager synchronized'
        );
    }

    public function syncEntityEmployeesFromM365(string $entity): int
    {
        return $this->executeUpdate(
            'UPDATE tbl_users u
             INNER JOIN tbl_employee emp ON emp.user_id = u.id
             INNER JOIN tbl_entity e ON e.id = u.entity_id
             INNER JOIN tbl_m365_users m
                ON LOWER(TRIM(COALESCE(NULLIF(m.mail, \'\'), m.user_principal_name))) = LOWER(TRIM(u.email))
               AND (
                    LOWER(TRIM(m.entity)) = LOWER(TRIM(e.entity_code))
                    OR LOWER(TRIM(m.entity)) = LOWER(TRIM(e.entity_name))
               )
             SET u.manager = TRIM(COALESCE(m.manager_name, \'\')),
                 u.manager_email = TRIM(COALESCE(m.manager_upn, \'\')),
                 u.Last_UpdatedDateTime = NOW()
             WHERE LOWER(TRIM(m.entity)) = LOWER(TRIM(?))',
            [trim($entity)],
            'Employee managers synchronized from Microsoft 365'
        );
    }

    private function runSingle(string $query, array $params)
    {
        if ($this->connection instanceof PDO) {
            $statement = $this->connection->prepare($query);
            $statement->execute($params);

            return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        return $this->connection->runSingle($query, $params);
    }

    private function executeUpdate(string $query, array $params, string $message): int
    {
        if ($this->connection instanceof PDO) {
            $statement = $this->connection->prepare($query);
            $statement->execute($params);

            return $statement->rowCount();
        }

        return (int) $this->connection->update($query, $params, $message);
    }
}
