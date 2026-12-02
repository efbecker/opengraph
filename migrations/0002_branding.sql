-- =============================================================================
-- Branding: company identity (name, colours) and images stored in the database.
-- =============================================================================

SET client_min_messages = warning;

CREATE TABLE IF NOT EXISTS branding_settings (
    id                 smallint    PRIMARY KEY DEFAULT 1,
    company_name       varchar(80) NOT NULL DEFAULT 'OpenGraph',
    tagline            varchar(160) NOT NULL DEFAULT 'Dashboards NOC alimentados pelo Zabbix',
    accent_color       varchar(7),
    accent_color_2     varchar(7),
    show_name_with_logo boolean    NOT NULL DEFAULT true,
    updated_by         bigint      REFERENCES users(id) ON DELETE SET NULL,
    updated_at         timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT branding_settings_singleton CHECK (id = 1),
    CONSTRAINT branding_accent_chk   CHECK (accent_color   IS NULL OR accent_color   ~ '^#[0-9a-f]{6}$'),
    CONSTRAINT branding_accent_2_chk CHECK (accent_color_2 IS NULL OR accent_color_2 ~ '^#[0-9a-f]{6}$')
);
INSERT INTO branding_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

CREATE TABLE IF NOT EXISTS branding_assets (
    kind        varchar(16)  PRIMARY KEY,
    filename    varchar(200) NOT NULL,
    mime        varchar(64)  NOT NULL,
    size_bytes  integer      NOT NULL,
    width       integer,
    height      integer,
    sha256      char(64)     NOT NULL,
    data        bytea        NOT NULL,
    uploaded_by bigint       REFERENCES users(id) ON DELETE SET NULL,
    uploaded_at timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT branding_assets_kind_chk CHECK (kind IN ('logo', 'favicon', 'login_banner')),
    CONSTRAINT branding_assets_mime_chk CHECK (mime IN ('image/png', 'image/jpeg', 'image/webp', 'image/svg+xml', 'image/x-icon')),
    CONSTRAINT branding_assets_size_chk CHECK (size_bytes > 0 AND size_bytes <= 5242880)
);
