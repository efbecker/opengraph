-- =============================================================================
-- Security: TOTP two-factor authentication, recovery codes and security policy.
-- =============================================================================

SET client_min_messages = warning;

ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_secret_enc  text;        -- AES-256-GCM (purpose "totp", AAD = user id)
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_enabled_at  timestamptz;
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_last_step   bigint;      -- last accepted 30 s step (replay protection)

CREATE TABLE IF NOT EXISTS user_recovery_codes (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id     bigint      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    code_hash   char(64)    NOT NULL,                                   -- sha256 of the normalised code
    used_at     timestamptz,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS user_recovery_codes_user_idx ON user_recovery_codes (user_id) WHERE used_at IS NULL;

CREATE TABLE IF NOT EXISTS security_settings (
    id                  smallint    PRIMARY KEY DEFAULT 1,
    require_2fa_admins  boolean     NOT NULL DEFAULT true,               -- Super Admin / Client Admin must enrol
    require_2fa_viewers boolean     NOT NULL DEFAULT false,
    updated_by          bigint      REFERENCES users(id) ON DELETE SET NULL,
    updated_at          timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT security_settings_singleton CHECK (id = 1)
);
INSERT INTO security_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;
