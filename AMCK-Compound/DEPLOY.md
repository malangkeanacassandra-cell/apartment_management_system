# AMCK Compound - Deployment Guide

Frontend on **Vercel**, backend (PHP) on **Render**, database on any **hosted MySQL**, emails through **Brevo**.

```
Browser --> Vercel (frontend/)  --API calls-->  Render (backend/, Docker)  --> hosted MySQL
                                                      |
                                                      +--> Brevo HTTP API --> tenants / landlord
```

> Why Brevo? Free Render blocks outbound SMTP (ports 25, 465, 587), so Gmail SMTP cannot work there.
> Brevo is called over HTTPS (port 443), which is allowed.

## 1. Database

| Situation | Run this file in your MySQL console |
|---|---|
| **New, empty database** | `backend/config/schema.hosted.sql` |
| **Existing database from the old version (has data)** | `backend/config/migrate-to-v2.sql` (once) |

Local XAMPP uses `backend/config/schema.sql` (it also creates the database).

Check `max_allowed_packet` is at least 1 MB (pictures are about 300 KB each, stored in the database):
`SHOW VARIABLES LIKE 'max_allowed_packet';` Most hosts default to 4 MB or more.

## 2. Brevo (email)

1. Log in to Brevo with `amckcompound@gmail.com`.
2. **Senders, Domains & Dedicated IPs > Senders**: make sure `amckcompound@gmail.com` is added **and verified** (Brevo emails a link).
3. **SMTP & API > API Keys > Generate a new API key**. Copy it (starts with `xkeysib-`). This is `BREVO_API_KEY`.
4. Never paste the key into code or chat. It only goes into Render's environment variables. If it leaks, delete it in Brevo and make a new one.

> The old Gmail app password that was inside `mail.php` is no longer used. Revoke it in your Google account
> (Security > App passwords) because it was shared in a zip file.

## 3. Render (backend)

1. Push this whole folder to GitHub (the `Dockerfile` is in the root).
2. Render > **New > Web Service** > pick the repo.
3. **Runtime: Docker**. Leave the Dockerfile path as `./Dockerfile`. Instance type: Free is fine.
4. **Environment variables** (see `.env.example`):

| Variable | Value |
|---|---|
| `AMCK_DB_HOST`, `AMCK_DB_PORT`, `AMCK_DB_NAME`, `AMCK_DB_USER`, `AMCK_DB_PASS` | your hosted MySQL |
| `AMCK_DB_SSL` | `1` if your MySQL host requires TLS (most do), otherwise `0` |
| `AMCK_FRONTEND_URL` | your Vercel address, e.g. `https://amck-compound.vercel.app` (no trailing slash). Used for the links inside emails |
| `BREVO_API_KEY` | the key from step 2 |
| `MAIL_FROM_EMAIL` | `amckcompound@gmail.com` (must be a verified Brevo sender) |
| `AMCK_JOB_KEY` | a long random secret for the scheduled jobs |
| `AMCK_TIMEZONE` | optional, default `Asia/Manila` |

5. Deploy. Open `https://YOUR-SERVICE.onrender.com/` : you should see `{"service":"AMCK Compound API","status":"ok"}`.
   The API lives at `https://YOUR-SERVICE.onrender.com/api/...`.

## 4. Vercel (frontend)

1. Vercel > **Add New > Project** > same repo.
2. **Root Directory: `frontend`**. Framework preset: Other. No build command.
3. Before deploying, edit `frontend/assets/js/env.js`:
   ```js
   window.AMCK_API_BASE = 'https://YOUR-SERVICE.onrender.com/api';
   ```
4. Deploy, then put the Vercel address into Render's `AMCK_FRONTEND_URL` (step 3) and redeploy Render.

## 5. First run

1. Open the Vercel site. Because the `landlord` table is empty you will see **First-time setup**: enter the landlord
   email and a password (8+ characters). **Do this right after deploying**, before sharing the address.
2. There is no default password anywhere in the code.
3. Forgot password sends a 6-digit code to this saved email (valid 10 minutes, 5 tries, one use).

## 6. Scheduled jobs

Render's free plan has no scheduler, so a free outside scheduler calls a protected URL.
`SECRET` is your `AMCK_JOB_KEY`.

| Job | URL | Suggested schedule (Asia/Manila) |
|---|---|---|
| Due Reminder (1 day before) | `https://YOUR-SERVICE.onrender.com/jobs/run.php?job=due&key=SECRET` | daily 08:00 |
| Overdue Notice (every 7 days per tenant + landlord summary) | `.../jobs/run.php?job=overdue&key=SECRET` | daily 09:00 |
| Landlord Summary Report | `.../jobs/run.php?job=summary&key=SECRET` | weekly, Monday 08:00 |

Use **cron-job.org** (set the request timeout as high as allowed) or a **GitHub Actions** schedule with
`curl --max-time 120 "<url>"`. A sleeping free Render service needs up to a minute to wake, so a short timeout can fail the first call.

Demo / testing (nothing is sent with `dry_run=1`; `date` pretends today is that date):

```
.../jobs/run.php?job=due&key=SECRET&date=2026-12-04&dry_run=1
.../jobs/run.php?job=summary&key=SECRET&dry_run=1
```

Every run (also dry runs) is recorded in the `job_runs` table:
`SELECT * FROM job_runs ORDER BY id DESC;`

On XAMPP / Windows Task Scheduler:
```
C:\xampp\php\php.exe C:\xampp\htdocs\AMCK-Compound\backend\jobs\run.php --job=due --date=2026-12-04 --dry-run
```

## 7. XAMPP (local) quick start

1. Copy the folder to `C:\xampp\htdocs\AMCK-Compound`. Start Apache and MySQL.
2. phpMyAdmin > Import `backend/config/schema.sql`.
3. Copy `backend/config/local.example.php` to `backend/config/local.php` and fill it in (`BREVO_API_KEY`, `AMCK_JOB_KEY`).
4. Open `http://localhost/AMCK-Compound/frontend/` and do the first-time setup.
5. Leave `AMCK_API_BASE` empty in `env.js`.
6. Check php.ini: `upload_max_filesize` and `post_max_size` should be at least 5M (XAMPP defaults are larger).

## 8. Troubleshooting

| Problem | Check |
|---|---|
| "Cannot reach the server" | Free Render sleeps after 15 min idle; wait about a minute and retry. Check `AMCK_API_BASE` in `env.js` ends with `/api` |
| Payment saves but the toast says an email failed | The toast shows the reason. Usually `BREVO_API_KEY` missing/wrong, or the sender is not verified in Brevo. See Render > Logs for `AMCK EMAIL ERROR` |
| "Database connection failed" | `AMCK_DB_*` values; try `AMCK_DB_SSL=1` or `0` |
| Pictures fail to save | MySQL `max_allowed_packet`; PHP `upload_max_filesize` / `post_max_size` |
| Links in emails open the wrong site | `AMCK_FRONTEND_URL` on Render |
| Logged out unexpectedly | The login token lasts 12 hours and also stops working after a password change |
