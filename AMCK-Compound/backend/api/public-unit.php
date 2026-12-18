<?php
declare(strict_types=1);

// PUBLIC (no login). Shown to prospective tenants through the Share button.
// It returns ONLY unit information: no tenant names or contacts, no payments, no due dates.
require_once __DIR__ . '/../config/db.php';

header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    failJson(405, 'Method not allowed.');
}

$token = (string)($_GET['token'] ?? '');
if (!preg_match('/^[a-f0-9]{16,64}$/', $token)) {
    failJson(404, 'This link is not valid.');
}

$stmt = $pdo->prepare('SELECT id, number, floors, bedrooms, bathrooms, has_sink, has_laundry, requires_deposit, notes, rent, occupancy FROM units WHERE share_token = :t');
$stmt->execute(['t' => $token]);
$unit = $stmt->fetch();
if (!$unit) {
    failJson(404, 'This link is not valid.');
}

$imgStmt = $pdo->prepare('SELECT id FROM unit_images WHERE unit_id = :u ORDER BY sort_order ASC, created_at ASC');
$imgStmt->execute(['u' => $unit['id']]);
$images = array_map(
    static function (array $r): string {
        return (string)$r['id'];
    },
    $imgStmt->fetchAll()
);

sendJson([
    'unit' => [
        'number' => $unit['number'],
        'floors' => $unit['floors'] !== null ? (int)$unit['floors'] : null,
        'bedrooms' => $unit['bedrooms'] !== null ? (int)$unit['bedrooms'] : null,
        'bathrooms' => $unit['bathrooms'] !== null ? (int)$unit['bathrooms'] : null,
        'hasSink' => !empty($unit['has_sink']),
        'hasLaundry' => !empty($unit['has_laundry']),
        'requiresDeposit' => !empty($unit['requires_deposit']),
        'notes' => $unit['notes'] ?? '',
        'rent' => (float)$unit['rent'],
        'occupancy' => $unit['occupancy'],
        'images' => $images,
    ],
]);