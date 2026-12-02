<?php
declare(strict_types=1);

namespace OpenGraph\Dashboard;

use OpenGraph\Core\HttpException;

/**
 * Built-in dashboards, stored as Grafana JSON in resources/dashboard-templates/
 * (they also import into Grafana itself) and instantiated per tenant through
 * GrafanaImporter, with their variables (host group, host…) asked at creation.
 */
final class DashboardTemplates
{
    private const DIR = OG_ROOT . '/resources/dashboard-templates';

    /** id => [file, icon] */
    private const LIST = [
        'noc-netflow' => ['noc-netflow.json', '📶'],
        'fortinet-kpi' => ['fortinet-kpi.json', '🛡'],
        'alertas' => ['alertas.json', '🚨'],
    ];

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        $out = [];
        foreach (self::LIST as $id => [$file, $icon]) {
            $g = self::load($id);
            $out[] = [
                'id' => $id,
                'icon' => $icon,
                'title' => (string) ($g['title'] ?? $id),
                'description' => (string) ($g['description'] ?? ''),
                'variables' => GrafanaImporter::variables($g),
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function load(string $id): array
    {
        if (!isset(self::LIST[$id])) {
            throw new HttpException(404, 'Modelo de dashboard não encontrado.');
        }
        $g = json_decode((string) file_get_contents(self::DIR . '/' . self::LIST[$id][0]), true);
        if (!is_array($g)) {
            throw new HttpException(500, "Modelo $id corrompido.");
        }
        return $g;
    }
}
