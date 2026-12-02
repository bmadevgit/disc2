-- Refactor investigation dossiers: dossier_definition, per-team dossier_type, team result reporting (Part 1 & Part 2), and expanded audit event types.

ALTER TABLE uat_investigation_dossiers ADD COLUMN dossier_definition TEXT NOT NULL DEFAULT '';

ALTER TABLE uat_investigation_teams ADD COLUMN dossier_type TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_investigation_teams ADD COLUMN dossier_type_other TEXT NOT NULL DEFAULT '';

-- Backfill existing teams with their parent dossier's type
UPDATE uat_investigation_teams
SET dossier_type = COALESCE((SELECT d.dossier_type FROM uat_investigation_dossiers d WHERE d.id = uat_investigation_teams.dossier_id), ''),
    dossier_type_other = COALESCE((SELECT d.dossier_type_other FROM uat_investigation_dossiers d WHERE d.id = uat_investigation_teams.dossier_id), '')
WHERE dossier_type = '';

-- Part 1: Team-level investigation result reporting (1.1 & 1.2)
CREATE TABLE IF NOT EXISTS uat_investigation_team_results (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 team_id INTEGER NOT NULL UNIQUE REFERENCES uat_investigation_teams(id) ON DELETE CASCADE,
 report_doc_number TEXT NOT NULL DEFAULT '',
 report_doc_date TEXT NOT NULL DEFAULT '',
 report_outcome TEXT NOT NULL DEFAULT '' CHECK(report_outcome IN ('','มีมูล','ไม่มีมูล','อื่นๆ')),
 report_outcome_other TEXT NOT NULL DEFAULT '',
 report_severity TEXT NOT NULL DEFAULT '' CHECK(report_severity IN ('','ร้ายแรง','ไม่ร้ายแรง')),
 submission_doc_number TEXT NOT NULL DEFAULT '',
 submission_doc_date TEXT NOT NULL DEFAULT '',
 directive_doc_number TEXT NOT NULL DEFAULT '',
 directive_date TEXT NOT NULL DEFAULT '',
 commander_decision TEXT NOT NULL DEFAULT '' CHECK(commander_decision IN ('','ยุติเรื่อง','ให้สืบสวนเพิ่มเติม','อื่นๆ')),
 commander_decision_other TEXT NOT NULL DEFAULT '',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_team_results_team ON uat_investigation_team_results(team_id);

-- Part 2: Committee/Individual-level result outcomes (3.1, 3.2, 3.3)
CREATE TABLE IF NOT EXISTS uat_investigation_team_result_items (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 team_id INTEGER NOT NULL REFERENCES uat_investigation_teams(id) ON DELETE CASCADE,
 item_no INTEGER NOT NULL,
 report_outcome TEXT NOT NULL DEFAULT '' CHECK(report_outcome IN ('','มีมูล','ไม่มีมูล','อื่นๆ')),
 report_outcome_other TEXT NOT NULL DEFAULT '',
 commander_decision TEXT NOT NULL DEFAULT '' CHECK(commander_decision IN ('','ดำเนินการทางวินัย','ยุติเรื่อง','ส่งต่อผู้มีอำนาจ','ไม่อาจดำเนินการทางวินัยต่อไปได้','สืบสวนเพิ่มเติม','อื่นๆ')),
 commander_decision_other TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(team_id, item_no)
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_team_res_items_team ON uat_investigation_team_result_items(team_id, item_no);

CREATE TABLE IF NOT EXISTS uat_investigation_team_result_item_suspects (
 result_item_id INTEGER NOT NULL REFERENCES uat_investigation_team_result_items(id) ON DELETE CASCADE,
 suspect_id INTEGER NOT NULL REFERENCES uat_investigation_suspects(id) ON DELETE CASCADE,
 PRIMARY KEY(result_item_id, suspect_id)
);

-- Expand event_type CHECK constraint on uat_investigation_activity_logs to support extension_updated & result_reported
CREATE TABLE uat_investigation_activity_logs_new (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 event_type TEXT NOT NULL CHECK(event_type IN ('dossier_created','suspect_updated','action_method_updated','extension_updated','result_reported')),
 event_label TEXT NOT NULL DEFAULT '',
 description TEXT NOT NULL DEFAULT '',
 metadata_json TEXT NOT NULL DEFAULT '{}',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO uat_investigation_activity_logs_new(id, dossier_id, event_type, event_label, description, metadata_json, actor_id, actor_name, occurred_at)
SELECT id, dossier_id, event_type, event_label, description, metadata_json, actor_id, actor_name, occurred_at
FROM uat_investigation_activity_logs;

DROP TABLE uat_investigation_activity_logs;
ALTER TABLE uat_investigation_activity_logs_new RENAME TO uat_investigation_activity_logs;
CREATE INDEX IF NOT EXISTS idx_uat_inv_activity_dossier ON uat_investigation_activity_logs(dossier_id, id);
