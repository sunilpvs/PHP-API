<?php
require_once __DIR__ . '/bootstrap.php';

try {
    rbacAuthorize('variable_component.read.all');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        vcMethodNotAllowed('GET');
    } else {
        vcJson(200, ['data' => $vcService->history($_GET['item_id'] ?? null)]);
    }
} catch (Throwable $e) {
    vcError($e);
}
