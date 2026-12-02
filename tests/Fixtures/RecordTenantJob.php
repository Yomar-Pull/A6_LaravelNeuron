<?php

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Anota en qué empresa y en qué base corrió. */
class RecordTenantJob implements ShouldQueue
{
    use Queueable;

    /** @var array{?string, string}|null */
    public static ?array $ranIn = null;

    public function handle(): void
    {
        self::$ranIn = [tenant('id'), DB::connection()->getDatabaseName()];
    }
}
