CREATE TABLE IF NOT EXISTS uat_investigation_dossiers (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_code TEXT NOT NULL UNIQUE,
 dossier_type TEXT NOT NULL DEFAULT '',
 dossier_type_other TEXT NOT NULL DEFAULT '',
 suspect_mode TEXT NOT NULL DEFAULT 'unknown' CHECK(suspect_mode IN ('unknown','known')),
 action_type TEXT NOT NULL DEFAULT 'conduct' CHECK(action_type IN ('conduct','skip')),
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
 created_by_id TEXT NOT NULL DEFAULT '',
 created_by_name TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS uat_investigation_dossier_cases (
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 case_id INTEGER NOT NULL REFERENCES cases(id) ON DELETE CASCADE,
 PRIMARY KEY(dossier_id, case_id)
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_dossier_cases_case ON uat_investigation_dossier_cases(case_id);

CREATE TABLE IF NOT EXISTS uat_investigation_suspects (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 sequence_no INTEGER NOT NULL,
 alias_name TEXT NOT NULL DEFAULT '',
 personnel_type TEXT NOT NULL DEFAULT '',
 current_status TEXT NOT NULL DEFAULT '',
 remarks TEXT NOT NULL DEFAULT '',
 in_investigation_scope INTEGER NOT NULL DEFAULT 1 CHECK(in_investigation_scope IN (0,1)),
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(dossier_id, sequence_no)
);

CREATE TABLE IF NOT EXISTS uat_investigation_activity_logs (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 event_type TEXT NOT NULL CHECK(event_type IN ('dossier_created','suspect_updated','action_method_updated')),
 event_label TEXT NOT NULL DEFAULT '',
 description TEXT NOT NULL DEFAULT '',
 metadata_json TEXT NOT NULL DEFAULT '{}',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_activity_dossier ON uat_investigation_activity_logs(dossier_id, id);
