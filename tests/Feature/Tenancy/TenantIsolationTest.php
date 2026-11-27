<?php

namespace Tests\Feature\Tenancy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\MissingTenantContext;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Las capas que no dependen de que cada controlador recuerde filtrar: el modelo filtra por el tenant
 * del contexto (y falla si no lo hay) y la base rechaza datos que crucen tenants.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reading_tenant_data_without_a_tenant_context_fails_instead_of_returning_everything(): void
    {
        $tenant = Tenant::factory()->create();
        Conversation::factory()->for($tenant)->for(User::factory()->for($tenant))->create();

        $this->expectException(MissingTenantContext::class);

        Conversation::query()->get();
    }

    public function test_queries_only_see_the_tenant_of_the_context(): void
    {
        $yomar = Tenant::factory()->create();
        $otro = Tenant::factory()->create();
        $mine = Conversation::factory()->for($yomar)->for(User::factory()->for($yomar))->create();
        Conversation::factory()->for($otro)->for(User::factory()->for($otro))->create();

        app(TenantContext::class)->set($yomar);

        $this->assertSame([$mine->id], Conversation::query()->pluck('id')->all());
    }

    public function test_new_records_take_the_tenant_of_the_context(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->create();
        app(TenantContext::class)->set($tenant);

        $conversation = new Conversation(['titulo' => 'x']);
        $conversation->user()->associate($user)->save();

        $this->assertSame($tenant->id, $conversation->tenant_id);
    }

    public function test_a_record_cannot_be_written_into_another_tenant_than_the_context(): void
    {
        $yomar = Tenant::factory()->create();
        $otro = Tenant::factory()->create();
        $user = User::factory()->for($otro)->create();
        app(TenantContext::class)->set($yomar);

        $this->expectException(\LogicException::class);

        Conversation::factory()->for($otro)->for($user)->create();
    }

    public function test_the_database_rejects_a_conversation_of_a_user_of_another_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        // Un usuario de otro tenant: la clave compuesta (tenant_id, user_id) → users no lo admite aquí.
        $outsider = User::factory()->create();

        $this->expectException(QueryException::class);

        Conversation::factory()->for($tenant)->for($outsider)->create();
    }

    public function test_a_tenant_with_data_cannot_be_deleted(): void
    {
        $tenant = Tenant::factory()->create();
        User::factory()->for($tenant)->create();

        $this->expectException(QueryException::class);

        $tenant->delete();
    }

    public function test_every_model_with_a_tenant_id_filters_by_tenant(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            // users tiene tenant_id pero no se filtra: el login busca al usuario antes de conocer su tenant.
            if (! is_subclass_of($class, Model::class) || $class === User::class) {
                continue;
            }

            $table = (new $class)->getTable();
            if (Schema::hasColumn($table, 'tenant_id')) {
                $this->assertContains(BelongsToTenant::class, class_uses_recursive($class), "{$class} tiene tenant_id y no usa BelongsToTenant");
            }
        }
    }
}
