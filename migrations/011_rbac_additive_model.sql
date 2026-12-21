-- Additive RBAC model: 6 assignable roles, UnitLevel1-3 session & case columns, and creator backfill.

-- 1. Rebuild uat_access_assignments with 6 roles (admin, executive, agency_head, division_head, group_head, case_owner)
--    and migrate legacy unit_head rows to agency_head.
CREATE TABLE uat_access_assignments_new (
    bma_personal_id TEXT PRIMARY KEY,
    display_name TEXT NOT NULL DEFAULT '',
    access_role TEXT NOT NULL CHECK(access_role IN ('admin','executive','agency_head','division_head','group_head','case_owner')),
    unit_level1 TEXT NOT NULL DEFAULT '',
    unit_level2 TEXT NOT NULL DEFAULT '',
    unit_level3 TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO uat_access_assignments_new(bma_personal_id, display_name, access_role, unit_level1, unit_level2, unit_level3, active, updated_at)
SELECT
    bma_personal_id,
    display_name,
    CASE WHEN access_role = 'unit_head' THEN 'agency_head' ELSE access_role END,
    unit_level1,
    unit_level2,
    '',
    active,
    updated_at
FROM uat_access_assignments;

DROP TABLE uat_access_assignments;
ALTER TABLE uat_access_assignments_new RENAME TO uat_access_assignments;

-- Ensure existing local admin accounts exist in uat_access_assignments so the last-admin safety guard protects them.
INSERT OR IGNORE INTO uat_access_assignments(bma_personal_id, display_name, access_role, unit_level1, unit_level2, unit_level3, active)
SELECT CAST(id AS TEXT), name, 'admin', '', '', '', 1
FROM users
WHERE role = 'admin';

-- 2. Extend user_unit_assignments to persist UnitLevel1-3 from auth sessions.
ALTER TABLE user_unit_assignments ADD COLUMN unit_level2 TEXT NOT NULL DEFAULT '';
ALTER TABLE user_unit_assignments ADD COLUMN unit_level3 TEXT NOT NULL DEFAULT '';

-- 3. Extend uat_case_meta with unit_level3 for group_head additive view scope.
ALTER TABLE uat_case_meta ADD COLUMN unit_level3 TEXT NOT NULL DEFAULT '';

CREATE INDEX IF NOT EXISTS idx_uat_case_meta_unit_levels ON uat_case_meta(unit_level1, unit_level2, unit_level3);
CREATE INDEX IF NOT EXISTS idx_cases_submitted_by_id ON cases(submitted_by_id);

-- Backfill cases.submitted_by_id from active uat_case_owners when missing.
UPDATE cases
SET submitted_by_id = (
    SELECT o.bma_personal_id
    FROM uat_case_owners o
    WHERE o.case_id = cases.id AND o.ended_at IS NULL
    ORDER BY o.id ASC
    LIMIT 1
)
WHERE (submitted_by_id IS NULL OR submitted_by_id = '')
  AND EXISTS (
      SELECT 1 FROM uat_case_owners o
      WHERE o.case_id = cases.id AND o.ended_at IS NULL
  );
