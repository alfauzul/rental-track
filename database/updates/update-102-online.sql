-- update-102-online (25 Dec 2026): who is online, and when each person last used the app (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds two columns, no data changed.
ALTER TABLE staff
  ADD COLUMN last_active_at DATETIME NULL AFTER last_login_at,
  ADD COLUMN online_until DATETIME NULL AFTER last_active_at;
