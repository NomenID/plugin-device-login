CREATE TABLE device_login_requests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  token_hash TEXT NOT NULL UNIQUE,
  session_hash TEXT NOT NULL,
  user_id INTEGER NOT NULL,
  code TEXT NOT NULL,
  state TEXT NOT NULL DEFAULT 'pending',
  redirect_to TEXT NOT NULL DEFAULT '/dashboard',
  ip TEXT NULL,
  device TEXT NULL,
  location TEXT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  decided_at TEXT NULL,
  consumed_at TEXT NULL
);
CREATE INDEX idx_device_login_user ON device_login_requests (user_id, state, expires_at);
CREATE INDEX idx_device_login_ip ON device_login_requests (ip, created_at);
