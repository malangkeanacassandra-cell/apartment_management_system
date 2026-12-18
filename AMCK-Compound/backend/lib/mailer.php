<?php
declare(strict_types=1);

require_once __DIR__ . '/mail_template.php';

/** Remembers the reason of the most recent failure so the UI can show it. */
function mailError(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
    }
    return $last;
}

function plainTextFromHtml(string $html): string
{
    $text = preg_replace('#</(p|h[1-6]|tr|div|table)>|<br\s*/?>#i', "\n", $html);
    $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES, 'UTF-8');
    return trim((string)preg_replace("/\n{3,}/", "\n\n", $text));
}

/**
 * Send one email. Never throws. Returns false on failure (and records the reason).
 * Uses the Brevo HTTP API when BREVO_API_KEY is set. Free Render blocks SMTP
 * ports, so HTTPS (port 443) is required there.
 */
function sendMail(string $to, string $name, string $subject, string $html): bool
{
    mailError('');
    $config = require __DIR__ . '/../config/mail.php';

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        mailError('Invalid recipient email address.');
        return false;
    }

    try {
        if ((string)$config['brevo_api_key'] !== '') {
            return sendViaBrevo($config, $to, $name, $subject, $html);
        }
        if ((string)$config['smtp_user'] !== '' && (string)$config['smtp_pass'] !== '') {
            return sendViaSmtp($config, $to, $name, $subject, $html);
        }
        mailError('No email service is configured. Set BREVO_API_KEY.');
        error_log('AMCK EMAIL ERROR: no email service configured (BREVO_API_KEY is empty).');
        return false;
    } catch (Throwable $e) {
        mailError($e->getMessage());
        error_log('AMCK EMAIL ERROR: ' . $e->getMessage());
        return false;
    }
}

function sendViaBrevo(array $config, string $to, string $name, string $subject, string $html): bool
{
    if (!function_exists('curl_init')) {
        mailError('The PHP curl extension is not installed.');
        error_log('AMCK EMAIL ERROR: PHP curl extension missing.');
        return false;
    }

    $payload = json_encode([
        'sender' => ['name' => (string)$config['from_name'], 'email' => (string)$config['from_email']],
        'to' => [['email' => $to, 'name' => $name !== '' ? $name : $to]],
        'subject' => $subject,
        'htmlContent' => $html,
        'textContent' => plainTextFromHtml($html),
    ]);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $config['brevo_api_key'],
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        mailError('Could not reach Brevo: ' . $curlError);
        error_log('AMCK EMAIL ERROR (Brevo network): ' . $curlError);
        return false;
    }
    if ($status >= 200 && $status < 300) {
        error_log('AMCK EMAIL SENT (Brevo) to ' . $to);
        return true;
    }

    $detail = '';
    $decoded = json_decode((string)$response, true);
    if (is_array($decoded) && isset($decoded['message'])) {
        $detail = (string)$decoded['message'];
    }
    mailError('Brevo rejected the email (HTTP ' . $status . ')' . ($detail !== '' ? ': ' . $detail : '.'));
    error_log('AMCK EMAIL ERROR (Brevo HTTP ' . $status . '): ' . $response);
    return false;
}

function sendViaSmtp(array $config, string $to, string $name, string $subject, string $html): bool
{
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer', false)) {
        require_once __DIR__ . '/PHPMailer/src/Exception.php';
        require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
        require_once __DIR__ . '/PHPMailer/src/SMTP.php';
    }

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = (string)$config['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = (string)$config['smtp_user'];
        $mail->Password = (string)$config['smtp_pass'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)$config['smtp_port'];
        $mail->Timeout = 10;
        $mail->SMTPDebug = 0;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom((string)$config['from_email'], (string)$config['from_name']);
        $mail->addAddress($to, $name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = plainTextFromHtml($html);
        $mail->send();
        error_log('AMCK EMAIL SENT (SMTP) to ' . $to);
        return true;
    } catch (Throwable $e) {
        mailError('SMTP error: ' . $mail->ErrorInfo);
        error_log('AMCK EMAIL ERROR (SMTP): ' . $mail->ErrorInfo);
        return false;
    }
}

/* ------------------------------------------------------------------
 * Email types. All of them go through renderEmail() (branded layout).
 * ------------------------------------------------------------------ */

function profileButtonHtml(string $link): string
{
    if ($link === '') {
        return '';
    }
    return emailParagraph('You can view your unit, rent and payment history any time here:')
        . emailButton($link, 'View My Profile');
}

/** Welcome email when the unit's FIRST payment (the advance) is recorded. */
function sendWelcomeFirstPayment(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $coveredDue,
    string $nextDue,
    string $link
): bool {
    $content = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('Welcome to AMCK Compound! We received the advance payment for <strong>Unit '
            . emailEsc($unitNumber) . '</strong>, so your unit is now paid.')
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            ['Amount received', emailEsc(emailMoney($amount))],
            ['Covered due date', emailEsc(emailDate($coveredDue))],
            ['Next due date', emailEsc(emailDate($nextDue))],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Welcome to AMCK Compound - Unit ' . $unitNumber, renderEmail('Welcome to AMCK Compound', $content));
}

/**
 * Welcome email for a tenant added to a unit that already has a payment.
 * It never says this tenant paid. $unitIsPaid tells whether the unit is paid right now.
 */
function sendWelcomeLaterTenant(
    string $to,
    string $name,
    string $unitNumber,
    string $dueDate,
    bool $unitIsPaid,
    string $link
): bool {
    $intro = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('Welcome to AMCK Compound! You have been added to <strong>Unit ' . emailEsc($unitNumber) . '</strong>.');

    if ($unitIsPaid) {
        $intro .= emailParagraph('Your unit is already paid because the first tenant has paid. '
            . 'You do not need to make a payment now.');
        $dueLabel = 'Your due date';
    } else {
        $intro .= emailParagraph('Rent for this unit is shared by all tenants in the unit.');
        $dueLabel = 'Your due date';
    }

    $content = $intro
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            [$dueLabel, emailEsc(emailDate($dueDate))],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Welcome to AMCK Compound - Unit ' . $unitNumber, renderEmail('Welcome to AMCK Compound', $content));
}

/** Receipt for every payment after the first one. */
function sendReceipt(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $coveredDue,
    string $nextDue,
    string $link
): bool {
    $content = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('We received your rent payment for <strong>Unit ' . emailEsc($unitNumber) . '</strong>.')
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            ['Amount', emailEsc(emailMoney($amount))],
            ['Covered due date', emailEsc(emailDate($coveredDue))],
            ['Next due date', emailEsc(emailDate($nextDue))],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Rent Payment Receipt - Unit ' . $unitNumber, renderEmail('Payment Receipt', $content));
}

/** Receipt for the 1-month deposit. */
function sendDepositReceipt(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $link
): bool {
    $content = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('We received the <strong>deposit</strong> for <strong>Unit ' . emailEsc($unitNumber) . '</strong>.')
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            ['Deposit amount', emailEsc(emailMoney($amount))],
            ['Date received', emailEsc(emailDate(date('Y-m-d')))],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Deposit Receipt - Unit ' . $unitNumber, renderEmail('Deposit Receipt', $content));
}

function sendDueReminder(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $dueDate,
    string $link
): bool {
    $content = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('This is a friendly reminder that the rent for <strong>Unit ' . emailEsc($unitNumber)
            . '</strong> is due <strong>tomorrow</strong>.')
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            ['Amount due', emailEsc(emailMoney($amount))],
            ['Due date', emailEsc(emailDate($dueDate))],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Rent Due Tomorrow - Unit ' . $unitNumber, renderEmail('Rent Due Reminder', $content));
}

function sendOverdueNotice(
    string $to,
    string $name,
    string $unitNumber,
    float $balance,
    string $dueDate,
    int $daysOverdue,
    string $link
): bool {
    $content = emailParagraph('Hello ' . emailEsc($name) . ',')
        . emailParagraph('The rent for <strong>Unit ' . emailEsc($unitNumber) . '</strong> is overdue. '
            . 'Please settle the balance as soon as possible.')
        . emailDetails([
            ['Unit', emailEsc($unitNumber)],
            ['Outstanding balance', emailEsc(emailMoney($balance))],
            ['Oldest unpaid due date', emailEsc(emailDate($dueDate))],
            ['Days overdue', emailEsc((string)$daysOverdue)],
        ])
        . profileButtonHtml($link)
        . emailParagraph('Thank you! - AMCK Compound');

    return sendMail($to, $name, 'Overdue Rent Notice - Unit ' . $unitNumber, renderEmail('Overdue Rent Notice', $content));
}

function sendResetCodeEmail(string $to, string $code): bool
{
    $content = emailParagraph('We received a request to reset the AMCK Compound landlord password.')
        . emailParagraph('Your 6-digit code is:')
        . '<p style="margin:0 0 18px;font-size:32px;letter-spacing:8px;font-weight:bold;color:#b02a66;">' . emailEsc($code) . '</p>'
        . emailParagraph('This code expires in 10 minutes and can be used only once. '
            . 'If you did not ask for this, you can ignore this email.');

    return sendMail($to, 'Landlord', 'AMCK Compound password reset code', renderEmail('Password Reset Code', $content));
}

function sendEmailChangeCodeEmail(string $to, string $code): bool
{
    $content = emailParagraph('Someone asked to use this email address as the AMCK Compound landlord email.')
        . emailParagraph('Your 6-digit code is:')
        . '<p style="margin:0 0 18px;font-size:32px;letter-spacing:8px;font-weight:bold;color:#b02a66;">' . emailEsc($code) . '</p>'
        . emailParagraph('This code expires in 10 minutes and can be used only once. '
            . 'If you did not ask for this, you can ignore this email.');

    return sendMail($to, 'Landlord', 'AMCK Compound email change code', renderEmail('Confirm Your New Email', $content));
}

function sendLandlordEmailChangedNotice(string $oldEmail, string $newEmail): bool
{
    $content = emailParagraph('The AMCK Compound landlord email was changed to ' . emailEsc($newEmail) . '.')
        . emailParagraph('Password reset codes and summary emails now go to the new address. '
            . 'If you did not make this change, please contact the system administrator.');

    return sendMail($oldEmail, 'Landlord', 'AMCK Compound landlord email changed', renderEmail('Landlord Email Changed', $content));
}

/** Generic branded email to the landlord (jobs use this). $contentHtml must already be safe HTML. */
function sendLandlordEmail(string $to, string $subject, string $heading, string $contentHtml): bool
{
    return sendMail($to, 'Landlord', $subject, renderEmail($heading, $contentHtml));
}