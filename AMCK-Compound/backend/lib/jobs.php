<?php
declare(strict_types=1);

/**
 * The three scheduled jobs. Each returns:
 *   ['sent' => int, 'failed' => int, 'skipped' => int, 'lines' => string[]]
 * With $dryRun = true nothing is sent and nothing is written to reminder_log.
 */

function jobRunStart(PDO $pdo, string $job, string $runDate, bool $dryRun): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO job_runs (job, run_date, dry_run, status, started_at) VALUES (:job, :run_date, :dry, :status, :started)'
    );
    $stmt->execute([
        'job' => $job,
        'run_date' => $runDate,
        'dry' => $dryRun ? 1 : 0,
        'status' => 'running',
        'started' => date('Y-m-d H:i:s'),
    ]);
    return (int)$pdo->lastInsertId();
}

function jobRunFinish(PDO $pdo, int $runId, string $status, int $sent, int $failed, int $skipped, string $details): void
{
    $stmt = $pdo->prepare(
        'UPDATE job_runs SET status = :status, emails_sent = :sent, emails_failed = :failed, emails_skipped = :skipped,
         details = :details, finished_at = :finished WHERE id = :id'
    );
    $stmt->execute([
        'status' => $status,
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'details' => substr($details, 0, 60000),
        'finished' => date('Y-m-d H:i:s'),
        'id' => $runId,
    ]);
}

function jobLandlordEmail(PDO $pdo): string
{
    $landlord = authLandlord($pdo);
    return $landlord ? (string)$landlord['email'] : '';
}

function jobLoadUnits(PDO $pdo): array
{
    $units = $pdo->query("SELECT * FROM units WHERE occupancy = 'occupied' AND due_date IS NOT NULL")->fetchAll();
    usort($units, static function (array $a, array $b): int {
        return strnatcasecmp((string)$a['number'], (string)$b['number']);
    });
    return $units;
}

/* ------------------------------------------------------------------
 * Job 1: Due Reminder. Daily. Every occupied unit whose due date is TOMORROW:
 * each tenant gets one email, once per due date (reminder_log makes it idempotent).
 * ------------------------------------------------------------------ */
function runDueReminderJob(PDO $pdo, DateTimeImmutable $today, bool $dryRun): array
{
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'lines' => []];
    $target = $today->modify('+1 day')->format('Y-m-d');
    $result['lines'][] = 'Looking for units due on ' . $target . ' (tomorrow, as of ' . $today->format('Y-m-d') . ').';

    $exists = $pdo->prepare("SELECT 1 FROM reminder_log WHERE kind = 'due' AND tenant_id = :t AND ref_date = :d");
    $insert = $pdo->prepare("INSERT IGNORE INTO reminder_log (kind, tenant_id, unit_id, ref_date, sent_at) VALUES ('due', :t, :u, :d, :at)");
    $remove = $pdo->prepare("DELETE FROM reminder_log WHERE kind = 'due' AND tenant_id = :t AND ref_date = :d");

    foreach (jobLoadUnits($pdo) as $unit) {
        if (substr((string)$unit['due_date'], 0, 10) !== $target) {
            continue;
        }
        $link = profileLink(ensureProfileToken($pdo, (string)$unit['id']));

        foreach (unitTenantRows($pdo, (string)$unit['id']) as $tenant) {
            $label = 'Unit ' . $unit['number'] . ' / ' . $tenant['name'] . ' <' . $tenant['email'] . '>';

            $exists->execute(['t' => $tenant['id'], 'd' => $target]);
            if ($exists->fetchColumn()) {
                $result['skipped']++;
                $result['lines'][] = 'SKIP (already reminded for this due date): ' . $label;
                continue;
            }

            if ($dryRun) {
                $result['sent']++;
                $result['lines'][] = 'DRY-RUN would send due reminder: ' . $label;
                continue;
            }

            $insert->execute(['t' => $tenant['id'], 'u' => $unit['id'], 'd' => $target, 'at' => date('Y-m-d H:i:s')]);
            if ($insert->rowCount() === 0) {
                $result['skipped']++;
                continue;
            }

            $ok = sendDueReminder((string)$tenant['email'], (string)$tenant['name'], (string)$unit['number'], (float)$unit['rent'], $target, $link);
            if ($ok) {
                $result['sent']++;
                $result['lines'][] = 'SENT due reminder: ' . $label;
            } else {
                // Forget it, so the next run can try again.
                $remove->execute(['t' => $tenant['id'], 'd' => $target]);
                $result['failed']++;
                $result['lines'][] = 'FAILED due reminder: ' . $label . ' (' . mailError() . ')';
            }
        }
    }

    return $result;
}

/* ------------------------------------------------------------------
 * Job 2: Overdue Notice. Emails overdue tenants every 7 days and sends the landlord a summary.
 * ------------------------------------------------------------------ */
function runOverdueNoticeJob(PDO $pdo, DateTimeImmutable $today, bool $dryRun): array
{
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'lines' => []];
    $todayIso = $today->format('Y-m-d');

    $last = $pdo->prepare("SELECT MAX(ref_date) FROM reminder_log WHERE kind = 'overdue' AND tenant_id = :t");
    $insert = $pdo->prepare("INSERT IGNORE INTO reminder_log (kind, tenant_id, unit_id, ref_date, sent_at) VALUES ('overdue', :t, :u, :d, :at)");
    $remove = $pdo->prepare("DELETE FROM reminder_log WHERE kind = 'overdue' AND tenant_id = :t AND ref_date = :d");

    $notified = [];

    foreach (jobLoadUnits($pdo) as $unit) {
        $fin = unitFinance($unit, $today);
        if ($fin['status'] !== 'Overdue') {
            continue;
        }
        $link = profileLink(ensureProfileToken($pdo, (string)$unit['id']));
        $unitSent = 0;

        foreach (unitTenantRows($pdo, (string)$unit['id']) as $tenant) {
            $label = 'Unit ' . $unit['number'] . ' / ' . $tenant['name'] . ' <' . $tenant['email'] . '>';

            $last->execute(['t' => $tenant['id']]);
            $lastDate = $last->fetchColumn();
            if ($lastDate) {
                $gap = (int)(new DateTimeImmutable((string)$lastDate))->diff($today)->days;
                if ($gap < 7) {
                    $result['skipped']++;
                    $result['lines'][] = 'SKIP (last notice ' . $gap . ' day(s) ago, wait 7): ' . $label;
                    continue;
                }
            }

            if ($dryRun) {
                $result['sent']++;
                $unitSent++;
                $result['lines'][] = 'DRY-RUN would send overdue notice: ' . $label . ' (balance ' . $fin['balance'] . ')';
                continue;
            }

            $insert->execute(['t' => $tenant['id'], 'u' => $unit['id'], 'd' => $todayIso, 'at' => date('Y-m-d H:i:s')]);
            if ($insert->rowCount() === 0) {
                $result['skipped']++;
                continue;
            }

            $ok = sendOverdueNotice(
                (string)$tenant['email'],
                (string)$tenant['name'],
                (string)$unit['number'],
                (float)$fin['balance'],
                (string)($fin['oldestDueDate'] ?? $unit['due_date']),
                (int)$fin['daysOverdue'],
                $link
            );
            if ($ok) {
                $result['sent']++;
                $unitSent++;
                $result['lines'][] = 'SENT overdue notice: ' . $label;
            } else {
                $remove->execute(['t' => $tenant['id'], 'd' => $todayIso]);
                $result['failed']++;
                $result['lines'][] = 'FAILED overdue notice: ' . $label . ' (' . mailError() . ')';
            }
        }

        if ($unitSent > 0) {
            $notified[] = [
                'number' => $unit['number'],
                'balance' => $fin['balance'],
                'daysOverdue' => $fin['daysOverdue'],
                'dueDate' => $fin['oldestDueDate'] ?? $unit['due_date'],
                'tenants' => $unitSent,
            ];
        }
    }

    // Landlord summary, only when notices actually went out in this run.
    if (count($notified) > 0) {
        $landlordEmail = jobLandlordEmail($pdo);
        $rows = [];
        $total = 0.0;
        foreach ($notified as $n) {
            $total += (float)$n['balance'];
            $rows[] = [
                'Unit ' . $n['number'],
                emailEsc(emailMoney((float)$n['balance'])) . ' &middot; ' . (int)$n['daysOverdue'] . ' day(s) overdue &middot; '
                    . (int)$n['tenants'] . ' tenant(s) notified',
            ];
        }
        $content = emailParagraph('Overdue notices were sent to tenants in the units below.')
            . emailDetails($rows)
            . emailParagraph('Total outstanding in these units: <strong>' . emailEsc(emailMoney($total)) . '</strong>');

        if ($dryRun) {
            $result['lines'][] = 'DRY-RUN would email the landlord an overdue summary (' . count($notified) . ' unit(s)).';
        } elseif ($landlordEmail === '') {
            $result['lines'][] = 'Landlord summary not sent: no landlord account yet.';
        } elseif (sendLandlordEmail($landlordEmail, 'Overdue units summary', 'Overdue Units Summary', $content)) {
            $result['lines'][] = 'SENT overdue summary to the landlord.';
        } else {
            $result['failed']++;
            $result['lines'][] = 'FAILED landlord overdue summary (' . mailError() . ')';
        }
    }

    if ($result['sent'] + $result['failed'] + $result['skipped'] === 0) {
        $result['lines'][] = 'No overdue units.';
    }
    return $result;
}

/* ------------------------------------------------------------------
 * Job 3: Landlord Summary Report. Weekly (Monday 8:00 suggested).
 * Uses buildDashboard(), the same calculation as the dashboard.
 * ------------------------------------------------------------------ */
function runLandlordSummaryJob(PDO $pdo, DateTimeImmutable $today, bool $dryRun): array
{
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'lines' => []];
    $dash = buildDashboard($pdo, $today);
    $s = $dash['stats'];

    $content = emailParagraph('Here is the status of the whole compound as of <strong>' . emailEsc(emailDate($today->format('Y-m-d'))) . '</strong>.')
        . '<h3 style="margin:18px 0 8px;font-size:16px;color:#b02a66;">Collections this month</h3>'
        . emailDetails([
            ['Expected rent', emailEsc(emailMoney((float)$s['expected']))],
            ['Collected', emailEsc(emailMoney((float)$s['collected']))],
        ])
        . '<h3 style="margin:18px 0 8px;font-size:16px;color:#b02a66;">Units</h3>'
        . emailDetails([
            ['Occupied', emailEsc((string)$s['occupied'])],
            ['Vacant', emailEsc((string)$s['vacant'])],
        ]);

    $content .= '<h3 style="margin:18px 0 8px;font-size:16px;color:#b02a66;">Overdue units</h3>';
    if (count($dash['unpaidUnits']) === 0) {
        $content .= emailParagraph('No overdue units. Great!');
    } else {
        $rows = [];
        foreach ($dash['unpaidUnits'] as $u) {
            $rows[] = [
                'Unit ' . $u['number'],
                emailEsc(emailMoney((float)$u['balance'])) . ' &middot; ' . (int)$u['daysOverdue'] . ' day(s) overdue',
            ];
        }
        $content .= emailDetails($rows);
    }

    $content .= '<h3 style="margin:18px 0 8px;font-size:16px;color:#b02a66;">Due in the next 7 days</h3>';
    if (count($dash['dueSoon']) === 0) {
        $content .= emailParagraph('No units are due in the next 7 days.');
    } else {
        $rows = [];
        foreach ($dash['dueSoon'] as $u) {
            $rows[] = [
                'Unit ' . $u['number'],
                emailEsc(emailDate((string)$u['dueDate'])) . ' &middot; ' . emailEsc(emailMoney((float)$u['rent'])),
            ];
        }
        $content .= emailDetails($rows);
    }

    $result['lines'][] = sprintf(
        'Totals: collected %s, occupied %d, vacant %d, overdue units %d, due in 7 days %d.',
        number_format((float)$s['collected'], 2),
        (int)$s['occupied'],
        (int)$s['vacant'],
        count($dash['unpaidUnits']),
        count($dash['dueSoon'])
    );

    $landlordEmail = jobLandlordEmail($pdo);
    if ($landlordEmail === '') {
        $result['skipped']++;
        $result['lines'][] = 'Not sent: no landlord account yet.';
        return $result;
    }
    if ($dryRun) {
        $result['sent']++;
        $result['lines'][] = 'DRY-RUN would email the summary report to ' . $landlordEmail . '.';
        return $result;
    }

    if (sendLandlordEmail($landlordEmail, 'AMCK Compound weekly summary', 'Landlord Summary Report', $content)) {
        $result['sent']++;
        $result['lines'][] = 'SENT summary report to ' . $landlordEmail . '.';
    } else {
        $result['failed']++;
        $result['lines'][] = 'FAILED summary report (' . mailError() . ')';
    }
    return $result;
}