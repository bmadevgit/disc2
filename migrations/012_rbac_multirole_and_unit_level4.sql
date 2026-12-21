-- Multi-role RBAC support (uat_user_roles), local user citizen_id, and 4-level hierarchy (UnitLevel1-UnitLevel4).

-- 1. Link local test accounts to 13-digit citizen_id while preserving legacy demo accounts (citizen_id = '').
ALTER TABLE users ADD COLUMN citizen_id TEXT NOT NULL DEFAULT '';
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_citizen_id ON users(citizen_id) WHERE citizen_id <> '';

-- 2. Extend uat_access_assignments, user_unit_assignments, and uat_case_meta with unit_level4 (ฝ่าย/กลุ่มงาน).
ALTER TABLE uat_access_assignments ADD COLUMN unit_level4 TEXT NOT NULL DEFAULT '';
ALTER TABLE user_unit_assignments ADD COLUMN unit_level4 TEXT NOT NULL DEFAULT '';
ALTER TABLE uat_case_meta ADD COLUMN unit_level4 TEXT NOT NULL DEFAULT '';

CREATE INDEX IF NOT EXISTS idx_uat_case_meta_unit_levels_4
    ON uat_case_meta(unit_level1, unit_level2, unit_level3, unit_level4);

-- 3. Multi-role assignments table (supports users holding multiple roles such as agency_head + executive).
CREATE TABLE IF NOT EXISTS uat_user_roles (
    bma_personal_id TEXT NOT NULL REFERENCES uat_access_assignments(bma_personal_id) ON DELETE CASCADE,
    access_role TEXT NOT NULL CHECK(access_role IN ('admin','executive','agency_head','division_head','group_head','case_owner')),
    PRIMARY KEY (bma_personal_id, access_role)
);

CREATE INDEX IF NOT EXISTS idx_uat_user_roles_role ON uat_user_roles(access_role);

-- Backfill existing single-role assignments into uat_user_roles.
INSERT OR IGNORE INTO uat_user_roles(bma_personal_id, access_role)
SELECT bma_personal_id, access_role
FROM uat_access_assignments;
