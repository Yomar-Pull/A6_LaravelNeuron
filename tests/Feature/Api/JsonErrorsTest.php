<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Neuron\Exceptions\AgentLimitReached;
use App\Neuron\Exceptions\ConversationError;
use App\Neuron\Exceptions\MissingAiKey;
use App\Neuron\Exceptions\NoPendingApproval;
use App\Plans\Exceptions\PlanError;
use App\Plans\Exceptions\PlanRejected;
use Illuminate\Contracts\Debug\ExceptionHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;
use Throwable;

/**
 * La API responde siempre JSON, aunque el cliente no envíe `Accept: application/json`
 * (p. ej. Postman o curl sin cabeceras): nunca páginas HTML ni redirecciones.
 */
class JsonErrorsTest extends TestCase
{
    use InteractsWithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterTenant($this->createTenant('yomar'));
    }

    public function test_a_validation_error_is_json(): void
    {
        $this->post('/api/auth/login', ['email' => 'no-es-email'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['email', 'password']]]);
    }

    public function test_wrong_credentials_are_json(): void
    {
        $user = User::factory()->create();

        $this->post('/api/auth/login', ['email' => $user->email, 'password' => 'otra'])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', __('auth.failed'));
    }

    public function test_a_missing_token_is_json(): void
    {
        $this->get('/api/me')
            ->assertUnauthorized()
            ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Tu sesión no es válida o venció.']]);
    }

    public function test_an_unknown_route_is_json(): void
    {
        $this->get('/api/no-existe')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_a_successful_login_works_without_json_headers(): void
    {
        $user = User::factory()->create();

        $this->post('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token', 'expiresAt', 'user']);
    }

    /** Un 409 o un 403 que el usuario provoca al usar la app no es un fallo nuestro: no va al log. */
    #[DataProvider('expectedErrors')]
    public function test_an_expected_error_is_not_reported(Throwable $error): void
    {
        $this->assertFalse(app(ExceptionHandler::class)->shouldReport($error));
    }

    /** @return array<string, array{Throwable}> */
    public static function expectedErrors(): array
    {
        return [
            'conversación ocupada' => [ConversationError::busy()],
            'conversación esperando una aprobación' => [ConversationError::awaitingApproval()],
            'nada que continuar' => [ConversationError::nothingToResume()],
            'respuesta detenida' => [ConversationError::stopped()],
            'el proveedor de IA falló' => [ConversationError::failed(new RuntimeException('503'))],
            'sin aprobación pendiente' => [NoPendingApproval::make()],
            'sin clave de IA' => [MissingAiKey::make()],
            'límite del agente' => [AgentLimitReached::steps(3)],
            'plan ya decidido' => [PlanError::notPending()],
            'plan que no corre' => [PlanError::notRunning()],
            'plan que ya no se puede aprobar' => [PlanError::notApprovable(new PlanRejected('PLAN_NO_AUTORIZADO', 'Falta un permiso.'))],
        ];
    }

    public function test_an_unexpected_error_is_reported(): void
    {
        $this->assertTrue(app(ExceptionHandler::class)->shouldReport(new RuntimeException('Un fallo nuestro.')));
    }
}
