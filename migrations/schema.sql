-- =============================================================================
-- OpenGraph - PostgreSQL 17+ schema
-- Applied by the setup wizard / bin/migrate.php. Idempotent where practical.
-- =============================================================================

SET client_min_messages = warning;

-- gen_random_uuid() is built into PostgreSQL 13+ (no extension required).

-- ---------------------------------------------------------------------------
-- Migration bookkeeping
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
    filename    text        PRIMARY KEY,
    checksum    char(64)    NOT NULL,
    applied_at  timestamptz NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- Tenants (clients / organizations)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tenants (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name        varchar(150) NOT NULL,
    slug        varchar(80)  NOT NULL,
    description text,
    is_active   boolean      NOT NULL DEFAULT true,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT tenants_slug_uq     UNIQUE (slug),
    CONSTRAINT tenants_slug_format CHECK (slug ~ '^[a-z0-9][a-z0-9-]{0,79}$')
);

-- ---------------------------------------------------------------------------
-- Users
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id                  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email               varchar(254) NOT NULL,
    name                varchar(150) NOT NULL,
    password_hash       varchar(255) NOT NULL,             -- Argon2id
    role                varchar(20)  NOT NULL DEFAULT 'noc_viewer',
    is_active           boolean      NOT NULL DEFAULT true,
    session_version     integer      NOT NULL DEFAULT 1,   -- bump => all sessions invalid
    failed_logins       integer      NOT NULL DEFAULT 0,
    locked_until        timestamptz,
    last_login_at       timestamptz,
    last_login_ip       inet,
    password_changed_at timestamptz  NOT NULL DEFAULT now(),
    created_at          timestamptz  NOT NULL DEFAULT now(),
    updated_at          timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT users_role_chk  CHECK (role IN ('super_admin', 'client_admin', 'noc_viewer')),
    CONSTRAINT users_email_chk CHECK (email = lower(email) AND position('@' in email) > 1)
);
CREATE UNIQUE INDEX IF NOT EXISTS users_email_uq ON users (email);

CREATE TABLE IF NOT EXISTS user_tenants (
    user_id    bigint      NOT NULL REFERENCES users(id)   ON DELETE CASCADE,
    tenant_id  bigint      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, tenant_id)
);
CREATE INDEX IF NOT EXISTS user_tenants_tenant_idx ON user_tenants (tenant_id);

-- ---------------------------------------------------------------------------
-- Password recovery (token stored as SHA-256 hex, single use, 30 min TTL)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS password_resets (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id     bigint      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash  char(64)    NOT NULL,
    expires_at  timestamptz NOT NULL,
    used_at     timestamptz,
    request_ip  inet,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT password_resets_token_uq UNIQUE (token_hash)
);
CREATE INDEX IF NOT EXISTS password_resets_user_idx ON password_resets (user_id);

-- ---------------------------------------------------------------------------
-- Login attempts (brute-force protection by IP and by e-mail)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ip          inet         NOT NULL,
    email       varchar(254),
    success     boolean      NOT NULL,
    created_at  timestamptz  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS login_attempts_ip_idx    ON login_attempts (ip, created_at DESC);
CREATE INDEX IF NOT EXISTS login_attempts_email_idx ON login_attempts (email, created_at DESC);

-- ---------------------------------------------------------------------------
-- SMTP settings (single row). Password encrypted with AES-256-GCM.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS smtp_settings (
    id            smallint     PRIMARY KEY DEFAULT 1,
    host          varchar(255) NOT NULL DEFAULT '',
    port          integer      NOT NULL DEFAULT 587,
    security      varchar(10)  NOT NULL DEFAULT 'starttls',
    username      varchar(255),
    password_enc  text,
    from_email    varchar(254) NOT NULL DEFAULT '',
    from_name     varchar(150) NOT NULL DEFAULT 'OpenGraph',
    timeout_s     integer      NOT NULL DEFAULT 15,
    verify_ssl    boolean      NOT NULL DEFAULT true,
    updated_at    timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT smtp_single_row  CHECK (id = 1),
    CONSTRAINT smtp_port_chk    CHECK (port BETWEEN 1 AND 65535),
    CONSTRAINT smtp_security_chk CHECK (security IN ('none', 'ssl', 'starttls'))
);
INSERT INTO smtp_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

-- ---------------------------------------------------------------------------
-- Zabbix API connections (per tenant). Secret encrypted with AES-256-GCM.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS zabbix_connections (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    tenant_id       bigint       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name            varchar(150) NOT NULL,
    url             varchar(500) NOT NULL,
    auth_type       varchar(10)  NOT NULL DEFAULT 'token',
    username        varchar(255),
    secret_enc      text         NOT NULL,       -- API token or password (AES-256-GCM)
    verify_ssl      boolean      NOT NULL DEFAULT true,
    timeout_s       integer      NOT NULL DEFAULT 10,
    cache_ttl_s     integer      NOT NULL DEFAULT 30,
    is_active       boolean      NOT NULL DEFAULT true,
    zabbix_version  varchar(32),
    last_test_at    timestamptz,
    last_test_ok    boolean,
    created_at      timestamptz  NOT NULL DEFAULT now(),
    updated_at      timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT zbx_auth_type_chk CHECK (auth_type IN ('token', 'userpass')),
    CONSTRAINT zbx_url_chk       CHECK (url ~* '^https?://'),
    CONSTRAINT zbx_timeout_chk   CHECK (timeout_s BETWEEN 1 AND 120),
    CONSTRAINT zbx_ttl_chk       CHECK (cache_ttl_s BETWEEN 0 AND 3600),
    CONSTRAINT zbx_userpass_chk  CHECK (auth_type = 'token' OR username IS NOT NULL),
    CONSTRAINT zbx_name_uq       UNIQUE (tenant_id, name)
);

-- ---------------------------------------------------------------------------
-- Dashboards & widgets
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS dashboards (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uid         uuid         NOT NULL DEFAULT gen_random_uuid(),
    tenant_id   bigint       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    title       varchar(200) NOT NULL,
    description text,
    -- { "timeRange": "1h", "refresh": "30s", "columns": 12, "cellHeight": 60 }
    settings    jsonb        NOT NULL DEFAULT '{}'::jsonb,
    created_by  bigint       REFERENCES users(id) ON DELETE SET NULL,
    updated_by  bigint       REFERENCES users(id) ON DELETE SET NULL,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT dashboards_uid_uq       UNIQUE (uid),
    CONSTRAINT dashboards_settings_chk CHECK (jsonb_typeof(settings) = 'object')
);
CREATE INDEX IF NOT EXISTS dashboards_tenant_idx ON dashboards (tenant_id);

CREATE TABLE IF NOT EXISTS widgets (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uid           uuid         NOT NULL DEFAULT gen_random_uuid(),
    dashboard_id  bigint       NOT NULL REFERENCES dashboards(id) ON DELETE CASCADE,
    title         varchar(200) NOT NULL DEFAULT 'Painel',
    -- { "x": 0, "y": 0, "w": 4, "h": 4 }
    grid          jsonb        NOT NULL DEFAULT '{"x":0,"y":0,"w":4,"h":4}'::jsonb,
    -- [ { "alias": "cpu_load", "type": "item", "connection_id": 1, "itemid": "12345", ... } ]
    metrics       jsonb        NOT NULL DEFAULT '[]'::jsonb,
    -- { "html": "...", "css": "...", "js": "..." }
    code          jsonb        NOT NULL DEFAULT '{"html":"","css":"","js":""}'::jsonb,
    -- { "template": "kpi-card", "transparent": false, "showTitle": true }
    options       jsonb        NOT NULL DEFAULT '{}'::jsonb,
    created_at    timestamptz  NOT NULL DEFAULT now(),
    updated_at    timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT widgets_uid_uq      UNIQUE (uid),
    CONSTRAINT widgets_grid_chk    CHECK (jsonb_typeof(grid) = 'object'),
    CONSTRAINT widgets_metrics_chk CHECK (jsonb_typeof(metrics) = 'array'),
    CONSTRAINT widgets_code_chk    CHECK (jsonb_typeof(code) = 'object'),
    CONSTRAINT widgets_options_chk CHECK (jsonb_typeof(options) = 'object')
);
CREATE INDEX IF NOT EXISTS widgets_dashboard_idx ON widgets (dashboard_id);

-- ---------------------------------------------------------------------------
-- Short-lived Zabbix response cache (shared by all NOC screens)
-- ---------------------------------------------------------------------------
CREATE UNLOGGED TABLE IF NOT EXISTS zabbix_cache (
    cache_key      char(64)    PRIMARY KEY,        -- sha256(connection|method|params)
    connection_id  bigint      NOT NULL REFERENCES zabbix_connections(id) ON DELETE CASCADE,
    method         varchar(64) NOT NULL,
    response       jsonb       NOT NULL,
    expires_at     timestamptz NOT NULL,
    created_at     timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS zabbix_cache_expires_idx ON zabbix_cache (expires_at);
CREATE INDEX IF NOT EXISTS zabbix_cache_conn_idx    ON zabbix_cache (connection_id);

-- ---------------------------------------------------------------------------
-- Audit trail
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id     bigint       REFERENCES users(id)   ON DELETE SET NULL,
    tenant_id   bigint       REFERENCES tenants(id) ON DELETE SET NULL,
    action      varchar(80)  NOT NULL,
    entity      varchar(60),
    entity_id   varchar(64),
    details     jsonb        NOT NULL DEFAULT '{}'::jsonb,
    ip          inet,
    user_agent  varchar(400),
    created_at  timestamptz  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS audit_logs_created_idx ON audit_logs (created_at DESC);
CREATE INDEX IF NOT EXISTS audit_logs_user_idx    ON audit_logs (user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS audit_logs_tenant_idx  ON audit_logs (tenant_id, created_at DESC);

-- ---------------------------------------------------------------------------
-- Generic key/value application settings
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app_settings (
    key         varchar(80) PRIMARY KEY,
    value       jsonb       NOT NULL,
    updated_at  timestamptz NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- updated_at trigger
-- ---------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION og_touch_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    NEW.updated_at := now();
    RETURN NEW;
END;
$$;

DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['tenants', 'users', 'zabbix_connections', 'dashboards', 'widgets', 'smtp_settings']
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS %I_touch ON %I', t, t);
        EXECUTE format('CREATE TRIGGER %I_touch BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION og_touch_updated_at()', t, t);
    END LOOP;
END;
$$;
