-- OpenGraph 0003: Grafana-compatible dashboards.
-- Optional host-group scope per Zabbix connection (exact name or /regex/).
-- Every proxied Zabbix call made through the connection is confined to the
-- matching host groups, so tenants that share one Zabbix API token only ever
-- see their own hosts, items and problems.
ALTER TABLE zabbix_connections ADD COLUMN IF NOT EXISTS allowed_groups varchar(500);
