<?php

namespace Tests\Feature\Plans;

use App\Services\Plans\PromptPaths;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PromptPathsTest extends TestCase
{
    #[TestWith(['Usa git_diff ../otro-proyecto, y explica', ['../otro-proyecto']])]
    #[TestWith(['primero git_diff ../uno, después ../dos y finalmente ../tres.', ['../uno', '../dos', '../tres.']])]
    #[TestWith(['Lee `/etc/passwd`', ['/etc/passwd']])]
    #[TestWith(['con --output=/tmp/x', ['/tmp/x']])]
    #[TestWith(['mira src/../../fuera', ['src/../../fuera']])]
    #[TestWith(['abre ~/.ssh/id_rsa', ['~/.ssh/id_rsa']])]
    public function test_a_clearly_forbidden_path_is_found(string $prompt, array $paths): void
    {
        $this->assertSame($paths, PromptPaths::forbidden($prompt));
    }

    #[TestWith(['Cambia src/app.txt y src/components/'])]
    #[TestWith(['Agrega la ruta GET /api/salud y /users/{id}'])]
    #[TestWith(['Mira https://ejemplo.com/etc/cosas'])]
    #[TestWith(['Espera... y compara main..rama'])]
    #[TestWith(['Mueve src/../docs/leeme.md'])]
    public function test_a_normal_instruction_is_not_touched(string $prompt): void
    {
        $this->assertSame([], PromptPaths::forbidden($prompt));
    }
}
