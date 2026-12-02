-- OpenGraph 0006: saved TV Wall playlists.
-- tenant_id set  => every dashboard belongs to that client; visible to its users.
-- tenant_id NULL => mixes clients; visible to Super Admins only.
CREATE TABLE IF NOT EXISTS playlists (
    id               bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uid              uuid         NOT NULL DEFAULT gen_random_uuid(),
    tenant_id        bigint       REFERENCES tenants(id) ON DELETE CASCADE,
    name             varchar(150) NOT NULL,
    default_interval integer      NOT NULL DEFAULT 60,
    -- [ { "dashboard_uid": "...", "interval": 60 | null } ]
    items            jsonb        NOT NULL DEFAULT '[]'::jsonb,
    created_by       bigint       REFERENCES users(id) ON DELETE SET NULL,
    updated_by       bigint       REFERENCES users(id) ON DELETE SET NULL,
    created_at       timestamptz  NOT NULL DEFAULT now(),
    updated_at       timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT playlists_uid_uq       UNIQUE (uid),
    CONSTRAINT playlists_items_chk    CHECK (jsonb_typeof(items) = 'array'),
    CONSTRAINT playlists_interval_chk CHECK (default_interval BETWEEN 10 and 3600)
);
CREATE INDEX IF NOT EXISTS playlists_tenant_idx ON playlists (tenant_id);
DROP TRIGGER IF EXISTS playlists_touch ON playlists;
CREATE TRIGGER playlists_touch BEFORE UPDATE ON playlists FOR EACH ROW EXECUTE FUNCTION og_touch_updated_at();
