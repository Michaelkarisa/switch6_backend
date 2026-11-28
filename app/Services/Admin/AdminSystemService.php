<?php

namespace App\Services\Admin;

use App\Services\AuditLogService;
use App\Services\HealthService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** System operations for super admins: health, cache and the failed-jobs queue. */
class AdminSystemService
{
    public function __construct(private HealthService $health, private AuditLogService $audit) {}

    public function health(): array
    {
        $cacheOk = false;
        try {
            $k = 'hping:' . time();
            Cache::put($k, true, 5);
            $cacheOk = Cache::get($k) === true;
            Cache::forget($k);
        } catch (\Throwable) {
        }

        return [
            'app'      => $this->health->health(),
            'database' => $this->health->databaseStatus(),
            'cache'    => ['status' => $cacheOk ? 'connected' : 'error', 'driver' => config('cache.default')],
            'queue'    => [
                'driver'       => config('queue.default'),
                'pending'      => DB::table('jobs')->count(),
                'failed'       => DB::table('failed_jobs')->count(),
                'after_commit' => config('queue.connections.' . config('queue.default') . '.after_commit'),
            ],
        ];
    }

    public function clearCache(Request $request): void
    {
        Cache::flush();
        $this->audit->log('admin_cache_cleared', 'system', 'Admin cleared cache', [], null, $request);
    }

    public function clearCacheKey(string $key): void
    {
        Cache::forget($key);
    }

    public function failedJobs(int $perPage): LengthAwarePaginator
    {
        return DB::table('failed_jobs')->orderByDesc('failed_at')->paginate($perPage);
    }

    /** @return bool false when the job doesn't exist */
    public function retryJob(int $id, Request $request): bool
    {
        if (! DB::table('failed_jobs')->where('id', $id)->exists()) {
            return false;
        }

        Artisan::call('queue:retry', ['id' => [$id]]);
        $this->audit->log('admin_job_retried', 'system', 'Admin retried failed job', ['job_id' => $id], null, $request);

        return true;
    }

    public function deleteJob(int $id, Request $request): void
    {
        Artisan::call('queue:forget', ['id' => $id]);
        $this->audit->log('admin_job_deleted', 'system', 'Admin deleted failed job', ['job_id' => $id], null, $request);
    }

    public function flushFailedJobs(Request $request): int
    {
        $count = DB::table('failed_jobs')->count();
        Artisan::call('queue:flush');
        $this->audit->log('admin_jobs_flushed', 'system', 'Admin flushed failed jobs', ['count' => $count], null, $request);

        return $count;
    }
}
