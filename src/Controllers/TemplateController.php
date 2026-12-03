<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Dashboard\DashboardTemplates;

/**
 * Administração → Modelos: create, edit, duplicate, reorder and delete dashboard templates,
 * import them from Grafana/OpenGraph JSON or save an existing dashboard as a template.
 *
 * Today only Super Admins manage templates (global, tenant_id NULL). Client Admins create
 * dashboards from them and decide when to apply a new template version to a dashboard.
 * Client-owned templates (tenant_id set) are prepared in the schema and in canEditTemplate().
 */
final class TemplateController extends Controller
{
    public static function canManage(array $u): bool
    {
        return Auth::isSuper($u);
    }

    private static function canEditTemplate(array $u, array $t): bool
    {
        // Client-owned templates (tenant_id set) may later be opened to that client's Client Admins.
        return Auth::isSuper($u);
    }

    private function requireManager(Request $req, bool $csrf = true): array
    {
        $u = Auth::require($req);
        if (!self::canManage($u)) {
            throw new HttpException(403, 'Somente o Super Admin gerencia modelos.');
        }
        if ($csrf) {
            Session::verifyCsrf($req);
        }
        return $u;
    }

    private function editable(array $u, int $id): array
    {
        $t = DashboardTemplates::find($id);
        if (!self::canEditTemplate($u, $t)) {
            throw new HttpException(403, 'Sem permissão para alterar este modelo.');
        }
        return $t;
    }

    private static function enc(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Title/description/icon from the request. @return array{0:string,1:string,2:string} */
    private function meta(Request $req, array $fallback = []): array
    {
        $title = trim((string) $req->input('title', '')) ?: (string) ($fallback['title'] ?? '');
        if ($title === '') {
            throw new HttpException(422, 'Campo obrigatório: Nome do modelo.', ['field' => 'title']);
        }
        $desc = $req->input('description');
        $desc = $desc === null ? (string) ($fallback['description'] ?? '') : trim((string) $desc);
        $icon = trim((string) $req->input('icon', '')) ?: (string) ($fallback['icon'] ?? '📊');
        return [mb_substr($title, 0, 190), mb_substr($desc, 0, 2000), mb_substr($icon, 0, 8)];
    }

    /** GET /api/admin/dashboard-templates/{id}: with content (for download / editing). */
    public function show(Request $req): void
    {
        $u = $this->requireManager($req, false);
        $t = $this->editable($u, $req->intParam('id'));
        if ($req->query['download'] ?? false) {
            $file = preg_replace('/[^A-Za-z0-9_-]+/', '-', $t['title']) . ($t['kind'] === 'grafana' ? '.grafana.json' : '.opengraph.json');
            header('Content-Disposition: attachment; filename="' . $file . '"');
            Response::json($t['content']);
        }
        Response::json(['template' => DashboardTemplates::row($t, true)]);
    }

    /** POST /api/admin/dashboard-templates {title, description, icon, variables, content, replacements} */
    public function create(Request $req): void
    {
        $u = $this->requireManager($req);
        [$kind, $content] = DashboardTemplates::detect($req->input('content'));
        $content = DashboardTemplates::replaceTexts($content, $req->input('replacements'));
        $g = $kind === 'grafana' ? ($content['dashboard'] ?? $content) : $content['dashboard'];
        [$title, $desc, $icon] = $this->meta($req, ['title' => (string) ($g['title'] ?? ''), 'description' => (string) ($g['description'] ?? '')]);
        $vars = DashboardTemplates::withReplacementVars(DashboardTemplates::cleanVariables($req->input('variables', [])), $req->input('replacements'), $kind, $content);
        $row = $this->db()->one(
            "INSERT INTO dashboard_templates (title, description, icon, sort_order, kind, content, variables, created_by, updated_by)
             VALUES (:t, :d, :i, (SELECT COALESCE(max(sort_order), 0) + 1 FROM dashboard_templates), :k, CAST(:c AS jsonb), CAST(:v AS jsonb), :u, :u)
             RETURNING id",
            ['t' => $title, 'd' => $desc, 'i' => $icon, 'k' => $kind, 'c' => self::enc($content), 'v' => self::enc($vars), 'u' => (int) $u['id']]
        );
        Audit::log($req, (int) $u['id'], 'template.create', 'dashboard_template', $row['id'], ['title' => $title, 'kind' => $kind]);
        Response::json(['ok' => true, 'id' => (int) $row['id']]);
    }

    /**
     * PUT /api/admin/dashboard-templates/{id} {title, description, icon, variables?, content?, replacements?}
     * A new content, new variables or text replacements make a new version: dashboards built
     * from the template are then offered the update (never applied automatically).
     */
    public function update(Request $req): void
    {
        $u = $this->requireManager($req);
        $t = $this->editable($u, $req->intParam('id'));
        [$title, $desc, $icon] = $this->meta($req, $t);
        $kind = $t['kind'];
        $content = $t['content'];
        if ($req->input('content') !== null) {
            [$kind, $content] = DashboardTemplates::detect($req->input('content'));
        }
        $content = DashboardTemplates::replaceTexts($content, $req->input('replacements'));
        $vars = $req->input('variables') !== null ? DashboardTemplates::cleanVariables($req->input('variables')) : $t['variables'];
        $vars = DashboardTemplates::withReplacementVars($vars, $req->input('replacements'), $kind, $content);
        $changed = $content !== $t['content'] || $vars !== $t['variables'];
        $this->db()->run(
            'UPDATE dashboard_templates SET title = :t, description = :d, icon = :i, kind = :k, content = CAST(:c AS jsonb),
                    variables = CAST(:v AS jsonb), version = version + :bump, updated_by = :u WHERE id = :id',
            ['t' => $title, 'd' => $desc, 'i' => $icon, 'k' => $kind, 'c' => self::enc($content), 'v' => self::enc($vars),
             'bump' => $changed ? 1 : 0, 'u' => (int) $u['id'], 'id' => $t['id']]
        );
        Audit::log($req, (int) $u['id'], 'template.update', 'dashboard_template', $t['id'], ['title' => $title, 'new_version' => $changed]);
        Response::json(['ok' => true, 'id' => (int) $t['id'], 'new_version' => $changed]);
    }

    /** POST /api/admin/dashboard-templates/{id}/duplicate */
    public function duplicate(Request $req): void
    {
        $u = $this->requireManager($req);
        $t = $this->editable($u, $req->intParam('id'));
        $row = $this->db()->one(
            "INSERT INTO dashboard_templates (tenant_id, title, description, icon, sort_order, kind, content, variables, created_by, updated_by)
             SELECT tenant_id, left(title || ' (cópia)', 190), description, icon, sort_order, kind, content, variables, :u, :u
               FROM dashboard_templates WHERE id = :id RETURNING id",
            ['u' => (int) $u['id'], 'id' => $t['id']]
        );
        $this->db()->run('UPDATE dashboard_templates SET sort_order = sort_order + 1 WHERE sort_order > :o OR (sort_order = :o AND id = :n)', ['o' => $t['sort_order'], 'n' => $row['id']]);
        Audit::log($req, (int) $u['id'], 'template.duplicate', 'dashboard_template', $row['id'], ['from' => (int) $t['id']]);
        Response::json(['ok' => true, 'id' => (int) $row['id']]);
    }

    /** DELETE /api/admin/dashboard-templates/{id}: dashboards already created are kept. */
    public function delete(Request $req): void
    {
        $u = $this->requireManager($req);
        $t = $this->editable($u, $req->intParam('id'));
        if ($t['builtin_key'] !== null) {
            // built-ins are re-seeded by key, so they are only hidden
            $this->db()->run('UPDATE dashboard_templates SET deleted_at = now() WHERE id = :id', ['id' => $t['id']]);
        } else {
            $this->db()->run('DELETE FROM dashboard_templates WHERE id = :id', ['id' => $t['id']]);
        }
        Audit::log($req, (int) $u['id'], 'template.delete', 'dashboard_template', $t['id'], ['title' => $t['title']]);
        Response::json(['ok' => true]);
    }

    /** POST /api/admin/dashboard-templates-restore: brings back deleted built-in templates. */
    public function restore(Request $req): void
    {
        $u = $this->requireManager($req);
        $n = DashboardTemplates::restoreBuiltins();
        Audit::log($req, (int) $u['id'], 'template.restore_builtins', 'dashboard_template', null, ['restored' => $n]);
        Response::json(['ok' => true, 'restored' => $n]);
    }

    /** PUT /api/admin/dashboard-templates-order {ids: [..]} */
    public function order(Request $req): void
    {
        $u = $this->requireManager($req);
        $ids = $this->intList($req->input('ids', []));
        $this->db()->transaction(function ($db) use ($ids) {
            foreach ($ids as $i => $id) {
                $db->run('UPDATE dashboard_templates SET sort_order = :o WHERE id = :id', ['o' => $i + 1, 'id' => $id]);
            }
        });
        Audit::log($req, (int) $u['id'], 'template.reorder', 'dashboard_template', null, ['ids' => $ids]);
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/dashboards/{id}/save-as-template {template_id?, title, description, icon, variables, replacements}
     * Turns a dashboard into a template (new one, or a new version of template_id). The
     * replacements swap the client's fixed names for {variables}.
     */
    public function fromDashboard(Request $req): void
    {
        $u = $this->requireManager($req);
        $dc = new DashboardController();
        $d = $dc->loadFor($u, $req->intParam('id'));
        [, $content] = DashboardTemplates::detect($dc->exportPayload($d));
        $content = DashboardTemplates::replaceTexts($content, $req->input('replacements'));
        $vars = DashboardTemplates::withReplacementVars(DashboardTemplates::cleanVariables($req->input('variables', [])), $req->input('replacements'), 'opengraph', $content);
        $targetId = (int) $req->input('template_id', 0);
        if ($targetId) {
            $t = $this->editable($u, $targetId);
            [$title, $desc, $icon] = $this->meta($req, $t);
            $this->db()->run(
                "UPDATE dashboard_templates SET title = :t, description = :d, icon = :i, kind = 'opengraph', content = CAST(:c AS jsonb),
                        variables = CAST(:v AS jsonb), version = version + 1, updated_by = :u WHERE id = :id",
                ['t' => $title, 'd' => $desc, 'i' => $icon, 'c' => self::enc($content), 'v' => self::enc($vars), 'u' => (int) $u['id'], 'id' => $t['id']]
            );
            $id = (int) $t['id'];
        } else {
            [$title, $desc, $icon] = $this->meta($req, ['title' => $content['dashboard']['title'], 'description' => $content['dashboard']['description']]);
            $id = (int) $this->db()->scalar(
                "INSERT INTO dashboard_templates (title, description, icon, sort_order, kind, content, variables, created_by, updated_by)
                 VALUES (:t, :d, :i, (SELECT COALESCE(max(sort_order), 0) + 1 FROM dashboard_templates), 'opengraph', CAST(:c AS jsonb), CAST(:v AS jsonb), :u, :u)
                 RETURNING id",
                ['t' => $title, 'd' => $desc, 'i' => $icon, 'c' => self::enc($content), 'v' => self::enc($vars), 'u' => (int) $u['id']]
            );
        }
        Audit::log($req, (int) $u['id'], 'template.from_dashboard', 'dashboard_template', $id, ['dashboard' => (int) $d['id'], 'replaced' => (bool) $targetId]);
        Response::json(['ok' => true, 'id' => $id]);
    }
}
