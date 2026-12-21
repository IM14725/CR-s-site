-- ============================================================
--  CRS: add a date to venue reports (week strip feature)
--  Run once on an existing database. New installs: use schema.sql.
-- ============================================================

ALTER TABLE reports ADD COLUMN report_date DATE NULL AFTER venue;

-- Existing reports were always for the day they were posted.
UPDATE reports SET report_date = DATE(created_at);

ALTER TABLE reports
  MODIFY report_date DATE NOT NULL,
  ADD INDEX idx_reports_date (report_date);
