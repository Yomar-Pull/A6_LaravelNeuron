<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Plan de ejecución
    |--------------------------------------------------------------------------
    |
    | Definición de la herramienta con la que el agente registra su plan: la usa el esquema que recibe
    | el modelo y el validador de PHP, que no confía en lo que el modelo envíe.
    |
    */

    'plan_tool' => resource_path('orquestador/herramienta-plan.json'),

    /*
    |--------------------------------------------------------------------------
    | Comandos de las etapas
    |--------------------------------------------------------------------------
    |
    | Lo que una etapa puede ejecutar con `ejecutar_comando` (StageCommandTool). El modelo solo elige el
    | nombre: el programa y sus argumentos fijos salen de aquí, y el comando corre sin shell en la raíz
    | real del repositorio. `agents`: los agentes que lo tienen. `options`: expresiones regulares para
    | los argumentos permitidos que no son rutas. `paths`: si acepta rutas, que tienen que estar dentro
    | de las rutas de la etapa (sin ninguna, se usan todas las de la etapa); `separator` va antes de ellas.
    | `names`: obligatorio en un comando que muestra contenido; con esos argumentos solo lista, separados por
    | \0, los archivos que mostraría, y los protegidos se quitan antes de correrlo.
    |
    | Solo git y solo lectura. No agregar comandos que corran código del repositorio (pruebas, Pint) sin
    | un entorno aislado: ese código puede cambiar archivos o leer el .env del servidor. Git corre sin
    | fsmonitor, hooks, submódulos ni firmas, y un repositorio con filtros configurados se rechaza: todo
    | eso ejecutaría otros programas.
    |
    */

    'commands' => [
        // Tiene que ser menor que lease_seconds (también el `timeout` de cada comando): un comando no
        // puede durar más que la reserva de su etapa.
        'timeout' => (int) env('AGENT_COMMAND_TIMEOUT', 120),
        'output_limit' => 30_000,
        'allowed' => [
            'git_status' => [
                'description' => 'Lista los archivos modificados.',
                'program' => 'git',
                'arguments' => ['-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '--no-pager', 'status', '--short', '--ignore-submodules=all'],
                'paths' => true,
                'separator' => '--',
                'agents' => ['coder', 'revisor'],
            ],
            'git_diff' => [
                'description' => 'Muestra los cambios sin confirmar, línea por línea.',
                'program' => 'git',
                'arguments' => ['-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '--no-pager', 'diff', '--no-color', '--no-ext-diff', '--no-textconv', '--ignore-submodules=all'],
                'names' => ['--name-only', '-z', '--no-renames'],
                'paths' => true,
                'separator' => '--',
                'agents' => ['coder', 'revisor'],
            ],
            'git_log' => [
                'description' => 'Muestra los últimos 20 commits.',
                'program' => 'git',
                'arguments' => ['-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '--no-pager', 'log', '--oneline', '--no-color', '--no-show-signature', '-n', '20'],
                'paths' => true,
                'separator' => '--',
                'agents' => ['coder', 'revisor'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Modelo
    |--------------------------------------------------------------------------
    |
    | Cómo llama el agente al modelo. Las claves son las de cada usuario (tabla `claves_ia`) y nunca
    | salen de PHP. Los proveedores, sus conectores y sus modelos están en el catálogo (proveedores_ia,
    | `php artisan ia:proveedores`), no aquí. La ventana de contexto y el recorte se fijan aquí y no se dejan al valor por defecto
    | de NeuronAI, que cambió en parches.
    |
    */

    'model' => [
        // El proveedor de la clave que gestiona /api/v1/…/clave-ia (la clave 'Personal' del usuario).
        'provider' => env('AGENT_PROVIDER', 'anthropic'),
        // El modelo con que la migración crea el proveedor `anthropic` del catálogo. Después, el modelo
        // de cada proveedor se cambia con `php artisan ia:proveedores` (tabla proveedores_ia).
        'name' => env('AGENT_MODEL', 'claude-opus-5-5'),
        // La URL de Anthropic cuando su proveedor en el catálogo no tiene una: un proxy, un gateway o
        // el servidor falso de los tests. Vacía: la de Anthropic.
        'base_url' => env('AGENT_BASE_URL'),
        'max_tokens' => (int) env('AGENT_MAX_TOKENS', 8192),
        'context_window' => (int) env('AGENT_CONTEXT_WINDOW', 200000),
        'history_trim_ratio' => 0.5,
        // Si un modelo de Gemini rechaza `includeThoughts`, se apaga aquí.
        'gemini_thoughts' => (bool) env('AGENT_GEMINI_THOUGHTS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Lease de ejecución
    |--------------------------------------------------------------------------
    |
    | Mientras una ejecución corre, NeuronAI la marca como tomada y renueva la marca en cada paso. Si el
    | proceso muere, otro worker la retoma cuando vence. Debe ser mayor que el paso más largo.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Lectura de las etapas
    |--------------------------------------------------------------------------
    |
    | Cuánto lee cada herramienta de una vez, para no llenar el contexto del modelo ni ocupar el worker.
    |
    */

    'read' => [
        'file' => ['fileBytes' => 1_000_000, 'outputBytes' => 30_000, 'lines' => 500],
        'list' => ['limit' => 200],
        'search' => ['fileBytes' => 500_000, 'matches' => 50, 'files' => 5_000, 'seconds' => 10],
    ],

    /*
    |--------------------------------------------------------------------------
    | Límites del agente
    |--------------------------------------------------------------------------
    |
    | Por mensaje del chat y por etapa. `steps`: peticiones a herramientas. `rejections`: rechazos que
    | puede intentar corregir. `unauthorized`: veces que puede pedir algo no permitido; se corta antes.
    |
    */
    'limits' => [
        'chat' => ['steps' => 10, 'rejections' => 3, 'unauthorized' => 2],
        'stage' => ['steps' => 40, 'rejections' => 4, 'unauthorized' => 2],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agentes de apoyo
    |--------------------------------------------------------------------------
    |
    | Usan las claves del dueño de la conversación y no tienen herramientas. Si fallan, el chat sigue como
    | sin ellos. El clasificador llama al modelo antes de cada mensaje nuevo; `timeout` es por clave.
    |
    */
    'helpers' => [
        'classifier' => [
            'enabled' => (bool) env('AGENT_CLASSIFIER', true),
            'timeout' => 8,
        ],
        'summary' => [
            'enabled' => (bool) env('AGENT_SUMMARY', true),
            'timeout' => 120,
            // Lo que se resume de una vez, lo que se toma de cada mensaje y lo que puede medir el resumen.
            'input_chars' => 60_000,
            'message_chars' => 4_000,
            'summary_chars' => 8_000,
        ],
    ],

    // Un stream que pasa este tiempo sin recibir nada se corta y se prueba la clave siguiente.
    'silence_seconds' => (int) env('AGENT_SILENCE_SECONDS', 30),

    'lease_seconds' => (int) env('AGENT_LEASE_SECONDS', 600),

    /*
    |--------------------------------------------------------------------------
    | Turnos
    |--------------------------------------------------------------------------
    |
    | Una conversación responde un mensaje a la vez. El lock dura más que el turno más largo posible,
    | así una conversación se libera sola si el proceso muere a mitad del turno.
    |
    */

    'turn_lock_seconds' => (int) env('AGENT_TURN_LOCK_SECONDS', 660),

];
