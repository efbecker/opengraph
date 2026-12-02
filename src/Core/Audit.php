<?php
declare(strict_types=1);

namespace OpenGraph\Core;

final class Audit
{
    /** @param array<string,mixed> $details */
    public static function log(
        Request $req,
        ?int $userId,
        string $action,
        ?string $entity = null,
        int|string|null $entityId = null,
        array $details = [],
        ?int $tenantId = null,
    ): void {
        try {
            Database::get()->run(
                'INSERT INTO audit_logs (user_id, tenant_id, action, entity, entity_id, details, ip, user_agent)
                 VALUES (:u, :t, :a, :e, :eid, CAST(:d AS jsonb), :ip, :ua)',
                [
                    'u' => $userId, 't' => $tenantId, 'a' => $action, 'e' => $entity,
                    'eid' => $entityId === null ? null : (string) $entityId,
                    'd' => json_encode($details, JSON_UNESCAPED_UNICODE),
                    'ip' => $req->ip(), 'ua' => $req->userAgent(),
                ]
            );
        } catch (\Throwable $e) {
            error_log('[opengraph] audit failure: ' . $e->getMessage());
        }
    }
}
