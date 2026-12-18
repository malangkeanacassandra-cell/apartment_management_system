-- Upgrade an EXISTING AMCK Compound database to version 3 (sink, laundry area, 1-month deposit).
-- You normally do NOT need to run this: the app adds these columns by itself the first time it starts.
-- Run it only if the app cannot (for example, the database user is not allowed to ALTER tables).
-- If a statement says "Duplicate column name", that part is already done: skip it.

ALTER TABLE units
  ADD COLUMN has_sink         TINYINT(1)    NOT NULL DEFAULT 0,
  ADD COLUMN has_laundry      TINYINT(1)    NOT NULL DEFAULT 0,
  ADD COLUMN requires_deposit TINYINT(1)    NOT NULL DEFAULT 0,
  ADD COLUMN deposit_amount   DECIMAL(10,2) NULL,
  ADD COLUMN deposit_paid_on  DATE          NULL;

ALTER TABLE payments
  MODIFY COLUMN payment_type ENUM('advance','monthly','deposit') NOT NULL DEFAULT 'monthly';