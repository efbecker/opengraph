<?php
declare(strict_types=1);

namespace OpenGraph\Branding;

use OpenGraph\Core\Database;
use OpenGraph\Core\Env;

/**
 * Company identity used by every page: name, tagline, accent colours and the
 * logo / favicon / login banner images (stored in PostgreSQL, served by
 * BrandingController::serve under /branding/{kind}).
 *
 * Reads are cached per request and never throw: before installation, or before
 * the branding migration runs, the defaults are returned.
 */
final class Branding
{
    public const DEFAULT_NAME = 'OpenGraph';
    public const DEFAULT_TAGLINE = 'Dashboards NOC alimentados pelo Zabbix';

    /** Upload rules per image kind: allowed MIME types and max size in bytes. */
    public const KINDS = [
        'logo' => [
            'label' => 'Logo',
            'mimes' => ['image/png', 'image/svg+xml', 'image/jpeg', 'image/webp'],
            'max'   => 2 * 1024 * 1024,
        ],
        'favicon' => [
            'label' => 'Favicon',
            'mimes' => ['image/x-icon', 'image/png', 'image/svg+xml'],
            'max'   => 512 * 1024,
        ],
        'login_banner' => [
            'label' => 'Banner de login',
            'mimes' => ['image/png', 'image/svg+xml', 'image/webp', 'image/jpeg'],
            'max'   => 5 * 1024 * 1024,
        ],
    ];

    private static ?array $cache = null;

    /**
     * @return array{company_name:string,tagline:string,accent_color:?string,accent_color_2:?string,
     *               show_name_with_logo:bool,assets:array<string,array<string,mixed>>}
     */
    public static function get(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $b = self::defaults();
        if (Env::isInstalled()) {
            try {
                $db = Database::get();
                $row = $db->one('SELECT company_name, tagline, accent_color, accent_color_2, show_name_with_logo FROM branding_settings WHERE id = 1');
                if ($row) {
                    $b['company_name'] = trim((string) $row['company_name']) !== '' ? (string) $row['company_name'] : self::DEFAULT_NAME;
                    $b['tagline'] = (string) $row['tagline'];
                    $b['accent_color'] = $row['accent_color'] ?: null;
                    $b['accent_color_2'] = $row['accent_color_2'] ?: null;
                    $b['show_name_with_logo'] = (bool) $row['show_name_with_logo'];
                }
                foreach ($db->all('SELECT kind, mime, sha256 FROM branding_assets') as $a) {
                    $b['assets'][$a['kind']] = [
                        'mime' => $a['mime'],
                        'url'  => '/branding/' . $a['kind'] . '?v=' . substr((string) $a['sha256'], 0, 16),
                    ];
                }
            } catch (\Throwable $e) {
                // Table missing (migration pending) or DB down: fall back to defaults.
                error_log('[opengraph] branding unavailable: ' . $e->getMessage());
                $b = self::defaults();
            }
        }
        return self::$cache = $b;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'company_name' => self::DEFAULT_NAME,
            'tagline' => self::DEFAULT_TAGLINE,
            'accent_color' => null,
            'accent_color_2' => null,
            'show_name_with_logo' => true,
            'assets' => [],
        ];
    }

    public static function name(): string
    {
        return self::get()['company_name'];
    }

    public static function assetUrl(string $kind): ?string
    {
        return self::get()['assets'][$kind]['url'] ?? null;
    }

    public static function logoUrl(): string
    {
        return self::assetUrl('logo') ?? \OpenGraph\Core\asset('img/logo.svg');
    }

    public static function hasCustomLogo(): bool
    {
        return self::assetUrl('logo') !== null;
    }

    /** Favicon: uploaded favicon, else uploaded logo, else the built-in one. */
    public static function favicon(): array
    {
        $a = self::get()['assets'];
        foreach (['favicon', 'logo'] as $k) {
            if (isset($a[$k])) {
                return ['url' => $a[$k]['url'], 'type' => $a[$k]['mime']];
            }
        }
        return ['url' => \OpenGraph\Core\asset('img/logo.svg'), 'type' => 'image/svg+xml'];
    }

    /**
     * Inline CSS overriding theme variables. Only emits validated #rrggbb values
     * and our own /branding URLs, so it is safe to print inside <style>.
     */
    public static function css(): string
    {
        $b = self::get();
        $vars = [];
        $c1 = self::color($b['accent_color']);
        $c2 = self::color($b['accent_color_2']) ?? $c1;
        if ($c1 !== null) {
            $vars[] = "--accent:$c1";
            $vars[] = '--accent-ink:' . self::inkFor($c1);
        }
        if ($c2 !== null) {
            $vars[] = "--accent-2:$c2";
        }
        $css = $vars ? ':root{' . implode(';', $vars) . '}' : '';
        $banner = self::assetUrl('login_banner');
        if ($banner !== null && preg_match('#^/branding/login_banner\?v=[0-9a-f]+$#', $banner)) {
            $css .= "body.auth-page{background:linear-gradient(rgba(7,12,24,.55),rgba(7,12,24,.75)),url('$banner') center/cover no-repeat fixed,var(--bg)}";
        }
        return $css;
    }

    public static function color(mixed $v): ?string
    {
        $v = strtolower(trim((string) $v));
        return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : null;
    }

    /** Dark or light text for buttons painted with the accent colour (WCAG relative luminance). */
    public static function inkFor(string $hex): string
    {
        $lin = static function (int $c): float {
            $s = $c / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };
        $r = $lin((int) hexdec(substr($hex, 1, 2)));
        $g = $lin((int) hexdec(substr($hex, 3, 2)));
        $b = $lin((int) hexdec(substr($hex, 5, 2)));
        $l = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        return $l > 0.179 ? '#04141a' : '#ffffff';
    }
}
