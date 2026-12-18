<?php
// Mail settings. No secrets are stored in this file: they come from environment
// variables (Render) or from config/local.php (XAMPP). See DEPLOY.md.
//
// Preferred on Render: Brevo HTTP API (free Render blocks SMTP ports 25/465/587).
// Fallback for local use only: any SMTP server, such as Gmail with an app password.
return [
    'brevo_api_key' => cfg('BREVO_API_KEY'),
    'from_email'    => cfg('MAIL_FROM_EMAIL', 'amckcompound@gmail.com'),
    'from_name'     => cfg('MAIL_FROM_NAME', 'AMCK Compound'),
    'smtp_host'     => cfg('SMTP_HOST', 'smtp.gmail.com'),
    'smtp_port'     => (int)cfg('SMTP_PORT', '587'),
    'smtp_user'     => cfg('SMTP_USER'),
    'smtp_pass'     => cfg('SMTP_PASS'),
];
