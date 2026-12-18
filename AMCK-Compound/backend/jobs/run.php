<?php
declare(strict_types=1);

/**
 * Scheduled jobs runner.
 *
 *  Command line (XAMPP / Windows Task Scheduler):
 *    php backend/jobs/run.php --job=due|overdue|summary|all [--date=YYYY-MM-DD] [--dry-run]
 *
 *  HTTP (Render + a free scheduler such as cron-job.org):
 *    GET /jobs/run.php?job=due|overdue|summary&key=SECRET[&date=YYYY-MM-DD][&dry_run=1]
 *    SECRET is the AMCK_JOB_KEY environment variable.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/jobs.php';

$isCli = (PHP_SAPI === 'cli');
$job = '';
$dateText = '';
$dryRun = false;

if ($isCli) {
    foreach (array_slice($argv ?? [], 1) as $arg) {
        if (strpos($arg, '--job=') === 0) {
            $job = substr($arg, 6);
        } elseif (strpos($arg, '--date=') === 0) {
            $dateText = substr($arg, 7);
        } elseif ($arg === '--dry-run') {
            $dryRun = true;
        }
    }
} else {
    $expectedKey = cfg('AMCK_JOB_KEY');
    if ($expectedKey === '') {
        failJson(503, 'AMCK_JOB_KEY is not configured on the server.');
    }
    if (!hash_equals($expectedKey, (string)($_GET['key'] ?? ''))) {
        failJson(403, 'Invalid job key.');
    }
    $job = (string)($_GET['job'] ?? '');
    $dateText = (string)($_GET['date'] ?? '');
    $dryRun = in_array(strtolower((string)($_GET['dry_run'] ?? ($_GET['dry-run'] ?? ''))), ['1', 'true', 'yes'], true);
}

$allowed = ['due', 'overdue', 'summary', 'all'];
if (!in_array($job, $allowed, true)) {
    $msg = 'Unknown job. Use job=due, overdue, summary or all.';
    if ($isCli) {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    failJson(400, $msg);
}

$today = todayDate();
if ($dateText !== '') {
    $parsed = parseIsoDate($dateText);
    if ($parsed === null) {
        $msg = 'Invalid date. Use YYYY-MM-DD.';
        if ($isCli) {
            fwrite(STDERR, $msg . PHP_EOL);
            exit(1);
        }
        failJson(400, $msg);
    }
    $today = $parsed;
}

$jobsToRun = $job === 'all' ? ['due', 'overdue', 'summary'] : [$job];
$report = [];

foreach ($jobsToRun as $name) {
    $runId = jobRunStart($pdo, $name, $today->format('Y-m-d'), $dryRun);
    try {
        if ($name === 'due') {
            $res = runDueReminderJob($pdo, $today, $dryRun);
        } elseif ($name === 'overdue') {
            $res = runOverdueNoticeJob($pdo, $today, $dryRun);
        } else {
            $res = runLandlordSummaryJob($pdo, $today, $dryRun);
        }
        jobRunFinish($pdo, $runId, $res['failed'] > 0 ? 'completed_with_errors' : 'ok', $res['sent'], $res['failed'], $res['skipped'], implode("\n", $res['lines']));
    } catch (Throwable $e) {
        error_log('AMCK job ' . $name . ' error: ' . $e->getMessage());
        $res = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'lines' => ['ERROR: ' . $e->getMessage()]];
        jobRunFinish($pdo, $runId, 'error', 0, 0, 0, 'ERROR: ' . $e->getMessage());
    }
    $report[] = [
        'job' => $name,
        'date' => $today->format('Y-m-d'),
        'dryRun' => $dryRun,
        'sent' => $res['sent'],
        'failed' => $res['failed'],
        'skipped' => $res['skipped'],
        'lines' => $res['lines'],
    ];
}

if ($isCli) {
    foreach ($report as $r) {
        echo '=== Job: ' . $r['job'] . ' | date ' . $r['date'] . ($r['dryRun'] ? ' | DRY-RUN' : '') . PHP_EOL;
        foreach ($r['lines'] as $line) {
            echo '  ' . $line . PHP_EOL;
        }
        echo '  -> sent ' . $r['sent'] . ', failed ' . $r['failed'] . ', skipped ' . $r['skipped'] . PHP_EOL;
    }
    exit(0);
}

sendJson(['runs' => $report]);
