-- OpenGraph 0008: dashboard templates ("modelos") managed in Administração → Modelos.
-- The built-in ones (resources/dashboard-templates/*.json) are copied here on first use
-- (builtin_key) and become editable like any other; deleting one only hides it.
CREATE TABLE IF NOT EXISTS dashboard_templates (
    id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    uid          uuid         NOT NULL DEFAULT gen_random_uuid(),
    -- NULL = global (managed by Super Admins). Reserved for client-owned templates.
    tenant_id    bigint       REFERENCES tenants(id) ON DELETE CASCADE,
    builtin_key  varchar(60),
    title        varchar(190) NOT NULL,
    description  text         NOT NULL DEFAULT '',
    icon         varchar(16)  NOT NULL DEFAULT '📊',
    sort_order   integer      NOT NULL DEFAULT 0,
    -- 'grafana' = Grafana dashboard JSON; 'opengraph' = OpenGraph export format
    kind         varchar(20)  NOT NULL,
    content      jsonb        NOT NULL,
    -- text variables, written as {name} anywhere in the template: [ {name, label, default} ]
    variables    jsonb        NOT NULL DEFAULT '[]'::jsonb,
    version      integer      NOT NULL DEFAULT 1,
    deleted_at   timestamptz,
    created_by   bigint       REFERENCES users(id) ON DELETE SET NULL,
    updated_by   bigint       REFERENCES users(id) ON DELETE SET NULL,
    created_at   timestamptz  NOT NULL DEFAULT now(),
    updated_at   timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT dashboard_templates_uid_uq     UNIQUE (uid),
    CONSTRAINT dashboard_templates_builtin_uq UNIQUE (builtin_key),
    CONSTRAINT dashboard_templates_kind_chk   CHECK (kind IN ('grafana', 'opengraph')),
    CONSTRAINT dashboard_templates_vars_chk   CHECK (jsonb_typeof(variables) = 'array')
);
CREATE INDEX IF NOT EXISTS dashboard_templates_tenant_idx ON dashboard_templates (tenant_id);

DROP TRIGGER IF EXISTS dashboard_templates_touch ON dashboard_templates;
CREATE TRIGGER dashboard_templates_touch BEFORE UPDATE ON dashboard_templates
    FOR EACH ROW EXECUTE FUNCTION og_touch_updated_at();

-- Dashboards remember the template (and the values used) they were created from, so a
-- newer template version can be applied later, only when an admin decides to.
ALTER TABLE dashboards ADD COLUMN IF NOT EXISTS template_id      bigint REFERENCES dashboard_templates(id) ON DELETE SET NULL;
ALTER TABLE dashboards ADD COLUMN IF NOT EXISTS template_version integer;
ALTER TABLE dashboards ADD COLUMN IF NOT EXISTS template_params  jsonb;
CREATE INDEX IF NOT EXISTS dashboards_template_idx ON dashboards (template_id);
