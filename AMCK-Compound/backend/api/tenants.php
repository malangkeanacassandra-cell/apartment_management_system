<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = todayDate();
$todayIso = $today->format('Y-m-d');

function formatTenant(array $t, ?array $u, DateTimeImmutable $today): array
{
    $fin = $u ? unitFinance($u, $today) : ['status' => null, 'balance' => 0.0];
    return [
        'id' => $t['id'],
        'unitId' => $t['unit_id'],
        'unitNumber' => $u['number'] ?? '-',
        'name' => $t['name'],
        'mobile' => $t['mobile'],
        'email' => $t['email'],
        'movedInOn' => $t['moved_in_on'] ?? null,
        // Unit-level values: every tenant of a unit shares them.
        'dueDay' => $u ? (int)$u['due_day'] : null,
        'dueDate' => $u['due_date'] ?? null,
        'paymentStatus' => $fin['status'],
        'balance' => $fin['balance'],
        // The unit's 1-month deposit. Every tenant of the unit sees the same values.
        'depositRequired' => $u ? !empty($u['requires_deposit']) : false,
        'depositAmount' => ($u && !empty($u['requires_deposit']) && $u['deposit_amount'] !== null) ? (float)$u['deposit_amount'] : null,
        'depositPaidOn' => ($u && !empty($u['requires_deposit'])) ? ($u['deposit_paid_on'] ?? null) : null,
    ];
}

/** Reads and validates name, mobile and email. Returns [name, mobile, email]. */
function readTenantFields(array $data): array
{
    $name = trim((string)($data['name'] ?? ''));
    $mobile = trim((string)($data['mobile'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));

    if ($name === '' || strlen($name) > 80) {
        failJson(400, 'Tenant name is required (up to 80 characters).');
    }
    if (!preg_match('/^[0-9+()\-\s]{7,20}$/', $mobile)) {
        failJson(400, 'Enter a valid mobile number.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 80) {
        failJson(400, 'Enter a valid email address.');
    }
    return [$name, $mobile, $email];
}

/** Returns a due day 1..31, or null when the value is empty. Fails on bad input. */
function readDueDay($raw): ?int
{
    [$value, $error] = parseWholeNumber($raw, 'Due day', 1, 31);
    if ($error !== null) {
        failJson(400, $error);
    }
    return $value;
}

/** Returns the move-in date (Y-m-d) of the first tenant of a unit. Fails on bad input. */
function readMoveInDate($raw, DateTimeImmutable $today): string
{
    $text = trim((string)$raw);
    $date = $text === '' ? null : parseIsoDate($text);
    if ($date === null) {
        failJson(400, 'Move-in date is required for the first tenant of a unit.');
    }
    if ($date < $today->modify('-1 year') || $date > $today->modify('+1 year')) {
        failJson(400, 'Move-in date must be within one year of today.');
    }
    return $date->format('Y-m-d');
}

/** Changes the due day for the WHOLE unit (all tenants share it). Caller holds the unit row lock. */
function applyUnitDueDay(PDO $pdo, array $unit, int $newDay, DateTimeImmutable $today): void
{
    if ((int)$unit['due_day'] === $newDay && !empty($unit['due_date'])) {
        return;
    }
    $todayIso = $today->format('Y-m-d');

    if (empty($unit['due_date'])) {
        $newDue = nextDueFromDay($newDay, $todayIso);
    } else {
        $old = new DateTimeImmutable(substr((string)$unit['due_date'], 0, 10));
        $candidate = dayOfMonthDate($old, $newDay);
        // A due date that was in the future must not jump into the past (it would become Overdue at once).
        if ($candidate < $today && $old >= $today) {
            $candidate = new DateTimeImmutable(nextDueFromDay($newDay, $todayIso));
        }
        $newDue = $candidate->format('Y-m-d');
    }

    $upd = $pdo->prepare('UPDATE units SET due_day = :d, due_date = :due WHERE id = :id');
    $upd->execute(['d' => $newDay, 'due' => $newDue, 'id' => $unit['id']]);
}

function lockUnit(PDO $pdo, string $unitId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM units WHERE id = :id FOR UPDATE');
    $stmt->execute(['id' => $unitId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function fetchUnit(PDO $pdo, string $unitId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM units WHERE id = :id');
    $stmt->execute(['id' => $unitId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/* ------------------------------------------------------------------
 * GET
 * ------------------------------------------------------------------ */
if ($method === 'GET') {
    // Former tenants of one unit
    if (!empty($_GET['history'])) {
        $unitId = (string)($_GET['unitId'] ?? '');
        if ($unitId === '') {
            failJson(400, 'Unit ID is required.');
        }
        $stmt = $pdo->prepare('SELECT * FROM tenant_history WHERE unit_id = :u ORDER BY moved_out_on DESC, id DESC');
        $stmt->execute(['u' => $unitId]);
        $history = [];
        foreach ($stmt->fetchAll() as $h) {
            $payments = json_decode((string)$h['payments_snapshot'], true);
            $history[] = [
                'id' => (int)$h['id'],
                'unitNumber' => $h['unit_number'],
                'name' => $h['name'],
                'mobile' => $h['mobile'],
                'email' => $h['email'],
                'movedInOn' => $h['moved_in_on'],
                'movedOutOn' => $h['moved_out_on'],
                'dueDay' => $h['due_day'] !== null ? (int)$h['due_day'] : null,
                'payments' => is_array($payments) ? $payments : [],
            ];
        }
        sendJson(['history' => $history]);
    }

    $unitsMap = [];
    foreach ($pdo->query('SELECT * FROM units')->fetchAll() as $u) {
        $unitsMap[$u['id']] = $u;
    }

    $id = $_GET['id'] ?? null;
    if ($id) {
        $stmt = $pdo->prepare('SELECT * FROM tenants WHERE id = :id');
        $stmt->execute(['id' => (string)$id]);
        $t = $stmt->fetch();
        if (!$t) {
            failJson(404, 'Tenant not found.');
        }
        sendJson(['tenant' => formatTenant($t, $unitsMap[$t['unit_id']] ?? null, $today)]);
    }

    $result = [];
    foreach ($pdo->query('SELECT * FROM tenants ORDER BY name ASC')->fetchAll() as $t) {
        $result[] = formatTenant($t, $unitsMap[$t['unit_id']] ?? null, $today);
    }
    sendJson(['tenants' => $result]);
}

/* ------------------------------------------------------------------
 * POST: add a tenant
 *   First tenant of a vacant unit: its MOVE-IN DATE sets the unit's due day and next due date, and occupies it.
 *   Later tenants: any move-in date sent by the browser is ignored (they share the unit's due date).
 * ------------------------------------------------------------------ */
if ($method === 'POST') {
    $data = readJsonInput();
    [$name, $mobile, $email] = readTenantFields($data);
    $unitId = trim((string)($data['unitId'] ?? ''));
    if ($unitId === '') {
        failJson(400, 'Select a unit for this tenant.');
    }

    $id = newId('t');
    $isFirst = false;

    $pdo->beginTransaction();
    try {
        $unit = lockUnit($pdo, $unitId);
        if (!$unit) {
            failJson(400, 'Select a unit for this tenant.');
        }

        $count = $pdo->prepare('SELECT COUNT(*) FROM tenants WHERE unit_id = :u');
        $count->execute(['u' => $unitId]);
        $isFirst = ((int)$count->fetchColumn() === 0);

        // The first tenant's MOVE-IN DATE sets the unit's schedule:
        //   due day  = the day of the month of the move-in date
        //   next due = one month after the move-in date (the move-in month is covered by the advance)
        $moveIn = $todayIso;
        $dueDate = null;
        $dueDay = null;
        $depositAmount = null;
        if ($isFirst) {
            $moveIn = readMoveInDate($data['moveInDate'] ?? null, $today);
            $dueDay = (int)substr($moveIn, 8, 2);
            $dueDate = addOneMonth($moveIn, $dueDay);

            // A unit that requires a 1-month deposit: the amount is the unit's rent unless another amount is sent.
            if (!empty($unit['requires_deposit'])) {
                $rawDeposit = trim((string)($data['depositAmount'] ?? ''));
                if ($rawDeposit === '') {
                    $depositAmount = round((float)$unit['rent'], 2);
                } elseif (!is_numeric($rawDeposit) || (float)$rawDeposit <= 0 || (float)$rawDeposit > 9999999) {
                    failJson(400, 'Enter a valid deposit amount.');
                } else {
                    $depositAmount = round((float)$rawDeposit, 2);
                }
            }
        }

        $ins = $pdo->prepare(
            'INSERT INTO tenants (id, unit_id, name, mobile, email, moved_in_on) VALUES (:id, :unit_id, :name, :mobile, :email, :moved_in)'
        );
        $ins->execute([
            'id' => $id,
            'unit_id' => $unitId,
            'name' => $name,
            'mobile' => $mobile,
            'email' => $email,
            'moved_in' => $moveIn,
        ]);

        if ($isFirst) {
            $upd = $pdo->prepare(
                "UPDATE units SET occupancy = 'occupied', due_day = :d, due_date = :due, last_paid_on = NULL, profile_token = :tok,
                 deposit_amount = :dep, deposit_paid_on = NULL WHERE id = :id"
            );
            $upd->execute([
                'd' => $dueDay,
                'due' => $dueDate,
                'tok' => newToken(),
                'dep' => $depositAmount,
                'id' => $unitId,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AMCK add tenant error: ' . $e->getMessage());
        failJson(500, 'Could not add the tenant.');
    }

    $unit = fetchUnit($pdo, $unitId);
    $tenantRow = $pdo->prepare('SELECT * FROM tenants WHERE id = :id');
    $tenantRow->execute(['id' => $id]);
    $tenant = $tenantRow->fetch();

    // Welcome email for a tenant who joins a unit that already has a payment.
    // (Tenants who join before the first payment get their welcome when it is recorded.)
    $emailSent = null;
    $emailError = '';
    if (!$isFirst && $unit && !empty($unit['last_paid_on'])) {
        try {
            $fin = unitFinance($unit, $today);
            $token = ensureProfileToken($pdo, $unitId);
            $emailSent = sendWelcomeLaterTenant(
                $email,
                $name,
                (string)$unit['number'],
                (string)$unit['due_date'],
                $fin['status'] === 'Paid',
                profileLink($token)
            );
            $emailError = $emailSent ? '' : mailError();
        } catch (Throwable $e) {
            error_log('AMCK welcome email error: ' . $e->getMessage());
            $emailSent = false;
            $emailError = $e->getMessage();
        }
    }

    sendJson([
        'id' => $id,
        'tenant' => formatTenant($tenant, $unit, $today),
        'emailSent' => $emailSent,
        'emailError' => $emailError,
        'message' => 'Tenant added.',
    ], 201);
}

/* ------------------------------------------------------------------
 * PUT / PATCH: edit a tenant. A due day change applies to the whole unit.
 * ------------------------------------------------------------------ */
if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();
    $id = (string)($data['id'] ?? ($_GET['id'] ?? ''));
    if ($id === '') {
        failJson(400, 'Tenant ID is required.');
    }

    $find = $pdo->prepare('SELECT * FROM tenants WHERE id = :id');
    $find->execute(['id' => $id]);
    $existing = $find->fetch();
    if (!$existing) {
        failJson(404, 'Tenant not found.');
    }

    [$name, $mobile, $email] = readTenantFields($data);
    $dueDay = readDueDay($data['dueDay'] ?? null);
    $unitId = (string)$existing['unit_id'];

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE tenants SET name = :name, mobile = :mobile, email = :email WHERE id = :id');
        $upd->execute(['name' => $name, 'mobile' => $mobile, 'email' => $email, 'id' => $id]);

        if ($dueDay !== null) {
            $unit = lockUnit($pdo, $unitId);
            if ($unit) {
                applyUnitDueDay($pdo, $unit, $dueDay, $today);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AMCK edit tenant error: ' . $e->getMessage());
        failJson(500, 'Could not update the tenant.');
    }

    $find->execute(['id' => $id]);
    sendJson([
        'tenant' => formatTenant($find->fetch(), fetchUnit($pdo, $unitId), $today),
        'message' => 'Tenant updated.',
    ]);
}

/* ------------------------------------------------------------------
 * DELETE: one tenant ({id}) or several at once ({ids: [...]}).
 * Each tenant (and the unit's payments during their stay) is saved to tenant_history, then removed.
 * Everything happens in ONE transaction: either all selected tenants are removed or none.
 * The last tenant leaving a unit vacates it.
 * ------------------------------------------------------------------ */
if ($method === 'DELETE') {
    $data = readJsonInput();
    $ids = [];
    if (!empty($data['ids']) && is_array($data['ids'])) {
        $ids = array_values(array_unique(array_filter(array_map('strval', $data['ids']))));
    } else {
        $single = (string)($data['id'] ?? ($_GET['id'] ?? ''));
        if ($single !== '') {
            $ids = [$single];
        }
    }
    if (count($ids) === 0) {
        failJson(400, 'Tenant ID is required.');
    }

    $deleted = 0;

    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM tenants WHERE id = :id FOR UPDATE');
        $payStmt = $pdo->prepare(
            'SELECT paid_on, due_date, amount, payment_type FROM payments
             WHERE unit_id = :u AND paid_on BETWEEN :from AND :to ORDER BY paid_on ASC, created_at ASC'
        );
        $hist = $pdo->prepare(
            'INSERT INTO tenant_history (unit_id, unit_number, name, mobile, email, moved_in_on, moved_out_on, due_day, payments_snapshot)
             VALUES (:unit_id, :unit_number, :name, :mobile, :email, :in, :out, :due_day, :snap)'
        );
        $del = $pdo->prepare('DELETE FROM tenants WHERE id = :id');
        $left = $pdo->prepare('SELECT COUNT(*) FROM tenants WHERE unit_id = :u');
        $vac = $pdo->prepare(
            "UPDATE units SET occupancy = 'vacant', due_date = NULL, last_paid_on = NULL, profile_token = NULL,
         deposit_amount = NULL, deposit_paid_on = NULL WHERE id = :id"
        );

        foreach ($ids as $id) {
            $find->execute(['id' => $id]);
            $tenant = $find->fetch();
            if (!$tenant) {
                failJson(404, 'Tenant not found.');
            }

            $unitId = (string)$tenant['unit_id'];
            $unit = lockUnit($pdo, $unitId);

            // The history shows the real MOVE-IN date (not the day the tenant was added to the system).
            $addedOn = substr((string)$tenant['created_at'], 0, 10);
            $movedIn = !empty($tenant['moved_in_on']) ? substr((string)$tenant['moved_in_on'], 0, 10) : $addedOn;
            // A tenant removed before their move-in date never moved in: the stay is zero days, never negative.
            $movedOut = $todayIso < $movedIn ? $movedIn : $todayIso;
            // An advance paid before the move-in date still belongs to this stay.
            $payFrom = $addedOn !== '' && $addedOn < $movedIn ? $addedOn : $movedIn;

            $payStmt->execute(['u' => $unitId, 'from' => $payFrom, 'to' => $todayIso]);
            $snapshot = [];
            foreach ($payStmt->fetchAll() as $p) {
                $snapshot[] = [
                    'paidOn' => $p['paid_on'],
                    'dueDate' => $p['due_date'],
                    'amount' => (float)$p['amount'],
                    'paymentType' => $p['payment_type'],
                ];
            }

            $hist->execute([
                'unit_id' => $unitId,
                'unit_number' => $unit ? (string)$unit['number'] : '-',
                'name' => $tenant['name'],
                'mobile' => $tenant['mobile'],
                'email' => $tenant['email'],
                'in' => $movedIn,
                'out' => $movedOut,
                'due_day' => $unit ? (int)$unit['due_day'] : null,
                'snap' => json_encode($snapshot),
            ]);

            $del->execute(['id' => $id]);
            $deleted += $del->rowCount();

            $left->execute(['u' => $unitId]);
            if ((int)$left->fetchColumn() === 0) {
                // Last tenant gone: the unit is vacant again and its due date, paid status and link are cleared.
                $vac->execute(['id' => $unitId]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AMCK delete tenant error: ' . $e->getMessage());
        failJson(500, 'Could not delete the tenant(s).');
    }

    sendJson(['deleted' => $deleted]);
}

failJson(405, 'Method not allowed.');