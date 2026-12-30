<?php

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/admin/AdminDirectory.php';

authenticateJWT();
$rbac = rbacCurrent();
if (!$rbac->isSuperUser() && !$rbac->isItAdmin()) {
    http_response_code(403);
    echo json_encode(['error' => 'Only IT Administrators and Super Users can access contacts.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    echo json_encode(['error' => 'This endpoint is read-only.']);
    exit;
}

try {
    $directory = new AdminDirectory();
    if (($_GET['type'] ?? '') === 'contact-types') {
        echo json_encode(['contact_types' => $directory->getContactTypes()]);
        exit;
    }

    $page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
    $limit = min(100, max(1, filter_var($_GET['limit'] ?? 10, FILTER_VALIDATE_INT) ?: 10));
    $search = trim((string) ($_GET['search'] ?? ''));
    $contactType = trim((string) ($_GET['contact_type'] ?? ''));
    $offset = ($page - 1) * $limit;

    $contacts = $directory->getContacts($offset, $limit, $search, $contactType);
    echo json_encode([
        'contacts' => $contacts,
        'total' => $directory->countContacts($search, $contactType),
        'page' => $page,
        'limit' => $limit,
    ]);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => 'Unable to load contacts.']);
    error_log('Contacts directory API failed: ' . $exception->getMessage());
}
