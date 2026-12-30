<?php
require_once __DIR__ . '/bootstrap.php';

try {
    switch ($_SERVER['REQUEST_METHOD'] ?? '') {
        case 'GET':
            rbacAuthorize('variable_component.read.all');
            vcJson(200, ['data' => $vcService->settings($_GET['component_id'] ?? null)]);
            break;
        case 'POST':
            rbacAuthorize('variable_component.settings.manage');
            $input = vcInput();
            vcJson(201, ['message' => 'Component settings created.', 'data' => $vcService->createSetting($input['component_id'] ?? null, $input, $vcUserId)]);
            break;
        default:
            vcMethodNotAllowed('GET, POST');
    }
} catch (Throwable $e) {
    vcError($e);
}
