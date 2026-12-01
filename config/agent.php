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
    | El proveedor con el que responde el agente. La clave es la de cada usuario (tabla `claves_ia`) y
    | nunca sale de PHP. Hoy solo se construye el proveedor de Anthropic (AgentServiceProvider). La
    | ventana de contexto y el recorte se fijan aquí y no se dejan al valor por defecto de NeuronAI,
    | que cambió en parches.
    |
    */

    'model' => [
        'provider' => env('AGENT_PROVIDER', 'anthropic'),
        'name' => env('AGENT_MODEL', 'claude-opus-5-5'),
        // Vacía: la de Anthropic. Sirve para pasar por un proxy o gateway de LLM.
        'base_url' => env('AGENT_BASE_URL'),
        'max_tokens' => (int) env('AGENT_MAX_TOKENS', 8192),
        'context_window' => (int) env('AGENT_CONTEXT_WINDOW', 200000),
        'history_trim_ratio' => 0.5,
        // `amp`: las llamadas al modelo no bloquean el proceso, así un worker asíncrono lleva muchas
        // etapas a la vez. `curl`: el cliente normal, una llamada a la vez por proceso.
        'http_client' => env('AGENT_HTTP_CLIENT', 'curl'),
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
