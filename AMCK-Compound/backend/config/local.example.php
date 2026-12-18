<?php
// Copy this file to local.php (same folder) for XAMPP. local.php is git-ignored.
// On Render you do NOT use this file: set the same names as environment variables.
return [
    'AMCK_DB_HOST'      => '127.0.0.1',
    'AMCK_DB_NAME'      => 'amck_compound',
    'AMCK_DB_USER'      => 'root',
    'AMCK_DB_PASS'      => '',
    'AMCK_FRONTEND_URL' => 'http://localhost/AMCK-Compound/frontend',
    'AMCK_JOB_KEY'      => 'change-this-secret',
    'BREVO_API_KEY'     => '',                          // from Brevo > SMTP & API > API Keys
    'MAIL_FROM_EMAIL'   => 'amckcompound@gmail.com',    // must be a verified sender in Brevo
];
