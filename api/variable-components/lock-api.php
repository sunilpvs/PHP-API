<?php
require_once __DIR__ . '/bootstrap.php';

try {
    rbacAuthorize('variable_component.lock');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        vcMethodNotAllowed('POST');
    } else {
        $input = vcInput();
        $action = $input['action'] ?? '';
        $ids = $input['item_ids'] ?? null;
        if ($action === 'lock') {
            $result = $vcService->lockEntries($input['component_id'] ?? null, $input['payroll_period'] ?? null, $ids, $vcUserId);
        } elseif ($action === 'unlock') {
            if (!is_array($ids)) {
                throw new InvalidArgumentException('item_ids must be an array for unlock.');
            }
            $result = $vcService->unlockEntries($input['component_id'] ?? null, $input['payroll_period'] ?? null, $ids, $input['reason'] ?? null, $vcUserId);
        } else {
            throw new InvalidArgumentException('action must be lock or unlock.');
        }
        vcJson(200, ['message' => 'Entries processed.', 'data' => $result]);
    }
} catch (Throwable $e) {
    vcError($e);
}
