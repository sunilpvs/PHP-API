<?php
require_once __DIR__ . '/bootstrap.php';

try {
    switch ($_SERVER['REQUEST_METHOD'] ?? '') {
        case 'GET':
            if (isset($_GET['employee_id']) && is_numeric($_GET['employee_id'])) {
                $rbac = rbacAuthorizeEmployee(
                    (int)$_GET['employee_id'],
                    'variable_component.read.all',
                    null,
                    'variable_component.read.self'
                );
                if (!$rbac->can('variable_component.read.all')) {
                    $_GET['status'] = 'LOCKED';
                }
            } else {
                rbacAuthorize('variable_component.read.all');
            }
            vcJson(200, $vcService->listEntries($_GET));
            break;
        case 'POST':
            rbacAuthorize('variable_component.prepare');
            $input = vcInput();
            if (!isset($input['entries']) || !is_array($input['entries'])) {
                throw new InvalidArgumentException('entries must be an array.');
            }
            vcJson(200, ['message' => 'Entries processed.', 'data' => $vcService->addEntries($input['component_id'] ?? null, $input['payroll_period'] ?? null, $input['entries'], $vcUserId)]);
            break;
        case 'PATCH':
        case 'DELETE':
            rbacAuthorize('variable_component.prepare');
            $input = vcInput();
            $remove = $_SERVER['REQUEST_METHOD'] === 'DELETE';
            vcJson(200, ['message' => $remove ? 'Entry removed.' : 'Amount saved.', 'data' => $vcService->changeEntry($input['item_id'] ?? null, $input['version'] ?? null, $input['amount'] ?? null, $remove, $vcUserId)]);
            break;
        default:
            vcMethodNotAllowed('GET, POST, PATCH, DELETE');
    }
} catch (Throwable $e) {
    vcError($e);
}
