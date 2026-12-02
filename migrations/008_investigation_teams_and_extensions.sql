CREATE TABLE IF NOT EXISTS uat_investigation_teams (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 dossier_id INTEGER NOT NULL REFERENCES uat_investigation_dossiers(id) ON DELETE CASCADE,
 team_no INTEGER NOT NULL,
 team_definition TEXT NOT NULL DEFAULT '',
 investigation_method TEXT NOT NULL CHECK(investigation_method IN ('authority_direct','assigned_officer','fact_checking_committee','fact_finding_committee')),
 action_start_date TEXT NOT NULL DEFAULT '',
 action_remarks TEXT NOT NULL DEFAULT '',
 order_number TEXT NOT NULL DEFAULT '',
 order_date TEXT NOT NULL DEFAULT '',
 chair_acknowledged_date TEXT NOT NULL DEFAULT '',
 first_meeting_date TEXT NOT NULL DEFAULT '',
 duration_days INTEGER NOT NULL DEFAULT 30,
 count_start_date TEXT NOT NULL DEFAULT '',
 due_date TEXT NOT NULL DEFAULT '',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(dossier_id, team_no)
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_teams_dossier ON uat_investigation_teams(dossier_id, team_no);

CREATE TABLE IF NOT EXISTS uat_investigation_team_suspects (
 team_id INTEGER NOT NULL REFERENCES uat_investigation_teams(id) ON DELETE CASCADE,
 suspect_id INTEGER NOT NULL REFERENCES uat_investigation_suspects(id) ON DELETE CASCADE,
 PRIMARY KEY(team_id, suspect_id)
);

CREATE TABLE IF NOT EXISTS uat_investigation_team_extensions (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 team_id INTEGER NOT NULL REFERENCES uat_investigation_teams(id) ON DELETE CASCADE,
 extension_no INTEGER NOT NULL,
 approval_doc_number TEXT NOT NULL DEFAULT '',
 approval_date TEXT NOT NULL DEFAULT '',
 additional_days INTEGER NOT NULL DEFAULT 0,
 new_due_date TEXT NOT NULL DEFAULT '',
 reason TEXT NOT NULL DEFAULT '',
 actor_id TEXT NOT NULL DEFAULT '',
 actor_name TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(team_id, extension_no)
);
CREATE INDEX IF NOT EXISTS idx_uat_inv_team_ext_team ON uat_investigation_team_extensions(team_id, extension_no);

ALTER TABLE uat_tracks ADD COLUMN team_definition TEXT NOT NULL DEFAULT '';

-- Backfill existing conduct dossiers as Team 1
INSERT OR IGNORE INTO uat_investigation_teams(
 dossier_id, team_no, team_definition, investigation_method,
 action_start_date, action_remarks, order_number, order_date,
 chair_acknowledged_date, first_meeting_date, duration_days,
 count_start_date, due_date, actor_id, actor_name, created_at, updated_at
)
SELECT
 id, 1, '', investigation_method,
 action_start_date, action_remarks, order_number, order_date,
 chair_acknowledged_date, first_meeting_date, duration_days,
 count_start_date, due_date, created_by_id, created_by_name, created_at, updated_at
FROM uat_investigation_dossiers
WHERE action_type = 'conduct'
  AND investigation_method IN ('authority_direct','assigned_officer','fact_checking_committee','fact_finding_committee');

INSERT OR IGNORE INTO uat_investigation_team_suspects(team_id, suspect_id)
SELECT t.id, s.id
FROM uat_investigation_teams t
JOIN uat_investigation_suspects s ON s.dossier_id = t.dossier_id
WHERE s.in_investigation_scope = 1;
