<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = todayDate();
$todayIso = $today->format('Y-m-d');

function formatPayment(array $p): array
{
    return [
        'id' => $p['id'],
        'unitId' => $p['unit_id'],
        'unitNumber' => $p['unit_number'],
        'tenants' => $p['tenants'],
        'amount' => (float)$p['amount'],
        'dueDate' => $p['due_date'],
        'paidOn' => $p['paid_on'],
        'paymentType' => $p['payment_type'],
        'createdAt' => (int)$p['created_at'],
    ];
}

if ($method === 'GET') {
    $columns = 'id, unit_id, unit_number, tenants, amount, due_date, paid_on, payment_type, created_at';
    $unitId = $_GET['unitId'] ?? null;

    if ($unitId) {
        $stmt = $pdo->prepare("SELECT {$columns} FROM payments WHERE unit_id = :u ORDER BY paid_on DESC, created_at DESC");
        $stmt->execute(['u' => (string)$unitId]);

        // On a unit, show only the payments of the CURRENT tenants. Payments of tenants who already
        // left are kept in the unit's Tenant History instead of being repeated here.
        $uStmt = $pdo->prepare('SELECT occupancy, last_paid_on, deposit_paid_on FROM units WHERE id = :u');
        $uStmt->execute(['u' => (string)$unitId]);
        $unitRow = $uStmt->fetch() ?: ['occupancy' => 'vacant', 'last_paid_on' => null, 'deposit_paid_on' => null];
        $rows = [];
        foreach (currentOccupancyPayments($stmt->fetchAll(), $unitRow) as $p) {
            $rows[] = formatPayment($p);
        }
        sendJson(['payments' => $rows]);
    } else {
        $stmt = $pdo->query("SELECT {$columns} FROM payments ORDER BY paid_on DESC, created_at DESC");
    }

    $rows = [];
    foreach ($stmt->fetchAll() as $p) {
        $rows[] = formatPayment($p);
    }
    sendJson(['payments' => $rows]);
}

if ($method === 'POST') {
    $data = readJsonInput();
    $unitId = trim((string)($data['unitId'] ?? ''));
    if ($unitId === '') {
        failJson(400, 'Unit ID is required.');
    }

    $paymentId = newId('p');
    $createdAt = (int)(microtime(true) * 1000);

    /* ------------------------------------------------------------------
     * RECORD DEPOSIT: the unit's 1-month deposit (type "deposit"). It is NOT rent: it does not change the
     * due date, the paid status or the advance, and it is not counted in the dashboard's rent figures.
     * It can only be recorded AFTER the advance, and once per occupancy.
     * ------------------------------------------------------------------ */
    if (($data['type'] ?? '') === 'deposit') {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT * FROM units WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $unitId]);
            $unit = $lock->fetch();

            if (!$unit || $unit['occupancy'] !== 'occupied') {
                failJson(400, 'A deposit can only be recorded for an occupied unit.');
            }
            if (empty($unit['requires_deposit'])) {
                failJson(400, 'This unit does not require a deposit.');
            }
            if (!empty($unit['deposit_paid_on'])) {
                failJson(409, 'The deposit of this unit was already recorded.');
            }
            if (empty($unit['last_paid_on'])) {
                failJson(409, 'Record the advance payment first, then the deposit.');
            }

            $tStmt = $pdo->prepare('SELECT name FROM tenants WHERE unit_id = :u ORDER BY name ASC');
            $tStmt->execute(['u' => $unitId]);
            $names = array_map(static function (array $r): string {
                return (string)$r['name'];
            }, $tStmt->fetchAll());
            if (count($names) === 0) {
                failJson(400, 'This unit has no tenants.');
            }

            $depAmount = $unit['deposit_amount'] !== null ? round((float)$unit['deposit_amount'], 2) : round((float)$unit['rent'], 2);
            $tenantsJoined = implode(', ', $names);

            $ins = $pdo->prepare(
                'INSERT INTO payments (id, unit_id, unit_number, tenants, amount, due_date, paid_on, payment_type, created_at)
                 VALUES (:id, :unit_id, :unit_number, :tenants, :amount, :due_date, :paid_on, :payment_type, :created_at)'
            );
            $ins->execute([
                'id' => $paymentId,
                'unit_id' => $unitId,
                'unit_number' => $unit['number'],
                'tenants' => $tenantsJoined,
                'amount' => $depAmount,
                'due_date' => $todayIso,
                'paid_on' => $todayIso,
                'payment_type' => 'deposit',
                'created_at' => $createdAt,
            ]);

            $pdo->prepare('UPDATE units SET deposit_amount = :a, deposit_paid_on = :d WHERE id = :id')
                ->execute(['a' => $depAmount, 'd' => $todayIso, 'id' => $unitId]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('AMCK deposit error: ' . $e->getMessage());
            failJson(500, 'Failed to record the deposit.');
        }

        // Receipt emails go out AFTER the deposit is saved. A failed email never undoes it.
        $emailsSent = 0;
        $emailsFailed = 0;
        $emailError = '';
        try {
            $link = profileLink(ensureProfileToken($pdo, $unitId));
            $mailStmt = $pdo->prepare('SELECT name, email FROM tenants WHERE unit_id = :u');
            $mailStmt->execute(['u' => $unitId]);
            foreach ($mailStmt->fetchAll() as $tenant) {
                $to = trim((string)($tenant['email'] ?? ''));
                $ok = false;
                if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
                    $ok = sendDepositReceipt($to, (string)$tenant['name'], (string)$unit['number'], $depAmount, $link);
                    if (!$ok && $emailError === '') {
                        $emailError = mailError();
                    }
                } else {
                    $emailError = $emailError !== '' ? $emailError : 'A tenant has no valid email address.';
                }
                if ($ok) {
                    $emailsSent++;
                } else {
                    $emailsFailed++;
                }
            }
        } catch (Throwable $e) {
            error_log('AMCK deposit email error: ' . $e->getMessage());
            $emailsFailed++;
            $emailError = $emailError !== '' ? $emailError : $e->getMessage();
        }

        sendJson([
            'payment' => [
                'id' => $paymentId,
                'unitId' => $unitId,
                'unitNumber' => $unit['number'],
                'tenants' => $tenantsJoined,
                'amount' => $depAmount,
                'dueDate' => $todayIso,
                'paidOn' => $todayIso,
                'paymentType' => 'deposit',
                'createdAt' => $createdAt,
            ],
            'emailsSent' => $emailsSent,
            'emailsFailed' => $emailsFailed,
            'emailError' => $emailError,
        ], 201);
    }

    $pdo->beginTransaction();
    try {
        // Lock the unit row so a double click or two tabs cannot record two payments.
        $lock = $pdo->prepare('SELECT * FROM units WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $unitId]);
        $unit = $lock->fetch();

        if (!$unit || $unit['occupancy'] !== 'occupied' || empty($unit['due_date'])) {
            failJson(400, 'Only occupied units can be marked as paid.');
        }

        $fin = unitFinance($unit, $today);
        if ($fin['status'] === 'Paid') {
            failJson(409, 'This unit is already paid until ' . $unit['due_date'] . '.');
        }

        $tStmt = $pdo->prepare('SELECT name FROM tenants WHERE unit_id = :u ORDER BY name ASC');
        $tStmt->execute(['u' => $unitId]);
        $tenantNames = array_map(
            static function (array $r): string {
                return (string)$r['name'];
            },
            $tStmt->fetchAll()
        );
        if (count($tenantNames) === 0) {
            failJson(400, 'This unit has no tenants.');
        }

        // The unit's first payment since it was occupied is the ADVANCE (one month of rent, no deposit).
        //   Advance : pays for the MOVE-IN month. The unit's due date already is "move-in date + 1 month",
        //             so recording the advance leaves the next due date exactly where it is.
        //             EXCEPTION: if the advance is recorded BEFORE the move-in date, the move-in date becomes
        //             today (the day the advance is recorded), and the due day and next due date follow it.
        //   Monthly : pays for the current due date, and the next due date moves one month ahead.
        $isFirst = empty($unit['last_paid_on']);
        $paymentType = $isFirst ? 'advance' : 'monthly';
        $amount = round((float)$unit['rent'], 2);
        $dueDay = (int)$unit['due_day'];

        $moveInMovedUp = false;
        if ($isFirst) {
            $miStmt = $pdo->prepare('SELECT MIN(moved_in_on) FROM tenants WHERE unit_id = :u');
            $miStmt->execute(['u' => $unitId]);
            $movedIn = substr((string)($miStmt->fetchColumn() ?: ''), 0, 10);
            $dueIso = substr((string)$unit['due_date'], 0, 10);

            if ($movedIn !== '' && $movedIn > $todayIso) {
                // Paid before the tenants moved in: they are treated as moved in today.
                $moveInMovedUp = true;
                $pdo->prepare('UPDATE tenants SET moved_in_on = :d WHERE unit_id = :u AND moved_in_on > :d2')
                    ->execute(['d' => $todayIso, 'u' => $unitId, 'd2' => $todayIso]);
                $movedIn = $todayIso;
                $dueDay = (int)$today->format('j');
                $dueIso = addOneMonth($todayIso, $dueDay);
            }

            // Normally the covered date is the move-in date. If it is missing or not before the
            // next due date (old data), use "one month before the next due date" instead.
            $coveredDue = ($movedIn !== '' && $movedIn < $dueIso) ? $movedIn : subOneMonth($dueIso, $dueDay);
            $nextDue = $dueIso;
        } else {
            $coveredDue = (string)$unit['due_date'];
            $nextDue = addOneMonth($coveredDue, $dueDay);
        }
        $tenantsJoined = implode(', ', $tenantNames);

        $ins = $pdo->prepare(
            'INSERT INTO payments (id, unit_id, unit_number, tenants, amount, due_date, paid_on, payment_type, created_at)
             VALUES (:id, :unit_id, :unit_number, :tenants, :amount, :due_date, :paid_on, :payment_type, :created_at)'
        );
        $ins->execute([
            'id' => $paymentId,
            'unit_id' => $unitId,
            'unit_number' => $unit['number'],
            'tenants' => $tenantsJoined,
            'amount' => $amount,
            'due_date' => $coveredDue,
            'paid_on' => $todayIso,
            'payment_type' => $paymentType,
            'created_at' => $createdAt,
        ]);

        $upd = $pdo->prepare('UPDATE units SET due_date = :due_date, due_day = :due_day, last_paid_on = :paid WHERE id = :id');
        $upd->execute(['due_date' => $nextDue, 'due_day' => $dueDay, 'paid' => $todayIso, 'id' => $unitId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AMCK payment error: ' . $e->getMessage());
        failJson(500, 'Failed to record payment.');
    }

    // Emails go out AFTER the payment is saved. A failed email never undoes the payment.
    $emailsSent = 0;
    $emailsFailed = 0;
    $emailError = '';

    try {
        $token = ensureProfileToken($pdo, $unitId);
        $link = profileLink($token);

        $mailStmt = $pdo->prepare('SELECT name, email FROM tenants WHERE unit_id = :u');
        $mailStmt->execute(['u' => $unitId]);

        foreach ($mailStmt->fetchAll() as $tenant) {
            $to = trim((string)($tenant['email'] ?? ''));
            $ok = false;
            if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $ok = $isFirst
                    ? sendWelcomeFirstPayment($to, (string)$tenant['name'], (string)$unit['number'], $amount, $coveredDue, $nextDue, $link)
                    : sendReceipt($to, (string)$tenant['name'], (string)$unit['number'], $amount, $coveredDue, $nextDue, $link);
                if (!$ok && $emailError === '') {
                    $emailError = mailError();
                }
            } else {
                $emailError = $emailError !== '' ? $emailError : 'A tenant has no valid email address.';
            }
            if ($ok) {
                $emailsSent++;
            } else {
                $emailsFailed++;
            }
        }
    } catch (Throwable $e) {
        error_log('AMCK receipt email error: ' . $e->getMessage());
        $emailsFailed++;
        $emailError = $emailError !== '' ? $emailError : $e->getMessage();
    }

    sendJson([
        'payment' => [
            'id' => $paymentId,
            'unitId' => $unitId,
            'unitNumber' => $unit['number'],
            'tenants' => $tenantsJoined,
            'amount' => $amount,
            'dueDate' => $coveredDue,
            'paidOn' => $todayIso,
            'paymentType' => $paymentType,
            'createdAt' => $createdAt,
        ],
        'nextDueDate' => $nextDue,
        'moveInDate' => $isFirst ? $coveredDue : null,
        'moveInMovedUp' => $moveInMovedUp,
        'emailType' => $isFirst ? 'welcome' : 'receipt',
        'emailsSent' => $emailsSent,
        'emailsFailed' => $emailsFailed,
        'emailError' => $emailError,
    ], 201);
}

failJson(405, 'Method not allowed.');