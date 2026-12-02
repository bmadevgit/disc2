CREATE TABLE IF NOT EXISTS uat_investigation_action_rounds (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 round_no INTEGER NOT NULL,
 action_type TEXT NOT NULL CHECK(action_type IN ('conduct','skip')),
 investigation_method TEXT NOT NULL DEFAULT '' CHECK(investigation_method IN ('','authority_direct','assigned_officer','fact_checking_committee','fact_finding_committee')),
 action_start_date TEXT NOT NULL DEFAULT '',
 action_remarks TEXT NOT NULL DEFAULT '',
 order_number TEXT NOT NULL DEFAULT '',
 order_date TEXT NOT NULL DEFAULT '',
 chair_acknowledged_date TEXT NOT NULL DEFAULT '',
 first_meeting_date TEXT NOT NULL DEFAULT '',
 duration_days INTEGER NOT NULL DEFAULT 30,
 count_start_date TEXT NOT NULL DEFAULT '',
 due_date TEXT NOT NULL DEFAULT '',
 skip_reason_category TEXT NOT NULL DEFAULT '',
 skip_reason_detail TEXT NOT NULL DEFAULT '',
 skip_reference_doc TEXT NOT NULL DEFAULT '',
 report_status TEXT NOT NULL DEFAULT 'in_progress' CHECK(report_status IN ('in_progress','reported')),
 report_date TEXT NOT NULL DEFAULT '',
 report_outcome TEXT NOT NULL DEFAULT '',
 report_doc_number TEXT NOT NULL DEFAULT '',
 report_summary TEXT NOT NULL DEFAULT '',
 reported_at TEXT NOT NULL DEFAULT '',
 reported_by_id TEXT NOT NULL DEFAULT '',
 reported_by_name TEXT NOT NULL DEFAULT '',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(dossier_id, round_no)
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_rounds_dossier ON uat_investigation_action_rounds(dossier_id, round_no);

INSERT OR IGNORE INTO uat_investigation_action_rounds(
 dossier_id, round_no, action_type, investigation_method,
 action_start_date, action_remarks, order_number, order_date,
 chair_acknowledged_date, first_meeting_date, duration_days,
 count_start_date, due_date, skip_reason_category, skip_reason_detail,
 skip_reference_doc, report_status, actor_id, actor_name, created_at, updated_at
)
SELECT
 id, 1, action_type, investigation_method,
 action_start_date, action_remarks, order_number, order_date,
 chair_acknowledged_date, first_meeting_date, duration_days,
 count_start_date, due_date, skip_reason_category, skip_reason_detail,
 skip_reference_doc, 'in_progress', created_by_id, created_by_name, created_at, updated_at
FROM uat_investigation_dossiers;
