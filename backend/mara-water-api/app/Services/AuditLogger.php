<?php

namespace App\Services;

use App\Models\Audit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

/**
 * Round 7: who/what/when for sales, debts, payments, stock, wages.
 */
class AuditLogger
{
    public static function log(string $action, string $entity, ?string $entityId = null, array $diff = [], array $meta = []): void
    {
        try {
            Audit::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'entity' => $entity,
                'entity_id' => $entityId,
                'diff_json' => $diff ?: null,
                'meta_json' => array_merge($meta, [
                    'source' => 'round7_audit',
                ]),
                'ip' => Request::ip(),
                'user_agent' => substr((string) Request::userAgent(), 0, 500),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('AuditLogger failed', ['error' => $e->getMessage()]);
        }
    }
}
