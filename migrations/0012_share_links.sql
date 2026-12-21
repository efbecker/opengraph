-- OpenGraph 0012: public links ("Links públicos") for NOC TVs and clients.
-- A link opens one or more dashboards (or a TV Wall playlist) read-only, in TV mode,
-- without login. The token only exists in the URL: the database keeps its SHA-256
-- (lookup) and a copy encrypted with APP_KEY (so admins can copy the link again).
-- Every link belongs to one client; only that client's dashboards can be shown.
--   kind 'dashboards': items = [ { "dashboard_uid": "...", "interval": 60 } ]
--   kind 'playlist'  : playlist_id (the playlist's current dashboards, same client only)

SET client_min_messages = warning;

-- Super Admin decides, per client, whether that client's Client Admins may create links.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS allow_share_links boolean NOT NULL DEFAULT false;

CREATE TABLE IF NOT EXISTS share_links (
    id               bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    tenant_id        bigint       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name             varchar(150) NOT NULL,
    token_hash       char(64)     NOT NULL,
    token_enc        text         NOT NULL,
    kind             varchar(10)  NOT NULL DEFAULT 'dashboards',
    items            jsonb        NOT NULL DEFAULT '[]'::jsonb,
    playlist_id      bigint       REFERENCES playlists(id) ON DELETE SET NULL,
    default_interval integer      NOT NULL DEFAULT 60,
    allowed_ips      jsonb        NOT NULL DEFAULT '[]'::jsonb,
    expires_at       timestamptz,
    revoked_at       timestamptz,
    last_access_at   timestamptz,
    last_access_ip   inet,
    access_count     bigint       NOT NULL DEFAULT 0,
    created_by       bigint       REFERENCES users(id) ON DELETE SET NULL,
    updated_by       bigint       REFERENCES users(id) ON DELETE SET NULL,
    created_at       timestamptz  NOT NULL DEFAULT now(),
    updated_at       timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT share_links_token_uq     UNIQUE (token_hash),
    CONSTRAINT share_links_kind_chk     CHECK (kind IN ('dashboards', 'playlist')),
    CONSTRAINT share_links_items_chk    CHECK (jsonb_typeof(items) = 'array'),
    CONSTRAINT share_links_ips_chk      CHECK (jsonb_typeof(allowed_ips) = 'array'),
    CONSTRAINT share_links_interval_chk CHECK (default_interval BETWEEN 10 AND 3600)
);
CREATE INDEX IF NOT EXISTS share_links_tenant_idx ON share_links (tenant_id);
DROP TRIGGER IF EXISTS share_links_touch ON share_links;
CREATE TRIGGER share_links_touch BEFORE UPDATE ON share_links FOR EACH ROW
    WHEN (OLD.* IS DISTINCT FROM NEW.* AND OLD.last_access_at IS NOT DISTINCT FROM NEW.last_access_at)
    EXECUTE FUNCTION og_touch_updated_at();
