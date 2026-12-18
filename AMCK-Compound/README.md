# AMCK Compound - Apartment Management System

A rent-tracking system for an apartment compound: units, tenants, rent and payments,
branded email notifications, public tenant and unit pages, and three scheduled jobs.

**Stack:** HTML/CSS/JavaScript frontend (Vercel) - PHP 8 + MySQL backend (Render, Docker) - Brevo for email.
Deployment steps: see **[DEPLOY.md](DEPLOY.md)**. Test cases: see **[TEST-CASES.md](TEST-CASES.md)**.

## Business rules

- A unit has a rent amount and is **vacant** or **occupied**. A new unit is always vacant.
- One unit has **one due date and one paid status shared by all its tenants**.
- The **first tenant** added to a vacant unit sets the unit's due day (1 to 31) and occupies it. Later tenants inherit it.
  Editing a tenant's due day changes it for the whole unit.
- **First payment = advance** = one month of rent (the deposit is not recorded). Later payments are **monthly**.
- Status: **Paid** while the unit has a payment and its next due date is still ahead; **Pending** when the due date arrives
  (or nothing has been paid yet); **Overdue** when the due date has passed unpaid.
- A tenant added to an already-paid unit shows as Paid until the same due date. No payment row is created for them.
- Removing a tenant saves them (and the payments during their stay) in **tenant history**. Removing the last tenant makes the unit vacant.

## Features

| Area | What it does |
|---|---|
| Login | First-run setup (no default password), login, change password, forgot password with 6-digit emailed code |
| Units | Input limits (unit 1-999, bedrooms/bathrooms/floors 0-10), up to 10 pictures per unit (resized in the browser, stored in MySQL), slideshow, Share button |
| Tenants | Add / edit / delete, due-date rules above, stronger warning when deleting an overdue tenant, tenant history |
| Payments | Mark as paid (advance or monthly), duplicate-payment protection, payment history with type |
| Emails | One branded template: welcome (first payment), welcome (later tenant), receipt, due reminder, overdue notice, reset code, landlord reports |
| Public pages | `tenant-profile.html?t=TOKEN` (live tenant data) and `unit-share.html?t=TOKEN` (pictures and unit info only) |
| Jobs | Due Reminder (daily), Overdue Notice (every 7 days), Landlord Summary Report (weekly) with `--date` and `--dry-run` |

## Folder structure

```
Dockerfile, docker-entrypoint.sh     Render (backend) image
backend/
  api/        auth, units, tenants, payments, dashboard, images, public-profile, public-unit
  jobs/run.php                        scheduled jobs (CLI or protected URL)
  lib/        helpers (status rules), mailer (Brevo), mail_template, jobs
  config/     db.php, mail.php, schema.sql, schema.hosted.sql, migrate-to-v2.sql, local.example.php
frontend/
  *.html, assets/js (env.js, config.js, api.js, script.js), assets/css
```

## API summary

| Endpoint | Access | Purpose |
|---|---|---|
| `auth.php?action=status/setup/login/logout/change-password/forgot-password/reset-password` | public / token | landlord account |
| `units.php`, `tenants.php`, `payments.php`, `dashboard.php` | landlord | main data |
| `tenants.php?history=1&unitId=` | landlord | former tenants |
| `images.php` POST / GET `?unitId=` / DELETE / PUT | landlord | picture upload, list, delete, order |
| `images.php?id=` | public | the picture itself |
| `public-profile.php?token=` | public | tenant profile page data |
| `public-unit.php?token=` | public | share page data |
| `jobs/run.php?job=due\|overdue\|summary&key=` | job key | scheduled jobs |

Login uses a signed token sent in the `Authorization: Bearer` header (no cookies), so the Vercel frontend and Render backend work across sites.

## Environment variables

`AMCK_DB_HOST/PORT/NAME/USER/PASS`, `AMCK_DB_SSL`, `AMCK_FRONTEND_URL`, `BREVO_API_KEY`, `MAIL_FROM_EMAIL`,
`MAIL_FROM_NAME`, `AMCK_JOB_KEY`, `AMCK_TIMEZONE`. See `.env.example`.
