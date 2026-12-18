<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');

const RESET_MAX_ATTEMPTS = 5;
const RESET_TTL_SECONDS = 600;   // 10 minutes
const LOGIN_MAX_FAILURES = 5;
const LOGIN_LOCK_SECONDS = 300;  // 5 minutes
const MIN_PASSWORD_LENGTH = 8;

function checkNewPassword(string $password, string $confirm): void
{
    if (strlen($password) < MIN_PASSWORD_LENGTH) {
        failJson(400, 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.');
    }
    if ($password !== $confirm) {
        failJson(400, 'Password and confirmation do not match.');
    }
}

function tokenResponse(array $landlord): array
{
    return [
        'authenticated' => true,
        'user' => 'Admin',
        'token' => authIssueToken((string)$landlord['token_secret']),
    ];
}

/* ---------- status ---------- */
if ($method === 'GET' && ($action === 'status' || $action === '')) {
    $landlord = authLandlord($pdo);
    sendJson([
        'authenticated' => $landlord !== null && authCheckToken($pdo),
        'setupRequired' => $landlord === null,
    ]);
}

if ($method !== 'POST') {
    failJson(405, 'Method or action not allowed.');
}

$data = readJsonInput();

/* ---------- first-run setup (only while the landlord table is empty) ---------- */
if ($action === 'setup') {
    if (authLandlord($pdo) !== null) {
        failJson(409, 'Setup is already complete. Please log in.');
    }
    $email = trim((string)($data['email'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $confirm = (string)($data['confirm'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
        failJson(400, 'Enter a valid email address.');
    }
    checkNewPassword($password, $confirm);

    $secret = bin2hex(random_bytes(32));
    try {
        // id is fixed to 1, so a second setup can never insert another landlord.
        $ins = $pdo->prepare(
            'INSERT INTO landlord (id, email, password_hash, token_secret) VALUES (1, :email, :hash, :secret)'
        );
        $ins->execute([
            'email' => $email,
            'hash' => password_hash($password, PASSWORD_DEFAULT),
            'secret' => $secret,
        ]);
    } catch (PDOException $e) {
        failJson(409, 'Setup is already complete. Please log in.');
    }

    $landlord = authLandlord($pdo);
    sendJson(tokenResponse($landlord), 201);
}

/* ---------- login ---------- */
if ($action === 'login') {
    $landlord = authLandlord($pdo);
    if ($landlord === null) {
        failJson(409, 'No landlord account yet. Please complete the first-time setup.');
    }

    if (!empty($landlord['locked_until']) && strtotime((string)$landlord['locked_until']) > time()) {
        failJson(429, 'Too many wrong attempts. Please wait a few minutes and try again.');
    }

    $password = (string)($data['password'] ?? '');
    if ($password === '' || !password_verify($password, (string)$landlord['password_hash'])) {
        $failures = (int)$landlord['failed_logins'] + 1;
        if ($failures >= LOGIN_MAX_FAILURES) {
            $upd = $pdo->prepare('UPDATE landlord SET failed_logins = 0, locked_until = :until WHERE id = :id');
            $upd->execute(['until' => date('Y-m-d H:i:s', time() + LOGIN_LOCK_SECONDS), 'id' => $landlord['id']]);
        } else {
            $upd = $pdo->prepare('UPDATE landlord SET failed_logins = :f WHERE id = :id');
            $upd->execute(['f' => $failures, 'id' => $landlord['id']]);
        }
        failJson(401, 'Incorrect password.');
    }

    $pdo->prepare('UPDATE landlord SET failed_logins = 0, locked_until = NULL WHERE id = :id')
        ->execute(['id' => $landlord['id']]);
    sendJson(tokenResponse($landlord));
}

/* ---------- logout (the token is simply discarded by the browser) ---------- */
if ($action === 'logout') {
    sendJson(['authenticated' => false]);
}

/* ---------- change password (logged in) ---------- */
if ($action === 'change-password') {
    requireAuth();
    $landlord = authLandlord($pdo);
    $current = (string)($data['currentPassword'] ?? '');
    $new = (string)($data['newPassword'] ?? '');
    $confirm = (string)($data['confirm'] ?? '');

    if ($landlord === null || !password_verify($current, (string)$landlord['password_hash'])) {
        failJson(400, 'Current password is incorrect.');
    }
    checkNewPassword($new, $confirm);

    // A new token_secret signs out every other session. The caller gets a fresh token.
    $secret = bin2hex(random_bytes(32));
    $upd = $pdo->prepare('UPDATE landlord SET password_hash = :h, token_secret = :s WHERE id = :id');
    $upd->execute(['h' => password_hash($new, PASSWORD_DEFAULT), 's' => $secret, 'id' => $landlord['id']]);

    $landlord['token_secret'] = $secret;
    $response = tokenResponse($landlord);
    $response['message'] = 'Password changed.';
    sendJson($response);
}

/* ---------- change landlord email (logged in): password + 6-digit code sent to the NEW email ---------- */
function emailChangeProof(string $secret, string $email, int $expires, string $code): string
{
    return hash_hmac('sha256', $code, $secret . '|' . strtolower($email) . '|' . $expires);
}

if ($action === 'request-email-change') {
    requireAuth();
    $landlord = authLandlord($pdo);
    $password = (string)($data['password'] ?? '');
    $newEmail = trim((string)($data['newEmail'] ?? ''));

    if ($landlord === null || !password_verify($password, (string)$landlord['password_hash'])) {
        failJson(400, 'Password is incorrect.');
    }
    if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 120) {
        failJson(400, 'Enter a valid email address.');
    }
    if (strcasecmp($newEmail, (string)$landlord['email']) === 0) {
        failJson(400, 'That is already the saved email.');
    }

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expires = time() + RESET_TTL_SECONDS;
    $payload = b64u(json_encode([
        'e' => $newEmail,
        'x' => $expires,
        'h' => emailChangeProof((string)$landlord['token_secret'], $newEmail, $expires, $code),
    ]));
    $signature = b64u(hash_hmac('sha256', $payload, (string)$landlord['token_secret'], true));

    if (!sendEmailChangeCodeEmail($newEmail, $code)) {
        failJson(502, 'Could not send the code to that email: ' . (mailError() !== '' ? mailError() : 'unknown error.'));
    }
    sendJson([
        'changeToken' => $payload . '.' . $signature,
        'message' => 'A 6-digit code was sent to ' . $newEmail . '. It expires in 10 minutes.',
    ]);
}

if ($action === 'confirm-email-change') {
    requireAuth();
    $landlord = authLandlord($pdo);
    $code = trim((string)($data['code'] ?? ''));
    $token = (string)($data['changeToken'] ?? '');
    $invalid = 'Invalid or expired code.';

    $parts = explode('.', $token);
    if ($landlord === null || count($parts) !== 2 || !preg_match('/^\d{6}$/', $code)) {
        failJson(400, $invalid);
    }
    $secret = (string)$landlord['token_secret'];
    $expected = b64u(hash_hmac('sha256', $parts[0], $secret, true));
    if (!hash_equals($expected, $parts[1])) {
        failJson(400, $invalid);
    }
    $claim = json_decode(b64uDecode($parts[0]), true);
    if (!is_array($claim) || !isset($claim['e'], $claim['x'], $claim['h']) || (int)$claim['x'] < time()) {
        failJson(400, $invalid);
    }
    $newEmail = (string)$claim['e'];
    if (!hash_equals(emailChangeProof($secret, $newEmail, (int)$claim['x'], $code), (string)$claim['h'])) {
        failJson(400, $invalid);
    }

    $oldEmail = (string)$landlord['email'];
    $pdo->prepare(
        'UPDATE landlord SET email = :e, reset_code_hash = NULL, reset_expires_at = NULL, reset_attempts = 0 WHERE id = :id'
    )->execute(['e' => $newEmail, 'id' => $landlord['id']]);

    sendLandlordEmailChangedNotice($oldEmail, $newEmail);
    sendJson(['email' => $newEmail, 'message' => 'Landlord email changed.']);
}

/* ---------- forgot password: email a 6-digit code ---------- */
if ($action === 'forgot-password') {
    $email = trim((string)($data['email'] ?? ''));
    $generic = ['message' => 'If that is the saved landlord email, a 6-digit code has been sent. It expires in 10 minutes.'];

    $landlord = authLandlord($pdo);
    if ($landlord !== null && $email !== '' && strcasecmp($email, (string)$landlord['email']) === 0) {
        // Do not send more than one code per minute.
        $sentRecently = !empty($landlord['reset_expires_at'])
            && (strtotime((string)$landlord['reset_expires_at']) - RESET_TTL_SECONDS) > (time() - 60);

        if (!$sentRecently) {
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $upd = $pdo->prepare(
                'UPDATE landlord SET reset_code_hash = :h, reset_expires_at = :exp, reset_attempts = 0 WHERE id = :id'
            );
            $upd->execute([
                'h' => password_hash($code, PASSWORD_DEFAULT),
                'exp' => date('Y-m-d H:i:s', time() + RESET_TTL_SECONDS),
                'id' => $landlord['id'],
            ]);
            // A failed send never changes the answer the browser gets.
            sendResetCodeEmail((string)$landlord['email'], $code);
        }
    }
    sendJson($generic);
}

/* ---------- reset password with the code ---------- */
if ($action === 'reset-password') {
    $email = trim((string)($data['email'] ?? ''));
    $code = trim((string)($data['code'] ?? ''));
    $new = (string)($data['newPassword'] ?? '');
    $confirm = (string)($data['confirm'] ?? '');
    $invalid = 'Invalid or expired code.';

    checkNewPassword($new, $confirm);

    $landlord = authLandlord($pdo);
    if (
        $landlord === null
        || $email === ''
        || strcasecmp($email, (string)$landlord['email']) !== 0
        || empty($landlord['reset_code_hash'])
        || empty($landlord['reset_expires_at'])
        || strtotime((string)$landlord['reset_expires_at']) < time()
        || (int)$landlord['reset_attempts'] >= RESET_MAX_ATTEMPTS
    ) {
        failJson(400, $invalid);
    }

    if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, (string)$landlord['reset_code_hash'])) {
        $attempts = (int)$landlord['reset_attempts'] + 1;
        if ($attempts >= RESET_MAX_ATTEMPTS) {
            // Too many wrong guesses: throw the code away.
            $pdo->prepare('UPDATE landlord SET reset_code_hash = NULL, reset_expires_at = NULL, reset_attempts = 0 WHERE id = :id')
                ->execute(['id' => $landlord['id']]);
        } else {
            $pdo->prepare('UPDATE landlord SET reset_attempts = :a WHERE id = :id')
                ->execute(['a' => $attempts, 'id' => $landlord['id']]);
        }
        failJson(400, $invalid);
    }

    // Correct code: set the new password, burn the code (one use), sign out old sessions.
    $upd = $pdo->prepare(
        'UPDATE landlord SET password_hash = :h, token_secret = :s, reset_code_hash = NULL, '
        . 'reset_expires_at = NULL, reset_attempts = 0, failed_logins = 0, locked_until = NULL WHERE id = :id'
    );
    $upd->execute([
        'h' => password_hash($new, PASSWORD_DEFAULT),
        's' => bin2hex(random_bytes(32)),
        'id' => $landlord['id'],
    ]);
    sendJson(['message' => 'Password has been reset. You can now log in.']);
}

failJson(405, 'Method or action not allowed.');
