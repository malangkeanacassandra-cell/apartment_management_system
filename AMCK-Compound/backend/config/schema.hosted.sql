-- AMCK Compound - full schema (version 2) for a HOSTED MySQL database.
-- Run this in your hosted database console (the database already exists, so there is no CREATE DATABASE / USE).
-- Fresh install only. If you already have the old tables with data, run migrate-to-v2.sql instead.

CREATE TABLE IF NOT EXISTS units (
  id            VARCHAR(40)   NOT NULL PRIMARY KEY,
  number        VARCHAR(20)   NOT NULL UNIQUE,
  floors        INT           NULL,
  bedrooms      INT           NULL,
  bathrooms     INT           NULL,
  notes         VARCHAR(300)  NOT NULL DEFAULT '',
  rent          DECIMAL(10,2) NOT NULL DEFAULT 0,
  due_day       INT           NOT NULL DEFAULT 1,
  occupancy     ENUM('vacant','occupied') NOT NULL DEFAULT 'vacant',
  due_date      DATE          NULL,
  last_paid_on  DATE          NULL,
  has_sink         TINYINT(1)    NOT NULL DEFAULT 0,
  has_laundry      TINYINT(1)    NOT NULL DEFAULT 0,
  requires_deposit TINYINT(1)    NOT NULL DEFAULT 0,
  deposit_amount   DECIMAL(10,2) NULL,
  deposit_paid_on  DATE          NULL,
  profile_token VARCHAR(64)   NULL,
  share_token   VARCHAR(64)   NULL,
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_units_profile_token (profile_token),
  UNIQUE KEY uq_units_share_token (share_token)
);

CREATE TABLE IF NOT EXISTS tenants (
  id           VARCHAR(40) NOT NULL PRIMARY KEY,
  unit_id      VARCHAR(40) NOT NULL,
  name         VARCHAR(80) NOT NULL,
  mobile       VARCHAR(20) NOT NULL,
  email        VARCHAR(80) NOT NULL,
  moved_in_on  DATE        NULL,
  created_at   TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (unit_id) REFERENCES units(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS payments (
  id           VARCHAR(40)   NOT NULL PRIMARY KEY,
  unit_id      VARCHAR(40)   NOT NULL,
  unit_number  VARCHAR(20)   NOT NULL,
  tenants      TEXT          NOT NULL,
  amount       DECIMAL(10,2) NOT NULL,
  due_date     DATE          NOT NULL,
  paid_on      DATE          NOT NULL,
  payment_type ENUM('advance','monthly','deposit') NOT NULL DEFAULT 'monthly',
  created_at   BIGINT        NOT NULL,
  INDEX idx_payments_unit (unit_id),
  INDEX idx_payments_paid_on (paid_on),
  FOREIGN KEY (unit_id) REFERENCES units(id) ON DELETE CASCADE
);

-- The single landlord account (id is always 1). No default password exists anywhere.
CREATE TABLE IF NOT EXISTS landlord (
  id               TINYINT      NOT NULL PRIMARY KEY,
  email            VARCHAR(120) NOT NULL,
  password_hash    VARCHAR(255) NOT NULL,
  token_secret     CHAR(64)     NOT NULL,
  reset_code_hash  VARCHAR(255) NULL,
  reset_expires_at DATETIME     NULL,
  reset_attempts   INT          NOT NULL DEFAULT 0,
  failed_logins    INT          NOT NULL DEFAULT 0,
  locked_until     DATETIME     NULL,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Unit pictures are stored in the database (Render's disk is wiped on restart).
CREATE TABLE IF NOT EXISTS unit_images (
  id         VARCHAR(40) NOT NULL PRIMARY KEY,
  unit_id    VARCHAR(40) NOT NULL,
  image      MEDIUMBLOB  NOT NULL,
  mime_type  VARCHAR(40) NOT NULL,
  sort_order INT         NOT NULL DEFAULT 0,
  created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_unit_images_unit (unit_id),
  FOREIGN KEY (unit_id) REFERENCES units(id) ON DELETE CASCADE
);

-- Former tenants. No foreign key on purpose: history must survive even if a vacant unit is deleted.
CREATE TABLE IF NOT EXISTS tenant_history (
  id                INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  unit_id           VARCHAR(40)  NOT NULL,
  unit_number       VARCHAR(20)  NOT NULL,
  name              VARCHAR(80)  NOT NULL,
  mobile            VARCHAR(20)  NOT NULL,
  email             VARCHAR(80)  NOT NULL,
  moved_in_on       DATE         NULL,
  moved_out_on      DATE         NOT NULL,
  due_day           TINYINT      NULL,
  payments_snapshot LONGTEXT     NULL,
  INDEX idx_history_unit (unit_id)
);

-- Makes the reminder jobs idempotent (one email per tenant per due date).
CREATE TABLE IF NOT EXISTS reminder_log (
  id        BIGINT      NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind      VARCHAR(20) NOT NULL,
  tenant_id VARCHAR(40) NOT NULL,
  unit_id   VARCHAR(40) NOT NULL,
  ref_date  DATE        NOT NULL,
  sent_at   DATETIME    NOT NULL,
  UNIQUE KEY uq_reminder (kind, tenant_id, ref_date)
);

-- One row per job run (also for --dry-run).
CREATE TABLE IF NOT EXISTS job_runs (
  id             INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job            VARCHAR(20)  NOT NULL,
  run_date       DATE         NOT NULL,
  dry_run        TINYINT      NOT NULL DEFAULT 0,
  status         VARCHAR(30)  NOT NULL DEFAULT 'running',
  emails_sent    INT          NOT NULL DEFAULT 0,
  emails_failed  INT          NOT NULL DEFAULT 0,
  emails_skipped INT          NOT NULL DEFAULT 0,
  details        MEDIUMTEXT   NULL,
  started_at     DATETIME     NOT NULL,
  finished_at    DATETIME     NULL
);