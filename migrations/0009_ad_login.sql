-- =============================================================================
-- Active Directory (LDAP) login, login by user name, 2FA required per user and
-- "change the password on first access".
-- =============================================================================

SET client_min_messages = warning;

-- Where the password is checked: 'local' (Argon2id hash) or 'ldap' (bind on the AD).
ALTER TABLE users ADD COLUMN IF NOT EXISTS auth_source varchar(10) NOT NULL DEFAULT 'local';
DO $$ BEGIN
    ALTER TABLE users ADD CONSTRAINT users_auth_source_chk CHECK (auth_source IN ('local', 'ldap'));
EXCEPTION WHEN duplicate_object THEN NULL; END $$;

-- Optional login name (sAMAccountName for AD users, e.g. "joao.silva"; "admin" for the first access).
ALTER TABLE users ADD COLUMN IF NOT EXISTS username varchar(64);
DO $$ BEGIN
    ALTER TABLE users ADD CONSTRAINT users_username_chk CHECK (username IS NULL OR username ~ '^[a-z0-9][a-z0-9._-]{0,63}$');
EXCEPTION WHEN duplicate_object THEN NULL; END $$;
CREATE UNIQUE INDEX IF NOT EXISTS users_username_uq ON users (username) WHERE username IS NOT NULL;

-- 2FA required for this specific user (set by an administrator), on top of the role policy.
ALTER TABLE users ADD COLUMN IF NOT EXISTS require_2fa boolean NOT NULL DEFAULT false;

-- Default credentials created by install.sh must be replaced on the first login.
ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password boolean NOT NULL DEFAULT false;

-- 2FA is no longer forced on the first access: administrators turn it on per user
-- (or for a whole role in Segurança e Atualizações). Installations that never touched
-- the policy get the new default; an explicit choice (updated_by set) is kept.
ALTER TABLE security_settings ALTER COLUMN require_2fa_admins SET DEFAULT false;
UPDATE security_settings SET require_2fa_admins = false WHERE id = 1 AND updated_by IS NULL;

CREATE TABLE IF NOT EXISTS ldap_settings (
    id                  smallint     PRIMARY KEY DEFAULT 1,
    enabled             boolean      NOT NULL DEFAULT false,
    hosts               varchar(500) NOT NULL DEFAULT '',          -- one or more DCs, space/comma separated
    port                integer      NOT NULL DEFAULT 636,
    encryption          varchar(10)  NOT NULL DEFAULT 'ldaps',     -- ldaps | starttls | none
    verify_tls          boolean      NOT NULL DEFAULT true,
    base_dn             varchar(500) NOT NULL DEFAULT '',          -- DC=empresa,DC=local
    domain              varchar(255) NOT NULL DEFAULT '',          -- UPN suffix: empresa.local
    bind_dn             varchar(500),                              -- service account (optional)
    bind_password_enc   text,                                      -- AES-256-GCM (purpose "ldap")
    required_group      varchar(500),                              -- optional group DN (nested membership)
    timeout_s           integer      NOT NULL DEFAULT 8,
    updated_by          bigint       REFERENCES users(id) ON DELETE SET NULL,
    updated_at          timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT ldap_settings_singleton CHECK (id = 1),
    CONSTRAINT ldap_settings_encryption_chk CHECK (encryption IN ('ldaps', 'starttls', 'none'))
);
INSERT INTO ldap_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;
