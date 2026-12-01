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
    | Modelo
    |--------------------------------------------------------------------------
    |
    | Cómo llama el agente al modelo. Las claves son las de cada usuario (tabla `claves_ia`) y nunca
    | salen de PHP. La ventana de contexto y el recorte se fijan aquí y no se dejan al valor por defecto
    | de NeuronAI, que cambió en parches.
    |
    */

    'model' => [
        // El proveedor de la clave que gestiona /api/v1/…/clave-ia (la clave 'Personal' del usuario).
        'provider' => env('AGENT_PROVIDER', 'anthropic'),
        // El modelo de Anthropic; el de cada otro proveedor está en `providers.models`.
        'name' => env('AGENT_MODEL', 'claude-opus-5-5'),
        // Vacía: la de Anthropic. Sirve para pasar por un proxy o gateway de LLM.
        'base_url' => env('AGENT_BASE_URL'),
        'max_tokens' => (int) env('AGENT_MAX_TOKENS', 8192),
        'context_window' => (int) env('AGENT_CONTEXT_WINDOW', 200000),
        'history_trim_ratio' => 0.5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Proveedores
    |--------------------------------------------------------------------------
    |
    | Los proveedores para los que un usuario puede guardar claves (GET /api/providers). El agente
    | prueba las claves del usuario en orden y pasa a la siguiente si un proveedor falla (ver
    | FallbackProvider). Habilita un proveedor solo después de probar que llama bien a las
    | herramientas del agente, y con su modelo configurado: cada proveedor tiene los suyos.
    |
    | `ollama` y `openai_compatible` necesitan además la URL del servidor, que va en cada clave.
    |
    */

    'providers' => [
        'enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('AGENT_PROVIDERS', 'anthropic'))))),
        'models' => [
            'anthropic' => env('AGENT_MODEL', 'claude-opus-5-5'),
            'openai' => env('AGENT_OPENAI_MODEL'),
            'gemini' => env('AGENT_GEMINI_MODEL'),
            'mistral' => env('AGENT_MISTRAL_MODEL'),
            'deepseek' => env('AGENT_DEEPSEEK_MODEL'),
            'ollama' => env('AGENT_OLLAMA_MODEL'),
            'openai_compatible' => env('AGENT_OPENAI_COMPATIBLE_MODEL'),
        ],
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
