<?php

namespace Tests\Feature\Tenancy;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\Fixtures\RecordTenantJob;
use Tests\TestCase;

/**
 * Cada empresa tiene su propia base (stancl/tenancy) y nada de una se ve en otra.
 */
class TenancyTest extends TestCase
{
    use InteractsWithTenants;

    private bool $usesRedis = false;

    protected function tearDown(): void
    {
        if ($this->usesRedis) {
            Redis::connection('default')->flushdb();
        }
        parent::tearDown();
    }

    public function test_creating_a_tenant_creates_its_database_ready_to_log_in(): void
    {
        $tenant = $this->createTenant('yomar');

        $this->assertTrue($tenant->database()->manager()->databaseExists('test_tenant_yomar'));
        $tenant->run(function () {
            foreach (['users', 'conversaciones', 'planes_ejecucion', 'mensajes_agente', 'memorias', 'oauth_access_tokens'] as $table) {
                $this->assertTrue(Schema::hasTable($table), "Falta la tabla {$table}");
            }
            // El cliente con el que Passport emite los tokens del login.
            $this->assertSame(1, DB::table('oauth_clients')->count());
        });
    }

    public function test_seeding_a_tenant_again_does_not_duplicate_its_passport_client_nor_touch_other_tenants(): void
    {
        $tenant = $this->createTenant('yomar');

        Artisan::call('tenants:seed', ['--tenants' => ['yomar']]);

        $this->assertSame(1, $tenant->run(fn () => DB::table('oauth_clients')->count()));
        $this->assertSame(['yomar'], Tenant::query()->pluck('id')->all());
    }

    public function test_deleting_a_tenant_deletes_its_database(): void
    {
        $tenant = $this->createTenant('yomar');
        $manager = $tenant->database()->manager();

        $tenant->delete();

        $this->assertFalse($manager->databaseExists('test_tenant_yomar'));
    }

    public function test_the_central_database_has_no_client_data(): void
    {
        $this->assertTrue(Schema::hasTable('tenants'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('conversaciones'));
    }

    /** PostgreSQL no crea índice para una clave foránea: sin él, borrar la fila referida recorre la tabla. */
    public function test_every_foreign_key_has_an_index(): void
    {
        $this->assertSame([], self::foreignKeysWithoutIndex(), 'La base central');
        $this->createTenant('yomar')->run(fn () => $this->assertSame([], self::foreignKeysWithoutIndex(), 'La base de una empresa'));
    }

    public function test_each_tenant_only_sees_its_own_data(): void
    {
        $yomar = $this->createTenant('yomar');
        $otro = $this->createTenant('otro');

        $yomar->run(fn () => Conversation::factory()->count(2)->create());
        $otro->run(fn () => Conversation::factory()->create());

        $this->assertSame([2, 2], $yomar->run(fn () => [User::count(), Conversation::count()]));
        $this->assertSame([1, 1], $otro->run(fn () => [User::count(), Conversation::count()]));
    }

    public function test_the_cache_is_separated_by_tenant(): void
    {
        $this->useIsolatedRedis();
        $yomar = $this->createTenant('yomar');
        $otro = $this->createTenant('otro');

        $yomar->run(fn () => Cache::put('clave', 'valor de yomar', 60));

        $this->assertNull($otro->run(fn () => Cache::get('clave')));
        $this->assertSame('valor de yomar', $yomar->run(fn () => Cache::get('clave')));
    }

    public function test_a_queued_job_runs_inside_the_tenant_that_dispatched_it(): void
    {
        $this->useIsolatedRedis();
        RecordTenantJob::$ranIn = null;
        $yomar = $this->createTenant('yomar');

        // Sin función flecha: dispatch() encola al destruirse el PendingDispatch, y la flecha lo devolvería
        // para encolarse fuera de la empresa.
        $yomar->run(function () {
            RecordTenantJob::dispatch()->onConnection('redis');
        });

        // El worker arranca fuera de toda empresa, como en producción.
        $this->assertNull(tenant());
        Artisan::call('queue:work', ['connection' => 'redis', '--once' => true]);

        $this->assertSame(['yomar', 'test_tenant_yomar'], RecordTenantJob::$ranIn);
        $this->assertNull(tenant());
    }

    public function test_the_daily_purge_cleans_the_expired_tokens_of_every_tenant(): void
    {
        $tenants = [$this->createTenant('yomar'), $this->createTenant('otro')];
        foreach ($tenants as $tenant) {
            $tenant->run(function () {
                $this->insertToken('revocado', revoked: true, expiresAt: now()->addDay());
                $this->insertToken('caducado', revoked: false, expiresAt: now()->subDays(2));
                $this->insertToken('recien-caducado', revoked: false, expiresAt: now()->subHour());
                $this->insertToken('activo', revoked: false, expiresAt: now()->addDay());
            });
        }

        Artisan::call($this->scheduled('passport:purge'));

        foreach ($tenants as $tenant) {
            $left = $tenant->run(fn () => DB::table('oauth_access_tokens')->orderBy('id')->pluck('id')->map(fn (string $id) => trim($id))->all());
            $this->assertSame(['activo', 'recien-caducado'], $left);
        }
    }

    /** Los jobs fallidos se guardan en la base central, la misma semana que Horizon los muestra. */
    public function test_the_daily_cleanup_deletes_the_failed_jobs_older_than_a_week(): void
    {
        foreach (['viejo' => now()->subDays(8), 'reciente' => now()->subDays(6)] as $uuid => $failedAt) {
            DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Error', 'failed_at' => $failedAt]);
        }

        Artisan::call($this->scheduled('queue:prune-failed'));

        $this->assertSame(['reciente'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    /** El comando tal como está programado en routes/console.php. */
    private function scheduled(string $command): string
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event) => str_contains((string) $event->command, $command));

        return Str::after($event->command, "'artisan' ");
    }

    private function insertToken(string $id, bool $revoked, \DateTimeInterface $expiresAt): void
    {
        DB::table('oauth_access_tokens')->insert([
            'id' => $id, 'client_id' => DB::table('oauth_clients')->value('id'), 'revoked' => $revoked, 'scopes' => '[]',
            'created_at' => now(), 'updated_at' => now(), 'expires_at' => $expiresAt,
        ]);
    }

    /** Redis de verdad, en su propia base y con prefijo al azar: no toca la cola ni la caché de la app. */
    private function useIsolatedRedis(): void
    {
        config([
            'cache.default' => 'redis',
            'database.redis.default.database' => 9,
            'database.redis.cache.database' => 9,
            'database.redis.options.prefix' => 'a6-prueba-'.Str::lower(Str::random(8)).':',
        ]);
        app('redis')->purge('default');
        app('redis')->purge('cache');
        $this->usesRedis = true;
    }

    /** @return list<string> `tabla.columna` de cada clave foránea sin un índice que empiece por ella */
    private static function foreignKeysWithoutIndex(): array
    {
        $missing = [];
        foreach (array_column(Schema::getTables(), 'name') as $table) {
            $leading = array_map(fn (array $index) => $index['columns'][0], Schema::getIndexes($table));
            foreach (Schema::getForeignKeys($table) as $key) {
                if (! in_array($key['columns'][0], $leading, true)) {
                    $missing[] = "{$table}.{$key['columns'][0]}";
                }
            }
        }

        return $missing;
    }
}
