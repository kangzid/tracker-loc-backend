<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityLogService;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    private function getTenantId(Request $request)
    {
        $user = $request->user();
        return $user->role === 'superadmin' ? ($user->tenant_id ?? 1) : ($user->admin_id ?? $user->id);
    }

    /**
     * Get recent logs (for dashboard widget, default 5 items).
     */
    public function recent(Request $request)
    {
        $tenantId = $this->getTenantId($request);
        $limit = (int) $request->get('limit', 5);

        $logs = ActivityLog::with(['user:id,name,email,photo_path,role'])
            ->where('tenant_id', $tenantId)
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $logs
        ]);
    }

    /**
     * Get full paginated activity logs with filters.
     */
    public function index(Request $request)
    {
        $tenantId = $this->getTenantId($request);
        $perPage = (int) $request->get('per_page', 15);

        $query = ActivityLog::with(['user:id,name,email,photo_path,role'])
            ->where('tenant_id', $tenantId)
            ->orderBy('id', 'desc');

        if ($request->filled('module') && $request->module !== 'all') {
            $query->where('module', $request->module);
        }

        if ($request->filled('action') && $request->action !== 'all') {
            $query->where('action', $request->action);
        }

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('description', 'like', "%{$s}%")
                    ->orWhere('ip_address', 'like', "%{$s}%")
                    ->orWhereHas('user', function ($uq) use ($s) {
                        $uq->where('name', 'like', "%{$s}%")
                            ->orWhere('email', 'like', "%{$s}%");
                    });
            });
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        return response()->json($query->paginate($perPage));
    }
}
