-- Bootstrap metadata table created during Cloudflare One-Click Deploy.
-- Flarum v2.0 core & extension migrations run automatically during codeless first-run setup.
CREATE TABLE IF NOT EXISTS _flarum_serverless_meta (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL,
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

INSERT OR IGNORE INTO _flarum_serverless_meta (key, value)
VALUES ('edition', 'cloudflare-containers');
