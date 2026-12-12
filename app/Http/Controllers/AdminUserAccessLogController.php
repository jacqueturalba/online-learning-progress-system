<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminUserAccessLogController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'role' => ['nullable', Rule::in(['student', 'member', 'admin', 'super_admin'])],
            'event' => ['nullable', Rule::in(['login', 'logout', 'failed_login', 'session_expired'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
        ]);

        $query = DB::table('user_access_logs');
        if ($request->user()->role !== 'super_admin') {
            $query->where(function (Builder $scope): void {
                $scope->whereIn('user_role', ['student', 'member', 'admin'])
                    ->orWhere(function (Builder $failed): void {
                        $failed->where('event_type', 'failed_login')->whereExists(function ($knownAccount): void {
                            $knownAccount->selectRaw('1')->from('users')->where('users.role', '<>', 'super_admin')
                                ->where(function ($identity): void {
                                    $identity->whereRaw('LOWER(users.email) = LOWER(user_access_logs.attempted_identifier)')
                                        ->orWhereRaw('LOWER(users.serial_no) = LOWER(user_access_logs.attempted_identifier)');
                                });
                        });
                    });
            });
        }

        if ($search = trim($filters['search'] ?? '')) {
            $query->where(function (Builder $matching) use ($search): void {
                $matching->where('user_name', 'like', '%'.$search.'%')
                    ->orWhere('user_email', 'like', '%'.$search.'%')
                    ->orWhere('user_serial_no', 'like', '%'.$search.'%')
                    ->orWhere('attempted_identifier', 'like', '%'.$search.'%');
                if (ctype_digit($search)) $matching->orWhere('user_id', (int) $search);
            });
        }
        if (isset($filters['role'])) $query->where('user_role', $filters['role']);
        if (isset($filters['event'])) $query->where('event_type', $filters['event']);
        if (isset($filters['date_from'])) $query->where('occurred_at', '>=', $filters['date_from'].' 00:00:00');
        if (isset($filters['date_to'])) $query->where('occurred_at', '<=', $filters['date_to'].' 23:59:59.999999');

        $perPage = (int) ($filters['per_page'] ?? 25);
        $rows = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
        $data = array_map(function ($row): object {
            $row->occurred_at = \Illuminate\Support\Carbon::parse($row->occurred_at, config('app.timezone'))->toIso8601String();
            return $row;
        }, $rows->items());

        return response()->json([
            'data' => $data,
            'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()],
            'timezone' => config('app.timezone'),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }
}
