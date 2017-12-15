<?php

namespace App\Services;

use App\Models\ActivityLog;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ActivityLogService
{
    /**
     * Record an activity log safely without interrupting main business logic.
     */
    public static function log(
        Request $request,
        string $module,
        string $action,
        string $description,
        array $properties = []
    ): ?ActivityLog {
        try {
            $user = $request->user();
            if (!$user) return null;

            $tenantId = $user->role === 'superadmin' 
                ? ($user->tenant_id ?? 1) 
                : ($user->admin_id ?? $user->id);

            $log = ActivityLog::create([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'module' => $module,
                'action' => $action,
                'description' => $description,
                'properties' => !empty($properties) ? $properties : null,
                'ip_address' => $request->ip(),
                'user_agent' => substr($request->userAgent() ?? '', 0, 255),
            ]);

            // Auto-prune logs older than 30 days for this tenant asynchronously/lightly
            self::pruneOldLogs($tenantId, 30);

            return $log;
        } catch (\Throwable $e) {
            // Passive logger: Never fail the main request if logging encounters an issue
            return null;
        }
    }

    /**
     * Delete logs older than $days (Default 30 days / 1 month).
     */
    public static function pruneOldLogs(int $tenantId, int $days = 30): void
    {
        try {
            $cutoffDate = Carbon::now()->subDays($days);
            ActivityLog::where('tenant_id', $tenantId)
                ->where('created_at', '<', $cutoffDate)
                ->delete();
        } catch (\Throwable $e) {
            // Ignore pruning errors
        }
    }
}
