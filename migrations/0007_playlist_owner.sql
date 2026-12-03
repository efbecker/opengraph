-- OpenGraph 0007: TV Wall playlists belong to the client that created them.
-- owner_user_id set  => personal playlist (created by a Super Admin): only that user sees it.
-- owner_user_id NULL => client playlist: visible to that client's users only (never to Super Admins).
ALTER TABLE playlists ADD COLUMN IF NOT EXISTS owner_user_id bigint REFERENCES users(id) ON DELETE CASCADE;

UPDATE playlists p SET owner_user_id = p.created_by
  FROM users u
 WHERE u.id = p.created_by AND u.role = 'super_admin' AND p.owner_user_id IS NULL;

-- Mixed-client playlists whose Super Admin creator is gone have no owner left.
DELETE FROM playlists WHERE tenant_id IS NULL AND owner_user_id IS NULL;

CREATE INDEX IF NOT EXISTS playlists_owner_idx ON playlists (owner_user_id);
