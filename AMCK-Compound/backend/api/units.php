<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = todayDate();

function hydrateUnit(array $u, array $tenants, array $imageIds, DateTimeImmutable $today): array
{
    $fin = unitFinance($u, $today);

    // The unit's move-in date is the earliest move-in date among its current tenants.
    $movedInOn = null;
    foreach ($tenants as $t) {
        $d = !empty($t['movedInOn']) ? substr((string)$t['movedInOn'], 0, 10) : null;
        if ($d !== null && ($movedInOn === null || $d < $movedInOn)) {
            $movedInOn = $d;
        }
    }

    return [
        'id' => $u['id'],
        'number' => $u['number'],
        'floors' => $u['floors'] !== null ? (int)$u['floors'] : null,
        'bedrooms' => $u['bedrooms'] !== null ? (int)$u['bedrooms'] : null,
        'bathrooms' => $u['bathrooms'] !== null ? (int)$u['bathrooms'] : null,
        'notes' => $u['notes'] ?? '',
        'hasSink' => !empty($u['has_sink']),
        'hasLaundry' => !empty($u['has_laundry']),
        'requiresDeposit' => !empty($u['requires_deposit']),
        // The 1-month deposit of the current tenants (null while the unit is vacant).
        'depositAmount' => (!empty($u['requires_deposit']) && $u['occupancy'] === 'occupied' && $u['deposit_amount'] !== null)
            ? (float)$u['deposit_amount'] : null,
        'depositPaidOn' => (!empty($u['requires_deposit']) && $u['occupancy'] === 'occupied') ? ($u['deposit_paid_on'] ?? null) : null,
        'depositStatus' => (!empty($u['requires_deposit']) && $u['occupancy'] === 'occupied')
            ? (!empty($u['deposit_paid_on']) ? 'Paid' : 'Unpaid') : null,
        'rent' => (float)$u['rent'],
        'dueDay' => (int)$u['due_day'],
        'occupancy' => $u['occupancy'],
        'dueDate' => $u['due_date'],
        'lastPaidOn' => $u['last_paid_on'],
        'movedInOn' => $movedInOn,
        'tenants' => $tenants,
        'images' => $imageIds,
        'shareToken' => $u['share_token'] ?? null,
        'cyclesDue' => $fin['cyclesDue'],
        'daysOverdue' => $fin['daysOverdue'],
        'balance' => $fin['balance'],
        'paymentStatus' => $fin['status'],
    ];
}

/** Older rows may have no share token yet. Create it on first read. */
function ensureShareToken(PDO $pdo, array $row): array
{
    if (empty($row['share_token'])) {
        $token = newToken();
        $upd = $pdo->prepare("UPDATE units SET share_token = :t WHERE id = :id AND (share_token IS NULL OR share_token = '')");
        $upd->execute(['t' => $token, 'id' => $row['id']]);
        $sel = $pdo->prepare('SELECT share_token FROM units WHERE id = :id');
        $sel->execute(['id' => $row['id']]);
        $row['share_token'] = (string)$sel->fetchColumn();
    }
    return $row;
}

/** Validates the shared unit fields. Returns [fields, errorMessage|null]. */
function readUnitFields(array $data): array
{
    $fields = [];

    $number = trim((string)($data['number'] ?? ''));
    if ($number === '') {
        return [[], 'Unit number is required.'];
    }
    $numberError = validateUnitNumber($number);
    if ($numberError !== null) {
        return [[], $numberError];
    }
    $fields['number'] = $number;

    // Floors is 1 to 10 (a unit has at least one floor). Bedrooms and bathrooms are 0 to 10.
    $ranges = ['floors' => ['Floors', 1, 10], 'bedrooms' => ['Bedrooms', 0, 10], 'bathrooms' => ['Bathrooms', 0, 10]];
    foreach ($ranges as $key => [$label, $min, $max]) {
        [$value, $error] = parseWholeNumber($data[$key] ?? null, $label, $min, $max);
        if ($error !== null) {
            return [[], $error];
        }
        if ($value === null) {
            return [[], $label . ' is required (' . $min . ' to ' . $max . ').'];
        }
        $fields[$key] = $value;
    }

    $yesNo = ['hasSink' => 'Sink', 'hasLaundry' => 'Laundry area', 'requiresDeposit' => 'Deposit'];
    foreach ($yesNo as $key => $label) {
        $raw = strtolower(trim((string)($data[$key] ?? '')));
        if ($raw === 'yes' || $raw === '1' || $raw === 'true') {
            $fields[$key] = 1;
        } elseif ($raw === 'no' || $raw === '0' || $raw === 'false') {
            $fields[$key] = 0;
        } else {
            return [[], 'Choose Yes or No for: ' . $label . '.'];
        }
    }

    $notes = trim((string)($data['notes'] ?? ''));
    if (strlen($notes) > 300) {
        return [[], 'Additional details can be at most 300 characters.'];
    }
    $fields['notes'] = $notes;

    return [$fields, null];
}

if ($method === 'GET') {
    $id = $_GET['id'] ?? null;
    $tenantsByUnit = groupedTenants($pdo);
    $imagesByUnit = imageIdsByUnit($pdo);

    if ($id) {
        $stmt = $pdo->prepare('SELECT * FROM units WHERE id = :id');
        $stmt->execute(['id' => (string)$id]);
        $row = $stmt->fetch();
        if (!$row) {
            failJson(404, 'Unit not found.');
        }
        $row = ensureShareToken($pdo, $row);
        sendJson(['unit' => hydrateUnit($row, $tenantsByUnit[$row['id']] ?? [], $imagesByUnit[$row['id']] ?? [], $today)]);
    }

    $rows = $pdo->query('SELECT * FROM units')->fetchAll();
    usort($rows, static function (array $a, array $b): int {
        return strnatcasecmp((string)$a['number'], (string)$b['number']);
    });
    $units = [];
    foreach ($rows as $row) {
        $row = ensureShareToken($pdo, $row);
        $units[] = hydrateUnit($row, $tenantsByUnit[$row['id']] ?? [], $imagesByUnit[$row['id']] ?? [], $today);
    }
    sendJson(['units' => $units]);
}

if ($method === 'POST') {
    $data = readJsonInput();
    [$fields, $error] = readUnitFields($data);
    if ($error !== null) {
        failJson(400, $error);
    }

    [$rent, $rentError] = parseRent($data['rent'] ?? null);
    if ($rentError !== null) {
        failJson(400, $rentError);
    }

    $dup = $pdo->prepare('SELECT id FROM units WHERE number = :number');
    $dup->execute(['number' => $fields['number']]);
    if ($dup->fetch()) {
        failJson(409, 'Unit ' . $fields['number'] . ' already exists.');
    }

    // A new unit is ALWAYS vacant with no due date. It becomes occupied when its first tenant is added.
    $id = newId('u');
    $insert = $pdo->prepare(
        "INSERT INTO units (id, number, floors, bedrooms, bathrooms, has_sink, has_laundry, requires_deposit, notes, rent, due_day, occupancy, due_date, last_paid_on, share_token)
         VALUES (:id, :number, :floors, :bedrooms, :bathrooms, :sink, :laundry, :deposit, :notes, :rent, 1, 'vacant', NULL, NULL, :share)"
    );
    $insert->execute([
        'id' => $id,
        'number' => $fields['number'],
        'floors' => $fields['floors'],
        'bedrooms' => $fields['bedrooms'],
        'bathrooms' => $fields['bathrooms'],
        'sink' => $fields['hasSink'],
        'laundry' => $fields['hasLaundry'],
        'deposit' => $fields['requiresDeposit'],
        'notes' => $fields['notes'],
        'rent' => $rent,
        'share' => newToken(),
    ]);

    $created = $pdo->prepare('SELECT * FROM units WHERE id = :id');
    $created->execute(['id' => $id]);
    sendJson([
        'id' => $id,
        'unit' => hydrateUnit($created->fetch(), [], [], $today),
        'message' => 'Unit created.',
    ], 201);
}

if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();
    $id = (string)($data['id'] ?? ($_GET['id'] ?? ''));
    if ($id === '') {
        failJson(400, 'Unit ID is required.');
    }

    $find = $pdo->prepare('SELECT * FROM units WHERE id = :id');
    $find->execute(['id' => $id]);
    $unit = $find->fetch();
    if (!$unit) {
        failJson(404, 'Unit not found.');
    }

    $action = (string)($data['action'] ?? 'details');

    if ($action === 'occupancy') {
        failJson(400, 'Occupancy is automatic: add a tenant to occupy a unit, remove its last tenant to vacate it.');
    }

    if ($action === 'rent') {
        // The edit-rent form only changes the rent amount. The due date belongs to the tenants.
        [$rent, $rentError] = parseRent($data['rent'] ?? null);
        if ($rentError !== null) {
            failJson(400, $rentError);
        }
        $upd = $pdo->prepare('UPDATE units SET rent = :rent WHERE id = :id');
        $upd->execute(['rent' => $rent, 'id' => $id]);
    } else {
        [$fields, $error] = readUnitFields($data);
        if ($error !== null) {
            failJson(400, $error);
        }
        $dup = $pdo->prepare('SELECT id FROM units WHERE number = :number AND id <> :id');
        $dup->execute(['number' => $fields['number'], 'id' => $id]);
        if ($dup->fetch()) {
            failJson(409, 'Unit ' . $fields['number'] . ' already exists.');
        }

        // Deposit rules when the Yes/No answer changes on an existing unit.
        $depositAmount = $unit['deposit_amount'] !== null ? (float)$unit['deposit_amount'] : null;
        if ($fields['requiresDeposit'] === 0) {
            if (!empty($unit['deposit_paid_on'])) {
                failJson(400, 'A deposit was already recorded for this unit, so it cannot be changed to No.');
            }
            $depositAmount = null;
        } elseif ($unit['occupancy'] === 'occupied' && $depositAmount === null) {
            // Turned on while tenants already live here: the deposit is one month of rent.
            $depositAmount = (float)$unit['rent'];
        }

        $upd = $pdo->prepare(
            'UPDATE units SET number = :number, floors = :floors, bedrooms = :bedrooms, bathrooms = :bathrooms,
             has_sink = :sink, has_laundry = :laundry, requires_deposit = :req, deposit_amount = :dep, notes = :notes WHERE id = :id'
        );
        $upd->execute([
            'number' => $fields['number'],
            'floors' => $fields['floors'],
            'bedrooms' => $fields['bedrooms'],
            'bathrooms' => $fields['bathrooms'],
            'sink' => $fields['hasSink'],
            'laundry' => $fields['hasLaundry'],
            'req' => $fields['requiresDeposit'],
            'dep' => $depositAmount,
            'notes' => $fields['notes'],
            'id' => $id,
        ]);
    }

    $find->execute(['id' => $id]);
    $row = ensureShareToken($pdo, $find->fetch());
    $tenantsByUnit = groupedTenants($pdo);
    $imagesByUnit = imageIdsByUnit($pdo);
    sendJson([
        'unit' => hydrateUnit($row, $tenantsByUnit[$id] ?? [], $imagesByUnit[$id] ?? [], $today),
        'message' => 'Unit updated.',
    ]);
}

if ($method === 'DELETE') {
    $data = readJsonInput();
    $ids = [];

    if (!empty($data['ids']) && is_array($data['ids'])) {
        $ids = array_values(array_filter(array_map('strval', $data['ids'])));
    } elseif (!empty($_GET['id'])) {
        $ids = [(string)$_GET['id']];
    } elseif (!empty($data['id'])) {
        $ids = [(string)$data['id']];
    }

    if (empty($ids)) {
        failJson(400, 'Unit ID(s) required.');
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $check = $pdo->prepare("SELECT id, occupancy FROM units WHERE id IN ({$placeholders})");
    $check->execute($ids);
    foreach ($check->fetchAll() as $row) {
        if ($row['occupancy'] !== 'vacant') {
            failJson(400, 'Only vacant units can be deleted.');
        }
    }

    // unit_images rows are removed automatically (ON DELETE CASCADE).
    $del = $pdo->prepare("DELETE FROM units WHERE id IN ({$placeholders})");
    $del->execute($ids);
    sendJson(['deleted' => $del->rowCount()]);
}

failJson(405, 'Method not allowed.');