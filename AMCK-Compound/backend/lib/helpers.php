<?php
declare(strict_types=1);

/* ------------------------------------------------------------------
 * JSON helpers
 * ------------------------------------------------------------------ */

function readJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        failJson(400, 'Invalid JSON payload.');
    }
    return $decoded;
}

function failJson(int $code, string $message): void
{
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO && $GLOBALS['pdo']->inTransaction()) {
        $GLOBALS['pdo']->rollBack();
    }
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

function sendJson(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

/* ------------------------------------------------------------------
 * Authentication (stateless signed token in the Authorization header)
 * ------------------------------------------------------------------ */

function b64u(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function b64uDecode(string $text): string
{
    $decoded = base64_decode(strtr($text, '-_', '+/'), false);
    return $decoded === false ? '' : $decoded;
}

function bearerToken(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strtolower((string)$name) === 'authorization') {
                $header = (string)$value;
                break;
            }
        }
    }
    if (stripos($header, 'Bearer ') === 0) {
        return trim(substr($header, 7));
    }
    return '';
}

function authLandlord(PDO $pdo): ?array
{
    $row = $pdo->query('SELECT * FROM landlord ORDER BY id ASC LIMIT 1')->fetch();
    return $row ?: null;
}

function authIssueToken(string $secret, int $ttlSeconds = 43200): string
{
    $payload = b64u(json_encode(['exp' => time() + $ttlSeconds]));
    $signature = b64u(hash_hmac('sha256', $payload, $secret, true));
    return $payload . '.' . $signature;
}

function authCheckToken(PDO $pdo): bool
{
    $token = bearerToken();
    if ($token === '' || substr_count($token, '.') !== 1) {
        return false;
    }
    [$payload, $signature] = explode('.', $token, 2);
    $landlord = authLandlord($pdo);
    if (!$landlord || empty($landlord['token_secret'])) {
        return false;
    }
    $expected = b64u(hash_hmac('sha256', $payload, (string)$landlord['token_secret'], true));
    if (!hash_equals($expected, $signature)) {
        return false;
    }
    $data = json_decode(b64uDecode($payload), true);
    return is_array($data) && isset($data['exp']) && (int)$data['exp'] > time();
}

function requireAuth(): void
{
    global $pdo;
    if (!authCheckToken($pdo)) {
        failJson(401, 'Unauthorized. Please log in first.');
    }
}

/* ------------------------------------------------------------------
 * Dates
 * ------------------------------------------------------------------ */

function todayDate(): DateTimeImmutable
{
    return new DateTimeImmutable('today');
}

/** The given day of the month (capped to the month length) in the month of $ref. */
function dayOfMonthDate(DateTimeImmutable $ref, int $day): DateTimeImmutable
{
    $day = max(1, min(31, $day));
    $last = (int)$ref->format('t');
    return $ref->setDate((int)$ref->format('Y'), (int)$ref->format('m'), min($day, $last));
}

/** Same due day, one month after $isoDate. */
function addOneMonth(string $isoDate, int $dueDay): string
{
    $date = new DateTimeImmutable(substr($isoDate, 0, 10));
    $next = $date->modify('first day of next month');
    return dayOfMonthDate($next, $dueDay)->format('Y-m-d');
}

/** Same due day, one month before $isoDate (used to find the month an advance payment covers). */
function subOneMonth(string $isoDate, int $dueDay): string
{
    $date = new DateTimeImmutable(substr($isoDate, 0, 10));
    $prev = $date->modify('first day of previous month');
    return dayOfMonthDate($prev, $dueDay)->format('Y-m-d');
}

/** First date on or after $fromIso that falls on $dueDay. */
function nextDueFromDay(int $dueDay, string $fromIso): string
{
    $from = new DateTimeImmutable(substr($fromIso, 0, 10));
    $thisMonth = dayOfMonthDate($from, $dueDay);
    if ($thisMonth >= $from) {
        return $thisMonth->format('Y-m-d');
    }
    return dayOfMonthDate($from->modify('first day of next month'), $dueDay)->format('Y-m-d');
}

function parseIsoDate(string $text): ?DateTimeImmutable
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
    if (!$dt || $dt->format('Y-m-d') !== $text) {
        return null;
    }
    return $dt;
}

/* ------------------------------------------------------------------
 * Rent status. ONE place for the rule, used by every endpoint and job.
 *
 * Until the ADVANCE is paid, the oldest unpaid date is the MOVE-IN date (= next due date minus one month).
 * After the advance, the oldest unpaid date is the next due date itself.
 *
 *   Paid     : the unit has a payment and its next due date is still ahead.
 *   Pending  : the oldest unpaid date is today or still ahead (a tenant who has not moved in yet is Pending).
 *   Overdue  : the oldest unpaid date has passed. An advance that was not paid on move-in day is overdue too.
 * Every tenant in a unit shares this status, due date and balance.
 * ------------------------------------------------------------------ */

function unitFinance(array $unit, DateTimeImmutable $today): array
{
    $status = null;
    $cycles = 0;
    $daysOverdue = 0;
    $oldestDue = null;

    if (($unit['occupancy'] ?? '') === 'occupied' && !empty($unit['due_date'])) {
        $due = new DateTimeImmutable(substr((string)$unit['due_date'], 0, 10));
        $dueDay = max(1, min(31, (int)$unit['due_day']));

        // Nothing paid yet: the advance (move-in date) is the oldest thing owed.
        $advanceUnpaid = empty($unit['last_paid_on']);
        $oldest = $advanceUnpaid
            ? new DateTimeImmutable(subOneMonth($due->format('Y-m-d'), $dueDay))
            : $due;

        if ($oldest < $today) {
            $cursor = $oldest;
            while ($cursor < $today && $cycles < 600) {
                $cycles++;
                $cursor = dayOfMonthDate($cursor->modify('first day of next month'), $dueDay);
            }
            $status = 'Overdue';
            $daysOverdue = (int)$oldest->diff($today)->days;
            $oldestDue = $oldest->format('Y-m-d');
        } elseif ($due == $today || $oldest == $today) {
            $status = 'Pending';
        } else {
            $status = !empty($unit['last_paid_on']) ? 'Paid' : 'Pending';
        }
    }

    return [
        'status' => $status,
        'cyclesDue' => $cycles,
        'balance' => round($cycles * (float)$unit['rent'], 2),
        'daysOverdue' => $daysOverdue,
        // The oldest unpaid date (only while overdue). Shown as "Oldest Due Date" and in overdue emails.
        'oldestDueDate' => $oldestDue,
    ];
}

/* ------------------------------------------------------------------
 * Tokens and links
 * ------------------------------------------------------------------ */

function newToken(): string
{
    return bin2hex(random_bytes(16));
}

function newId(string $prefix): string
{
    return $prefix . bin2hex(random_bytes(6));
}

function frontendBase(): string
{
    return rtrim(cfg('AMCK_FRONTEND_URL', 'http://localhost/AMCK-Compound/frontend'), '/');
}

function profileLink(string $token): string
{
    return frontendBase() . '/tenant-profile.html?t=' . rawurlencode($token);
}

/** Returns the unit's profile token, creating one if the unit has none. */
function ensureProfileToken(PDO $pdo, string $unitId): string
{
    $sel = $pdo->prepare('SELECT profile_token FROM units WHERE id = :id');
    $sel->execute(['id' => $unitId]);
    $token = (string)($sel->fetchColumn() ?: '');
    if ($token !== '') {
        return $token;
    }
    $token = newToken();
    $upd = $pdo->prepare("UPDATE units SET profile_token = :t WHERE id = :id AND (profile_token IS NULL OR profile_token = '')");
    $upd->execute(['t' => $token, 'id' => $unitId]);
    $sel->execute(['id' => $unitId]);
    return (string)($sel->fetchColumn() ?: $token);
}

/* ------------------------------------------------------------------
 * Data loaders
 * ------------------------------------------------------------------ */

function groupedTenants(PDO $pdo): array
{
    $grouped = [];
    foreach ($pdo->query('SELECT * FROM tenants ORDER BY name ASC')->fetchAll() as $t) {
        $grouped[$t['unit_id']][] = [
            'id' => $t['id'],
            'unitId' => $t['unit_id'],
            'name' => $t['name'],
            'mobile' => $t['mobile'],
            'email' => $t['email'],
            'movedInOn' => $t['moved_in_on'] ?? null,
        ];
    }
    return $grouped;
}

function unitTenantRows(PDO $pdo, string $unitId): array
{
    $stmt = $pdo->prepare('SELECT id, name, mobile, email FROM tenants WHERE unit_id = :u ORDER BY name ASC');
    $stmt->execute(['u' => $unitId]);
    return $stmt->fetchAll();
}

function imageIdsByUnit(PDO $pdo): array
{
    $map = [];
    $rows = $pdo->query('SELECT id, unit_id FROM unit_images ORDER BY unit_id, sort_order ASC, created_at ASC')->fetchAll();
    foreach ($rows as $r) {
        $map[$r['unit_id']][] = $r['id'];
    }
    return $map;
}

/**
 * Payments that belong to the unit's CURRENT occupancy only.
 * $payments must be sorted newest first. Every occupancy starts with exactly one ADVANCE payment,
 * so the current occupancy is "the newest advance and everything after it".
 * A vacant unit, or a unit that has not paid anything yet, has none: payments of tenants who already left are
 * kept in the Tenant History, not repeated on the unit. The current deposit (if recorded) is included.
 */
function currentOccupancyPayments(array $payments, array $unit): array
{
    if (($unit['occupancy'] ?? '') !== 'occupied') {
        return [];
    }

    $keep = [];
    // Rent payments: from the newest ADVANCE onward (the advance starts every occupancy).
    if (!empty($unit['last_paid_on'])) {
        foreach ($payments as $i => $p) {
            $keep[$i] = true;
            if (($p['payment_type'] ?? '') === 'advance') {
                break;
            }
        }
    }
    // The 1-month deposit of the current tenants. It may be older than the advance (paid first), so it is
    // picked on its own. The deposit date on the unit is cleared when the unit becomes vacant.
    if (!empty($unit['deposit_paid_on'])) {
        foreach ($payments as $i => $p) {
            if (($p['payment_type'] ?? '') === 'deposit') {
                $keep[$i] = true;
                break;
            }
        }
    }

    $kept = [];
    foreach ($payments as $i => $p) {
        if (isset($keep[$i])) {
            $kept[] = $p;
        }
    }
    return $kept;
}

/**
 * The dashboard numbers for ONE month ($month = 'YYYY-MM', default: this month).
 * Also used by the Landlord Summary job (this month).
 *
 * A unit belongs to a month only from the month of its MOVE-IN date on: tenants who were added in advance
 * (move-in date in a later month) are not part of earlier months.
 *   Total Units   : all units now.
 *   Occupied      : units that belong to the month. Vacant = Total - Occupied.
 *   Expected Rent : rent of the units that belong to the month.
 *   Collected     : payments recorded (paid_on) in that month.
 *   Paid/Pending/Overdue (units that belong to the month):
 *     this month   -> the live status of the unit (same as Rent & Payments)
 *     earlier month-> Paid if a payment covered a due date in that month, otherwise Overdue
 *     later month  -> Pending (rent is expected, nothing is due yet)
 * "Units with unpaid balance" and "due soon" always describe TODAY.
 */
function buildDashboard(PDO $pdo, DateTimeImmutable $today, ?string $month = null): array
{
    $currentMonth = $today->format('Y-m');
    if ($month === null || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)
        || (int)substr($month, 0, 4) < 2000 || (int)substr($month, 0, 4) > 2100) {
        $month = $currentMonth;
    }
    $monthFirst = new DateTimeImmutable($month . '-01');
    $monthStart = $monthFirst->format('Y-m-d');
    $monthEnd = $monthFirst->format('Y-m-t');
    $isCurrent = ($month === $currentMonth);
    $isPast = ($month < $currentMonth);

    $units = $pdo->query('SELECT * FROM units')->fetchAll();
    usort($units, static function (array $a, array $b): int {
        return strnatcasecmp((string)$a['number'], (string)$b['number']);
    });
    $tenantsByUnit = groupedTenants($pdo);

    // Earliest move-in date of each unit's current tenants.
    $moveIns = [];
    $miRows = $pdo->query(
        'SELECT unit_id, MIN(COALESCE(moved_in_on, DATE(created_at))) AS mi FROM tenants GROUP BY unit_id'
    )->fetchAll();
    foreach ($miRows as $r) {
        $moveIns[(string)$r['unit_id']] = substr((string)$r['mi'], 0, 10);
    }

    // Units that have a payment covering a due date inside the chosen month.
    $coveredUnits = [];
    $covStmt = $pdo->prepare("SELECT DISTINCT unit_id FROM payments WHERE payment_type <> 'deposit' AND due_date BETWEEN :s AND :e");
    $covStmt->execute(['s' => $monthStart, 'e' => $monthEnd]);
    foreach ($covStmt->fetchAll() as $r) {
        $coveredUnits[(string)$r['unit_id']] = true;
    }

    $occupied = 0;
    $paid = 0;
    $pending = 0;
    $overdue = 0;
    $expected = 0.0;
    $unpaidUnits = [];
    $dueSoon = [];
    $horizon = $today->modify('+7 days');

    foreach ($units as $u) {
        $id = (string)$u['id'];
        $isOccupiedNow = ($u['occupancy'] === 'occupied');
        $fin = unitFinance($u, $today);

        // Does this unit belong to the chosen month?
        $movedIn = $moveIns[$id] ?? null;
        $movedInByMonthEnd = $isOccupiedNow && ($movedIn === null || $movedIn <= $monthEnd);
        $belongs = $isCurrent
            ? $movedInByMonthEnd
            : ($movedInByMonthEnd || isset($coveredUnits[$id]));

        if ($belongs) {
            $occupied++;
            $expected += (float)$u['rent'];

            if ($isCurrent) {
                $status = $fin['status'];
            } elseif (isset($coveredUnits[$id])) {
                $status = 'Paid';
            } elseif ($isPast) {
                $status = 'Overdue';
            } else {
                $status = 'Pending';
            }
            if ($status === 'Paid') {
                $paid++;
            } elseif ($status === 'Pending') {
                $pending++;
            } elseif ($status === 'Overdue') {
                $overdue++;
            }
        }

        $tenants = $tenantsByUnit[$id] ?? [];

        if ($fin['balance'] > 0) {
            $unpaidUnits[] = [
                'id' => $u['id'],
                'number' => $u['number'],
                'rent' => (float)$u['rent'],
                'dueDay' => (int)$u['due_day'],
                'dueDate' => $fin['oldestDueDate'] ?? $u['due_date'],
                'lastPaidOn' => $u['last_paid_on'],
                'paymentStatus' => $fin['status'],
                'cyclesDue' => $fin['cyclesDue'],
                'daysOverdue' => $fin['daysOverdue'],
                'balance' => $fin['balance'],
                'tenants' => $tenants,
            ];
        }

        if ($isOccupiedNow && !empty($u['due_date']) && $fin['status'] !== 'Overdue') {
            $due = new DateTimeImmutable(substr((string)$u['due_date'], 0, 10));
            if ($due >= $today && $due <= $horizon) {
                $dueSoon[] = [
                    'id' => $u['id'],
                    'number' => $u['number'],
                    'rent' => (float)$u['rent'],
                    'dueDate' => $due->format('Y-m-d'),
                    'paymentStatus' => $fin['status'],
                    'tenants' => $tenants,
                ];
            }
        }
    }

    usort($unpaidUnits, static function (array $a, array $b): int {
        return $b['balance'] <=> $a['balance'];
    });
    usort($dueSoon, static function (array $a, array $b): int {
        return strcmp($a['dueDate'], $b['dueDate']);
    });

    $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_type <> 'deposit' AND paid_on BETWEEN :s AND :e");
    $payStmt->execute(['s' => $monthStart, 'e' => $monthEnd]);
    $collected = (float)$payStmt->fetchColumn();

    $totalUnpaid = 0.0;
    foreach ($unpaidUnits as $item) {
        $totalUnpaid += $item['balance'];
    }

    return [
        'month' => $month,
        'currentMonth' => $currentMonth,
        'stats' => [
            'total' => count($units),
            'occupied' => $occupied,
            'vacant' => count($units) - $occupied,
            'paid' => $paid,
            'pending' => $pending,
            'overdue' => $overdue,
            'expected' => round($expected, 2),
            'collected' => round($collected, 2),
        ],
        'unpaidUnits' => $unpaidUnits,
        'totalUnpaidBalance' => round($totalUnpaid, 2),
        'dueSoon' => $dueSoon,
    ];
}

/* ------------------------------------------------------------------
 * Validation
 * ------------------------------------------------------------------ */

/**
 * Whole number check. Returns [value|null, error|null]. Empty input gives [null, null].
 * At most 2 digits, so "1000", "11" (when max is 10), "1.5" and "abc" are all rejected.
 */
function parseWholeNumber($raw, string $label, int $min, int $max): array
{
    if ($raw === null || $raw === '') {
        return [null, null];
    }
    $message = $label . ' must be a whole number from ' . $min . ' to ' . $max . '.';
    if (is_int($raw)) {
        $text = (string)$raw;
    } elseif (is_float($raw) && floor($raw) == $raw) {
        $text = (string)(int)$raw;
    } elseif (is_string($raw)) {
        $text = trim($raw);
    } else {
        return [null, $message];
    }
    if (!preg_match('/^\d{1,2}$/', $text)) {
        return [null, $message];
    }
    $number = (int)$text;
    if ($number < $min || $number > $max) {
        return [null, $message];
    }
    return [$number, null];
}

/** Returns an error message, or null when the unit number is valid (1 to 999, digits only). */
function validateUnitNumber(string $number): ?string
{
    if (!preg_match('/^[1-9][0-9]{0,2}$/', $number)) {
        return 'Unit number must be digits only, from 1 to 999 (1 to 3 digits).';
    }
    return null;
}

/** Returns [amount|null, error|null] for a rent amount. */
function parseRent($raw): array
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return [null, 'Enter a valid rent amount.'];
    }
    $amount = round((float)$raw, 2);
    if (!is_finite($amount) || $amount <= 0 || $amount > 9999999) {
        return [null, 'Rent must be more than 0 and not more than 9,999,999.'];
    }
    return [$amount, null];
}