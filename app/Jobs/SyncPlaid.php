<?php

namespace App\Jobs;

use App\Services\PlaidService;
use App\Support\Audit;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncPlaid implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 150;

    public int $tries = 1;

    public int $uniqueFor = 180;

    public function handle(PlaidService $plaid): void
    {
        $lock = Cache::lock('plaid-sync:'.config('services.plaid.environment'), 170);
        if (! $lock->get()) {
            return;
        }
        try {
            $previousError = $this->connection()->value('error_code');
            try {
                $plaid->sync();
            } catch (\Throwable $error) {
                $code = get_class($error) === \RuntimeException::class && preg_match('/^[A-Z_]{1,80}$/D', $error->getMessage()) ? $error->getMessage() : 'SYNC_FAILED';
                Log::warning('Plaid sync failed', ['code' => $code, 'exception' => $error::class]);
                $this->markFailed($code, $error::class);

                return;
            }
            if ($previousError !== null && $this->connection()->value('error_code') === null) {
                Audit::record('bank.sync_recovered', $previousError);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $this->markFailed('SYNC_TIMEOUT');
    }

    /**
     * Store the failure on the connection, and add it to the activity log when the error code changes.
     *
     * The sync runs hourly, so logging only the change keeps one entry per outage instead of one per hour.
     */
    private function markFailed(string $code, ?string $exception = null): void
    {
        $connection = $this->connection()->first(['id', 'error_code']);
        if (! $connection) {
            return;
        }
        if ($connection->error_code !== $code) {
            Audit::record('bank.sync_failed', $code, array_filter(['exception' => $exception]));
        }
        DB::table('plaid_connections')->where('id', $connection->id)->update(['error_code' => $code, 'status' => $code === 'ITEM_LOGIN_REQUIRED' ? 'needs_login' : 'error', 'updated_at' => now()]);
    }

    private function connection(): Builder
    {
        return DB::table('plaid_connections')->where('environment', config('services.plaid.environment'))->whereNotNull('access_token');
    }
}
