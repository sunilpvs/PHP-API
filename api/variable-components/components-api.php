<?php
require_once __DIR__ . '/bootstrap.php';

try {
    switch ($_SERVER['REQUEST_METHOD'] ?? '') {
        case 'GET':
            rbacAuthorize('variable_component.read.all');
            vcJson(200, ['data' => $vcService->listComponents()]);
            break;
        case 'POST':
            rbacAuthorize('variable_component.definition.manage');
            vcJson(201, ['message' => 'Component created.', 'data' => $vcService->createComponent(vcInput(), $vcUserId)]);
            break;
        case 'PATCH':
            rbacAuthorize('variable_component.definition.manage');
            $input = vcInput();
            vcJson(200, ['message' => 'Component updated.', 'data' => $vcService->updateComponent($input['component_id'] ?? null, $input, $vcUserId)]);
            break;
        default:
            vcMethodNotAllowed('GET, POST, PATCH');
    }
} catch (Throwable $e) {
    vcError($e);
}
