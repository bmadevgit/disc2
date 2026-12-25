-- Extend uat_kk_reports with per-entry agency dispatch details, delivery channel, and recorder metadata.
ALTER TABLE uat_kk_reports ADD COLUMN dispatch_letter_number TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_kk_reports ADD COLUMN dispatch_date TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_kk_reports ADD COLUMN delivery_channel TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_kk_reports ADD COLUMN recorded_by_id TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_kk_reports ADD COLUMN recorded_by_name TEXT NOT NULL DEFAULT '';
