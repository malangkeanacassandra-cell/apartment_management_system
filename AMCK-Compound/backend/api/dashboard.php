<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    failJson(405, 'Method not allowed.');
}

// Same calculation the Landlord Summary Report job uses. ?month=YYYY-MM shows another month.
$month = isset($_GET['month']) ? (string)$_GET['month'] : null;
if ($month !== null && $month !== '' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    failJson(400, 'Month must look like 2026-12.');
}
sendJson(buildDashboard($pdo, todayDate(), $month === '' ? null : $month));