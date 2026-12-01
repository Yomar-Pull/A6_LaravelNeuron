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
