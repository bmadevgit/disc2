-- Immutable audit log for role assignment changes in /roles.php.

CREATE TABLE IF NOT EXISTS role_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target_citizen_id TEXT NOT NULL,
    target_display_name TEXT,
    action TEXT NOT NULL CHECK(action IN ('CREATE','UPDATE','TOGGLE_ACTIVE','DELETE')),
    old_role TEXT,
    new_role TEXT,
    old_is_active INTEGER CHECK(old_is_active IS NULL OR old_is_active IN (0,1)),
    new_is_active INTEGER CHECK(new_is_active IS NULL OR new_is_active IN (0,1)),
    actor_citizen_id TEXT NOT NULL,
    actor_name TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_role_audit_logs_target ON role_audit_logs(target_citizen_id, id DESC);
CREATE INDEX IF NOT EXISTS idx_role_audit_logs_created ON role_audit_logs(created_at DESC, id DESC);

CREATE TRIGGER IF NOT EXISTS trg_role_audit_logs_no_update
BEFORE UPDATE ON role_audit_logs
BEGIN
    SELECT RAISE(ABORT, 'role_audit_logs is immutable');
END;

CREATE TRIGGER IF NOT EXISTS trg_role_audit_logs_no_delete
BEFORE DELETE ON role_audit_logs
BEGIN
    SELECT RAISE(ABORT, 'role_audit_logs is immutable');
END;
