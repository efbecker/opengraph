<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Branding\Branding;
use OpenGraph\Branding\ImageInspector;
use OpenGraph\Core\Audit;
use OpenGraph\Core\Env;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;

/**
 * Branding & visual identity (Super Admin): company name, tagline, accent
 * colours and logo / favicon / login banner images stored in PostgreSQL.
 */
final class BrandingController extends Controller
{
    // ------------------------------------------------------------- public image

    /**
     * GET /branding/{kind} — public (the login page needs it), no session.
     * Called from index.php before the session starts.
     */
    public static function serve(string $kind): never
    {
        if (!isset(Branding::KINDS[$kind]) || !Env::isInstalled()) {
            self::notFound();
        }
        try {
            $meta = \OpenGraph\Core\Database::get()->one(
                'SELECT mime, sha256, data FROM branding_assets WHERE kind = :k',
                ['k' => $kind]
            );
        } catch (\Throwable $e) {
            error_log('[opengraph] branding serve: ' . $e->getMessage());
            self::notFound();
        }
        if (!$meta) {
            self::notFound();
        }
        // pdo_pgsql returns bytea as a stream.
        $bytes = is_resource($meta['data']) ? (string) stream_get_contents($meta['data']) : (string) $meta['data'];
        $etag = '"' . $meta['sha256'] . '"';

        header_remove('Set-Cookie');
        header('Content-Type: ' . $meta['mime']);
        header('X-Content-Type-Options: nosniff');
        // Even if an SVG is opened directly, nothing in it can run.
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        header('X-Frame-Options: DENY');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Content-Disposition: inline; filename="' . $kind . '.' . ImageInspector::extension($meta['mime']) . '"');
        header('ETag: ' . $etag);
        $v = (string) ($_GET['v'] ?? '');
        $versioned = $v !== '' && str_starts_with((string) $meta['sha256'], $v);
        header('Cache-Control: ' . ($versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=300'));

        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    private static function notFound(): never
    {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Not found';
        exit;
    }

    // ---------------------------------------------------------------- admin API

    public function show(Request $req): void
    {
        Auth::requireRole($req, 'super_admin');
        Response::json($this->state());
    }

    public function saveSettings(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $name = $this->str($req, 'company_name', 80, true, 'Nome da empresa');
        $tagline = $this->str($req, 'tagline', 160, false);
        $colors = [];
        foreach (['accent_color' => 'Cor primária', 'accent_color_2' => 'Cor secundária'] as $k => $label) {
            $raw = trim((string) $req->input($k, ''));
            $c = Branding::color($raw);
            if ($raw !== '' && $c === null) {
                throw new HttpException(422, "$label inválida (use #RRGGBB).", ['field' => $k]);
            }
            $colors[$k] = $c;
        }
        $this->db()->run(
            'UPDATE branding_settings SET company_name = :n, tagline = :t, accent_color = :c1, accent_color_2 = :c2,
                    show_name_with_logo = :s, updated_by = :u, updated_at = now() WHERE id = 1',
            [
                'n' => $name, 't' => $tagline, 'c1' => $colors['accent_color'], 'c2' => $colors['accent_color_2'],
                's' => $this->bool($req, 'show_name_with_logo', true), 'u' => (int) $u['id'],
            ]
        );
        Audit::log($req, (int) $u['id'], 'branding.update', 'branding', 1, ['company_name' => $name] + $colors);
        Branding::reset();
        Response::json(['ok' => true] + $this->state());
    }

    public function upload(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $kind = $req->param('kind');
        $rule = Branding::KINDS[$kind] ?? throw new HttpException(404, 'Tipo de imagem desconhecido.');
        $max = $rule['max'];

        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? null)) {
            throw new HttpException(422, 'Selecione um arquivo.');
        }
        $err = (int) $f['error'];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || ($err === UPLOAD_ERR_OK && (int) $f['size'] > $max)) {
            throw new HttpException(413, sprintf('Arquivo muito grande: o limite para %s é %s.', mb_strtolower($rule['label']), self::fmtSize($max)));
        }
        if ($err === UPLOAD_ERR_NO_FILE) {
            throw new HttpException(422, 'Selecione um arquivo.');
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new HttpException(400, 'Falha no envio do arquivo (código ' . $err . ').');
        }
        $data = (string) file_get_contents((string) $f['tmp_name'], false, null, 0, $max + 1);
        if (strlen($data) > $max) {
            throw new HttpException(413, 'Arquivo muito grande: o limite é ' . self::fmtSize($max) . '.');
        }
        $img = ImageInspector::inspect($data, $rule['mimes']);
        if (strlen($img['data']) > $max) {
            throw new HttpException(413, 'Arquivo muito grande: o limite é ' . self::fmtSize($max) . '.');
        }
        if ($kind === 'favicon' && $img['width'] && $img['height'] && $img['mime'] !== 'image/svg+xml'
            && ($img['width'] > 1024 || $img['height'] > 1024)) {
            throw new HttpException(422, 'Favicon muito grande: use até 512×512 px.');
        }

        $filename = self::cleanFilename((string) ($f['name'] ?? ''), $kind, $img['mime']);
        $sha = hash('sha256', $img['data']);
        $pdo = $this->db()->pdo();
        $st = $pdo->prepare(
            'INSERT INTO branding_assets (kind, filename, mime, size_bytes, width, height, sha256, data, uploaded_by, uploaded_at)
             VALUES (:k, :f, :m, :s, :w, :h, :sha, :d, :u, now())
             ON CONFLICT (kind) DO UPDATE SET filename = EXCLUDED.filename, mime = EXCLUDED.mime,
                size_bytes = EXCLUDED.size_bytes, width = EXCLUDED.width, height = EXCLUDED.height,
                sha256 = EXCLUDED.sha256, data = EXCLUDED.data, uploaded_by = EXCLUDED.uploaded_by, uploaded_at = now()'
        );
        $st->bindValue(':k', $kind);
        $st->bindValue(':f', $filename);
        $st->bindValue(':m', $img['mime']);
        $st->bindValue(':s', strlen($img['data']), \PDO::PARAM_INT);
        $st->bindValue(':w', $img['width'], $img['width'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
        $st->bindValue(':h', $img['height'], $img['height'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
        $st->bindValue(':sha', $sha);
        $st->bindValue(':d', $img['data'], \PDO::PARAM_LOB);
        $st->bindValue(':u', (int) $u['id'], \PDO::PARAM_INT);
        $st->execute();

        Audit::log($req, (int) $u['id'], 'branding.upload', 'branding', $kind, [
            'filename' => $filename, 'mime' => $img['mime'], 'size' => strlen($img['data']),
        ]);
        Branding::reset();
        Response::json(['ok' => true] + $this->state());
    }

    public function remove(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin');
        Session::verifyCsrf($req);
        $kind = $req->param('kind');
        if (!isset(Branding::KINDS[$kind])) {
            throw new HttpException(404, 'Tipo de imagem desconhecido.');
        }
        $this->db()->run('DELETE FROM branding_assets WHERE kind = :k', ['k' => $kind]);
        Audit::log($req, (int) $u['id'], 'branding.remove', 'branding', $kind);
        Branding::reset();
        Response::json(['ok' => true] + $this->state());
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string,mixed> */
    private function state(): array
    {
        Branding::reset();
        $b = Branding::get();
        $rows = $this->db()->all(
            'SELECT a.kind, a.filename, a.mime, a.size_bytes, a.width, a.height, a.sha256, a.uploaded_at, u.name AS uploaded_by
               FROM branding_assets a LEFT JOIN users u ON u.id = a.uploaded_by'
        );
        $assets = [];
        foreach ($rows as $r) {
            $assets[$r['kind']] = [
                'filename' => $r['filename'], 'mime' => $r['mime'], 'size' => (int) $r['size_bytes'],
                'width' => $r['width'] !== null ? (int) $r['width'] : null,
                'height' => $r['height'] !== null ? (int) $r['height'] : null,
                'uploaded_at' => $r['uploaded_at'], 'uploaded_by' => $r['uploaded_by'],
                'url' => '/branding/' . $r['kind'] . '?v=' . substr((string) $r['sha256'], 0, 16),
            ];
        }
        $kinds = [];
        foreach (Branding::KINDS as $k => $rule) {
            $kinds[$k] = [
                'label' => $rule['label'], 'max' => $rule['max'], 'mimes' => $rule['mimes'],
                'formats' => ImageInspector::labels($rule['mimes']),
            ];
        }
        return [
            'settings' => [
                'company_name' => $b['company_name'], 'tagline' => $b['tagline'],
                'accent_color' => $b['accent_color'], 'accent_color_2' => $b['accent_color_2'],
                'show_name_with_logo' => $b['show_name_with_logo'],
            ],
            'defaults' => ['accent_color' => '#4fd1c5', 'accent_color_2' => '#38bdf8'],
            'assets' => $assets,
            'kinds' => $kinds,
        ];
    }

    private static function cleanFilename(string $name, string $kind, string $mime): string
    {
        $base = pathinfo(basename(str_replace('\\', '/', $name)), PATHINFO_FILENAME);
        $base = preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $base) ?? '';
        $base = trim(mb_substr($base, 0, 120), ' .');
        return ($base !== '' ? $base : $kind) . '.' . ImageInspector::extension($mime);
    }

    private static function fmtSize(int $bytes): string
    {
        return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 1, ',', ''), '0'), ',') . ' MB' : (int) ($bytes / 1024) . ' KB';
    }
}
