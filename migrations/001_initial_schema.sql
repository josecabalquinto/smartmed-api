-- 001_initial_schema.sql
-- Versioned schema for the ESP32 medicine-counting API (Turso / libSQL / SQLite).
-- All timestamps are stored as ISO-8601 UTC strings (YYYY-MM-DDTHH:MM:SSZ).

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS devices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    last_seen_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS user_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_user_sessions_user_device
    ON user_sessions (user_id, device_id);

CREATE INDEX IF NOT EXISTS idx_user_sessions_expires_at
    ON user_sessions (expires_at);

CREATE TABLE IF NOT EXISTS medicines (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    strength TEXT NULL,
    form TEXT NULL,
    low_stock_threshold INTEGER NOT NULL DEFAULT 0 CHECK (low_stock_threshold >= 0),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_medicines_active_name
    ON medicines (is_active, name, id);

CREATE INDEX IF NOT EXISTS idx_medicines_active_code
    ON medicines (is_active, code);

CREATE TABLE IF NOT EXISTS calibrations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    medicine_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    created_by INTEGER NOT NULL,
    request_id TEXT NOT NULL,
    request_payload_hash TEXT NOT NULL,
    tare_raw INTEGER NOT NULL,
    one_piece_raw INTEGER NOT NULL,
    ten_pieces_raw INTEGER NOT NULL,
    sample_quantity INTEGER NOT NULL CHECK (sample_quantity = 10),
    units_per_piece REAL NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE RESTRICT,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE (device_id, request_id)
);

CREATE INDEX IF NOT EXISTS idx_calibrations_medicine_device_latest
    ON calibrations (medicine_id, device_id, created_at DESC, id DESC);

CREATE TABLE IF NOT EXISTS inventory_balances (
    medicine_id INTEGER PRIMARY KEY,
    quantity INTEGER NULL CHECK (quantity IS NULL OR quantity >= 0),
    version INTEGER NOT NULL DEFAULT 0 CHECK (version >= 0),
    updated_at TEXT NULL,
    FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS inventory_counts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    medicine_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    calibration_id INTEGER NOT NULL,
    created_by INTEGER NOT NULL,
    request_id TEXT NOT NULL,
    request_payload_hash TEXT NOT NULL,
    tare_raw INTEGER NOT NULL,
    reading_raw INTEGER NOT NULL,
    previous_quantity INTEGER NULL,
    quantity INTEGER NOT NULL CHECK (quantity >= 0),
    difference INTEGER NULL,
    resulting_inventory_version INTEGER NOT NULL CHECK (resulting_inventory_version >= 1),
    created_at TEXT NOT NULL,
    FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE RESTRICT,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE RESTRICT,
    FOREIGN KEY (calibration_id) REFERENCES calibrations(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE (device_id, request_id)
);

CREATE INDEX IF NOT EXISTS idx_inventory_counts_created
    ON inventory_counts (created_at DESC, id DESC);

CREATE INDEX IF NOT EXISTS idx_inventory_counts_medicine_created
    ON inventory_counts (medicine_id, created_at DESC, id DESC);

CREATE TABLE IF NOT EXISTS login_rate_limits (
    bucket_key TEXT PRIMARY KEY,
    attempts INTEGER NOT NULL CHECK (attempts >= 0),
    window_started_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_login_rate_limits_expires
    ON login_rate_limits (expires_at);
