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

];
