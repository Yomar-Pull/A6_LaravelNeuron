<?php

namespace Tests\Feature\Tenancy;

use App\Broadcasting\UserChannel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * El canal privado de cada usuario: solo entra él, de su tenant y con la cuenta y el tenant activos.
 */
class UserChannelTest extends TestCase
{
    use InteractsWithTenants;
    private Tenant $tenant;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->seedAndEnterYomar();
        $this->luis = User::query()->where('email', 'luis@example.com')->firstOrFail();
    }
    public function test_the_channel_is_registered_and_authorized_with_the_api_token(): void
    {
        $this->assertArrayHasKey('tenant.{tenantId}.user.{userId}', Broadcast::driver()->getChannels()->all());
        $route = Route::getRoutes()->match(request()->create('/api/broadcasting/auth', 'POST'));
        $this->assertContains('auth:api', $route->gatherMiddleware());
    }
    public function test_the_owner_joins_their_channel(): void
    {
        $this->assertSame("tenant.yomar.user.{$this->luis->id}", UserChannel::name($this->luis));
        $this->assertTrue($this->join($this->luis, $this->luis));
    }
    public function test_another_user_of_the_tenant_does_not_join(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();

        $this->assertFalse($this->join($demo, $this->luis));
    }
    public function test_a_user_of_another_tenant_does_not_join_even_with_the_same_id(): void
    {
        Tenant::query()->findOrFail('otro-tenant')->run(function () {
            $sameId = User::query()->find($this->luis->id) ?? User::factory()->create(['id' => $this->luis->id]);

            $this->assertFalse($this->join($sameId, $this->luis));
        });
    }
    public function test_authorizing_a_channel_needs_a_known_tenant_and_a_token(): void
    {
        $channel = ['socket_id' => '1234.5678', 'channel_name' => 'private-'.UserChannel::name($this->luis)];

        $this->postJson('/api/broadcasting/auth', $channel)->assertUnauthorized();
        $this->postJson('/api/broadcasting/auth', $channel, ['X-Tenant' => 'nadie'])->assertNotFound();
    }
    public function test_a_suspended_user_or_tenant_does_not_join(): void
    {
        $this->luis->forceFill(['estado' => 'suspendido'])->save();
        $this->assertFalse($this->join($this->luis->fresh(), $this->luis));

        $this->luis->forceFill(['estado' => 'activo'])->save();
        $this->tenant->forceFill(['estado' => 'suspendido'])->save();
        $this->assertFalse($this->join($this->luis->fresh(), $this->luis));
    }
    /** ¿`$user` entra al canal de `$owner`? */
    private function join(User $user, User $owner): bool
    {
        return (new UserChannel)->join($user, 'yomar', (string) $owner->id);
    }
}
