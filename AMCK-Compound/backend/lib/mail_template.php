<?php
declare(strict_types=1);

/**
 * One layout for ALL emails: pink "AMCK Compound" header, content, fixed footer.
 * Inline styles only, because email clients ignore <style> blocks.
 */
function renderEmail(string $heading, string $contentHtml): string
{
    return '<!DOCTYPE html><html><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
        . '<body style="margin:0;padding:0;background:#fff5f9;font-family:Arial,Helvetica,sans-serif;color:#4a2038;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fff5f9;padding:24px 0;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" '
        . 'style="width:100%;max-width:560px;background:#ffffff;border:1px solid #f6cfe0;border-radius:12px;overflow:hidden;">'
        . '<tr><td style="background:#f2559a;padding:22px 28px;color:#ffffff;font-size:22px;font-weight:bold;">AMCK Compound</td></tr>'
        . '<tr><td style="padding:28px;font-size:15px;line-height:1.6;color:#4a2038;">'
        . '<h2 style="margin:0 0 16px;font-size:20px;color:#b02a66;">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>'
        . $contentHtml
        . '</td></tr>'
        . '<tr><td style="padding:16px 28px;background:#fff5f9;color:#8c6679;font-size:12px;text-align:center;line-height:1.5;">'
        . 'This email was sent by AMCK Compound&#39;s Apartment Management System. Please do not reply.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function emailEsc(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function emailDate(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '-';
    }
    try {
        return (new DateTimeImmutable(substr($iso, 0, 10)))->format('F j, Y');
    } catch (Throwable $e) {
        return $iso;
    }
}

function emailMoney(float $amount): string
{
    return 'PHP ' . number_format($amount, 2);
}

function emailParagraph(string $html): string
{
    return '<p style="margin:0 0 14px;">' . $html . '</p>';
}

/** Two-column details box. $rows is a list of [label, value] pairs (value is already safe HTML). */
function emailDetails(array $rows): string
{
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
        . 'style="margin:0 0 18px;background:#fff5f9;border:1px solid #f6cfe0;border-radius:8px;">';
    foreach ($rows as $row) {
        $html .= '<tr><td style="padding:9px 14px;color:#8c6679;font-size:13px;width:42%;">' . emailEsc((string)$row[0]) . '</td>'
            . '<td style="padding:9px 14px;font-weight:bold;">' . $row[1] . '</td></tr>';
    }
    return $html . '</table>';
}

function emailButton(string $url, string $label): string
{
    return '<p style="margin:0 0 14px;"><a href="' . emailEsc($url) . '" '
        . 'style="display:inline-block;background:#f2559a;color:#ffffff;text-decoration:none;'
        . 'padding:12px 22px;border-radius:8px;font-weight:bold;">' . emailEsc($label) . '</a></p>'
        . '<p style="margin:0 0 6px;font-size:12px;color:#8c6679;">If the button does not work, copy this link into your browser:<br>'
        . '<a href="' . emailEsc($url) . '" style="color:#b02a66;word-break:break-all;">' . emailEsc($url) . '</a></p>';
}
