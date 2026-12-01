<?php

namespace Tests\Feature\Tenancy;

use App\Broadcasting\UserChannel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * El canal privado de cada usuario: solo entra él, de su tenant y con la cuenta y el tenant activos.
 */
class UserChannelTest extends TestCase
{
    use RefreshDatabase;
    private User $luis;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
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
        $this->assertSame("tenant.{$this->luis->tenant_id}.user.{$this->luis->id}", UserChannel::name($this->luis));
        $this->assertTrue($this->join($this->luis, $this->luis));
    }
    public function test_another_user_of_the_tenant_does_not_join(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();

        $this->assertFalse($this->join($demo, $this->luis));
    }
    public function test_a_user_of_another_tenant_does_not_join_even_with_their_own_id(): void
    {
        $otro = User::query()->where('email', 'otro@example.com')->firstOrFail();

        $this->assertFalse((new UserChannel)->join($otro, $this->luis->tenant_id, (string) $otro->id));
    }
    public function test_a_suspended_user_or_tenant_does_not_join(): void
    {
        $this->luis->forceFill(['estado' => 'suspendido'])->save();
        $this->assertFalse($this->join($this->luis->fresh(), $this->luis));

        $this->luis->forceFill(['estado' => 'activo'])->save();
        Tenant::query()->whereKey($this->luis->tenant_id)->firstOrFail()->forceFill(['estado' => 'suspendido'])->save();
        $this->assertFalse($this->join($this->luis->fresh(), $this->luis));
    }
    /** ¿`$user` entra al canal de `$owner`? */
    private function join(User $user, User $owner): bool
    {
        return (new UserChannel)->join($user, $owner->tenant_id, (string) $owner->id);
    }
}
