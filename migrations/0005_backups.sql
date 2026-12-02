-- =============================================================================
-- Application backups: schedule settings and history (Admin → Backup).
-- =============================================================================

SET client_min_messages = warning;

CREATE TABLE IF NOT EXISTS backup_settings (
    id             smallint    PRIMARY KEY DEFAULT 1,
    enabled        boolean     NOT NULL DEFAULT true,
    frequency      varchar(10) NOT NULL DEFAULT 'daily',     -- hourly | daily | weekly
    run_at         time        NOT NULL DEFAULT '02:00',      -- server local time (daily/weekly); minute for hourly
    weekday        smallint    NOT NULL DEFAULT 0,            -- 0 = domingo (weekly)
    keep_count     integer     NOT NULL DEFAULT 14,
    password_enc   text,                                      -- AES-GCM with APP_KEY (needed by the scheduler)
    verify_restore boolean     NOT NULL DEFAULT true,         -- test-restore every new backup
    updated_by     varchar(254),                              -- e-mail (no FK: survives a restore)
    updated_at     timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT backup_settings_singleton CHECK (id = 1),
    CONSTRAINT backup_settings_freq_chk  CHECK (frequency IN ('hourly', 'daily', 'weekly')),
    CONSTRAINT backup_settings_wd_chk    CHECK (weekday BETWEEN 0 AND 6),
    CONSTRAINT backup_settings_keep_chk  CHECK (keep_count BETWEEN 1 AND 365)
);
INSERT INTO backup_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

CREATE TABLE IF NOT EXISTS backups (
    id             bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    kind           varchar(12)  NOT NULL,                     -- manual | scheduled | safety | uploaded
    status         varchar(12)  NOT NULL DEFAULT 'running',   -- running | ok | failed | restored | deleted
    filename       varchar(200),
    size_bytes     bigint,
    sha256         char(64),
    encrypted      boolean      NOT NULL DEFAULT false,
    tables_count   integer,
    rows_count     bigint,
    duration_ms    integer,
    message        text,
    verify_status  varchar(12),                               -- ok | failed | skipped
    verify_message text,
    verified_at    timestamptz,
    created_by     varchar(254),                              -- e-mail (no FK: survives a restore)
    created_at     timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT backups_kind_chk   CHECK (kind IN ('manual', 'scheduled', 'safety', 'uploaded')),
    CONSTRAINT backups_status_chk CHECK (status IN ('running', 'ok', 'failed', 'deleted'))
);
CREATE INDEX IF NOT EXISTS backups_created_idx ON backups (created_at DESC);
