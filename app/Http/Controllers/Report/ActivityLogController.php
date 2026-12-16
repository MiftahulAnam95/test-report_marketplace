<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $action = (string) $request->query('action', '');
        $actions = ActivityLog::query()->select('action')->distinct()->orderBy('action')->pluck('action')->all();
        if (! in_array($action, $actions, true)) {
            $action = '';
        }
        $logs = ActivityLog::query()
            ->when($action !== '', fn ($q) => $q->where('action', $action))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(30)->withQueryString();

        return view('reports.activity', [
            'logs' => $logs,
            'action' => $action,
            'actions' => $actions,
        ]);
    }
}
