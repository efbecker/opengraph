-- OpenGraph 0010: tags on dashboards, plus favorites and recently opened per user,
-- so the dashboard list stays usable with hundreds of dashboards.

SET client_min_messages = warning;

ALTER TABLE dashboards ADD COLUMN IF NOT EXISTS tags text[] NOT NULL DEFAULT '{}';
CREATE INDEX IF NOT EXISTS dashboards_tags_idx ON dashboards USING gin (tags);

-- One row per user and dashboard they starred or opened.
CREATE TABLE IF NOT EXISTS dashboard_user_state (
    user_id        bigint      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    dashboard_id   bigint      NOT NULL REFERENCES dashboards(id) ON DELETE CASCADE,
    favorite       boolean     NOT NULL DEFAULT false,
    last_viewed_at timestamptz,
    PRIMARY KEY (user_id, dashboard_id)
);
CREATE INDEX IF NOT EXISTS dashboard_user_state_dash_idx ON dashboard_user_state (dashboard_id);
