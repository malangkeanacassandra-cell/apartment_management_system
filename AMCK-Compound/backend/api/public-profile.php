<?php
declare(strict_types=1);

// PUBLIC (no login). A tenant opens the link from their email.
// The link carries a random token, so only people who received it can read the page.
require_once __DIR__ . '/../config/db.php';

header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    failJson(405, 'Method not allowed.');
}

$token = (string)($_GET['token'] ?? '');
if (!preg_match('/^[a-f0-9]{16,64}$/', $token)) {
    failJson(404, 'This link is not valid.');
}

$stmt = $pdo->prepare("SELECT * FROM units WHERE profile_token = :t AND occupancy = 'occupied'");
$stmt->execute(['t' => $token]);
$unit = $stmt->fetch();
if (!$unit) {
    failJson(404, 'This link is not valid or is no longer active.');
}

$today = todayDate();
$fin = unitFinance($unit, $today);

$tenants = [];
foreach (unitTenantRows($pdo, (string)$unit['id']) as $t) {
    $tenants[] = ['name' => $t['name'], 'mobile' => $t['mobile'], 'email' => $t['email']];
}

$payStmt = $pdo->prepare(
    'SELECT paid_on, due_date, amount, payment_type FROM payments WHERE unit_id = :u ORDER BY paid_on DESC, created_at DESC'
);
$payStmt->execute(['u' => $unit['id']]);
$payments = [];
foreach (currentOccupancyPayments($payStmt->fetchAll(), $unit) as $p) {
    $payments[] = [
        'paidOn' => $p['paid_on'],
        'dueDate' => $p['due_date'],
        'amount' => (float)$p['amount'],
        'paymentType' => $p['payment_type'],
    ];
}

sendJson([
    'profile' => [
        'generatedOn' => $today->format('Y-m-d'),
        'unit' => [
            'number' => $unit['number'],
            'floors' => $unit['floors'] !== null ? (int)$unit['floors'] : null,
            'bedrooms' => $unit['bedrooms'] !== null ? (int)$unit['bedrooms'] : null,
            'bathrooms' => $unit['bathrooms'] !== null ? (int)$unit['bathrooms'] : null,
            'notes' => $unit['notes'] ?? '',
            'rent' => (float)$unit['rent'],
            'dueDay' => (int)$unit['due_day'],
            'dueDate' => $unit['due_date'],
            'paymentStatus' => $fin['status'],
            'balance' => $fin['balance'],
            'hasSink' => !empty($unit['has_sink']),
            'hasLaundry' => !empty($unit['has_laundry']),
            'requiresDeposit' => !empty($unit['requires_deposit']),
            'depositAmount' => (!empty($unit['requires_deposit']) && $unit['deposit_amount'] !== null) ? (float)$unit['deposit_amount'] : null,
            'depositPaidOn' => !empty($unit['requires_deposit']) ? ($unit['deposit_paid_on'] ?? null) : null,
        ],
        'tenants' => $tenants,
        'payments' => $payments,
    ],
]);