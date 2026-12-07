# A6_LaravelNeuron

Backend de un orquestador de agentes de IA para equipos de desarrollo, hecho en Laravel con
[NeuronAI](https://docs.neuron-ai.dev). El usuario conversa con un agente; cuando pide un trabajo, el
agente propone un **plan** de etapas sobre los repositorios de la empresa, el usuario lo aprueba y cada
etapa la ejecuta otro agente en segundo plano.

**Es una prueba de viabilidad**, no un producto terminado: sirve para ver si NeuronAI resuelve bien este
orquestador y compararlo con la misma idea hecha con Laravel AI SDK.

- **Todo corre en PHP.** Laravel llama al modelo directamente, guarda el historial en sus tablas y decide
  los permisos, las herramientas y las credenciales. No hay servicio Node.
- **Una base PostgreSQL por empresa** (tenant), con [stancl/tenancy](https://tenancyforlaravel.com), y una
  sola API.
- **Nada se ejecuta sin aprobación:** un plan espera a que el usuario lo apruebe, y Laravel lo valida
  contra sus permisos al proponerlo, al aprobarlo y en cada herramienta que usa una etapa.
- **Las etapas corren en los workers de Horizon:** varios planes, de varios usuarios y empresas, avanzan a
  la vez, y una etapa sobrevive a la caída de su worker.
- **Cada usuario usa sus propias claves de IA**, cifradas. No hay una clave global.

Es solo la API: el frontend es un proyecto aparte (`frontend_laravel_ai_sdk_orquestador`) y este backend
cumple su contrato.

Laravel 13, NeuronAI `4.1.29` (versión fija), Horizon, Passport, PostgreSQL y Redis.

## Contenido

- [Cómo correrlo](#cómo-correrlo)
- [Cómo funciona](#cómo-funciona)
- [API](#api)
- [Empresas (tenancy)](#empresas-tenancy)
- [Permisos y seguridad](#permisos-y-seguridad)
- [Workers, tiempos y tareas programadas](#workers-tiempos-y-tareas-programadas)
- [Configuración](#configuración)
- [Pruebas](#pruebas)
- [Dónde está cada cosa](#dónde-está-cada-cosa)
- [Límites conocidos](#límites-conocidos)

## Cómo correrlo

Todo corre en Docker (`compose.yaml`): la API, Horizon, el scheduler, PostgreSQL y Redis. No hace falta
PHP ni Node en la máquina.

```bash
docker compose build
cp .env.example .env
docker compose run --rm app composer setup                     # install, key:generate, migrate
docker compose run --rm app php artisan passport:keys          # claves en storage/ (fuera de git)
docker compose run --rm app php artisan migrate:fresh --seed   # datos de prueba
docker compose up -d                                           # API en http://127.0.0.1:9292
```

Los datos de prueba, todos con contraseña `password`:

| Empresa (`X-Tenant`) | Usuarios |
|---|---|
| `yomar` | `demo@example.com`, `luis@example.com`; repositorios `api` y `web`; agentes `coder` y `revisor` |
| `otro-tenant` | `otro@example.com` |

Para usar el chat, cada usuario configura antes su clave de IA:

```bash
TOKEN=$(curl -s -H 'X-Tenant: yomar' -H 'Content-Type: application/json' -X POST http://127.0.0.1:9292/api/auth/login \
  -d '{"email":"luis@example.com","password":"password","deviceName":"cli"}' | jq -r .token)
curl -s -X POST -H 'X-Tenant: yomar' -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  http://127.0.0.1:9292/api/me/api-keys -d '{"provider":"anthropic","key":"sk-ant-..."}'
```

**Repositorios.** Las etapas trabajan en la carpeta de cada repositorio (`ruta_raiz`), que tiene la forma
`/repos/<empresa>/<repositorio>`. Horizon monta `/repos` solo para leer, desde la carpeta `A6_REPOS` de la
máquina o, sin ella, desde `storage/app/repos` (fuera de git). Para probar basta un repositorio git en
`storage/app/repos/yomar/api`; después de cambiar la carpeta, `docker compose up -d horizon`.

**Horizon.** El panel está en http://127.0.0.1:9292/horizon (solo en local). Horizon no recarga el código:
después de cambiar un job, `docker compose exec horizon php artisan horizon:terminate`.

## Cómo funciona

### 1. La conversación

`POST /api/chat` abre un turno del orquestador (`OrchestratorAgent`) y la respuesta llega en streaming.
Una conversación responde un mensaje a la vez: otro mensaje mientras responde recibe 409, pero las demás
conversaciones no esperan. El historial queda en la base de la empresa (`mensajes_agente`).

El orquestador tiene cuatro herramientas, limitadas al usuario de la conversación y a sus repositorios:

| Herramienta | Qué hace |
|---|---|
| `registrar_plan` | Propone un plan de etapas |
| `guardar_memoria` | Guarda lo que el usuario pide recordar ("recuerda que…"), general o de un repositorio |
| `buscar_memoria` | Busca por palabras entre las memorias del usuario |
| `leer_memoria` | Lee una memoria completa |

No hay un agente clasificador: el propio modelo decide en cada mensaje si responde, busca en la memoria o
propone un plan. Que elija bien no se puede asegurar; lo que sí está asegurado es qué pasa si se equivoca
(ver [Permisos y seguridad](#permisos-y-seguridad)): termina en un plan que el usuario rechaza o en una
búsqueda de más, nunca en trabajo sin aprobar.

Una conversación larga se resume sola: al pasar de 50 000 tokens, antes de responder, el modelo resume lo
viejo y el hilo queda como resumen + los 5 últimos mensajes. Los mensajes resumidos se borran y el usuario
ve el resumen como un aviso al inicio del chat (`role: summary`).

### 2. El plan y su aprobación

Un plan es una lista de etapas. Cada etapa dice qué agente la hace, en qué repositorio, con qué acceso, en
qué rutas, y de qué otras etapas depende.

1. El modelo llama a `registrar_plan`. El esquema solo admite los agentes y repositorios del usuario.
2. Laravel valida el plan (`PlanValidator`). Si no está permitido, el motivo vuelve al modelo para que lo
   corrija, sin molestar al usuario.
3. Si es válido, el turno queda **en pausa** y el frontend muestra el plan.
4. El usuario lo aprueba o lo rechaza (`POST /api/plans/{id}/approve|reject`). Un mensaje nunca aprueba: si
   escribe otra cosa mientras espera, ese plan se descarta y el agente recibe el mensaje.
5. Al aprobar se vuelven a leer los permisos y a validar. Si todo sigue en regla, el plan se registra y
   arranca.

### 3. La ejecución

`PlanExecution` lleva el orden: encola las etapas que no dependen de otras y, cuando una termina, encola
las que ya tienen todas sus dependencias, que reciben las respuestas de las anteriores. Si una falla, las
que esperaban se cancelan; las que ya corrían terminan, y recién ahí el plan queda fallido.

Cada etapa es un job (`RunStageJob`) que corre un agente propio (`StageAgent`), con su hilo, la clave de
quien pidió el plan y estas herramientas:

| Herramienta | Qué hace |
|---|---|
| `leer_archivo`, `listar_archivos`, `buscar_texto` | Leen dentro de las rutas de la etapa. No leen contraseñas, claves, `.git`, binarios ni archivos enormes |
| `ejecutar_comando` | Corre un comando de la lista de su agente (`config/agent.php`). Hoy: `git status`, `git diff` y `git log` |
| `no_completada` | El agente avisa que no pudo hacer la tarea; la etapa falla sin reintentos |

El estado de cada etapa, sus intentos y lo que fue pasando quedan en `etapas_ejecucion` y `eventos_etapa`;
el dueño lo ve en `GET /api/plans/{id}` y `GET /api/plans/{id}/events`.

**Si algo se cae.** La etapa usa su id como id de la ejecución durable de NeuronAI: un reintento continúa
desde el último paso guardado y, si el worker murió después de que el agente respondió, se toma esa
respuesta sin volver a llamar al modelo. Una etapa falla a los 3 errores o a los 10 intentos sin terminar.

**Interrumpir.** El dueño puede cancelar un plan que está corriendo (`POST /api/plans/{id}/cancel`): lo
terminado se conserva, no empieza nada más y las etapas en curso se cortan sin reintentos (un comando, en
menos de un segundo; la llamada al modelo, cuando llega su siguiente evento).

### 4. Las claves de IA

Cada usuario guarda sus claves en `claves_ia`, cifradas con `APP_KEY`; la API solo devuelve una versión
enmascarada y los jobs llevan ids, nunca la clave. Si una clave falla (sin cuota, saturada o colgada), el
agente pasa a la siguiente del usuario. Sin ninguna, el chat responde 422 y la etapa falla sin llamar al
modelo.

Los proveedores disponibles y su modelo están en un catálogo (`proveedores_ia`) que se administra con
`php artisan ia:proveedores`: Anthropic, OpenAI, Gemini, Mistral, DeepSeek, Grok, Cohere, HuggingFace,
Z.ai, Alibaba, Azure OpenAI, Ollama y cualquier servidor compatible con OpenAI.

## API

La empresa va en el header `X-Tenant` y la sesión en `Authorization: Bearer <token>`. Los tokens duran 8
horas y solo sirven en la empresa que los emitió. Los errores tienen siempre la forma
`{"error": {"code", "message", "details?"}}`.

| Ruta | Qué hace |
|---|---|
| `POST /api/auth/login`, `POST /api/auth/logout` | Sesión: `{email, password, deviceName}` → `{token, tokenType, expiresAt, user}` |
| `POST /api/chat` | `{message, conversationId?}` → server-sent events: `delta` (trozos de la respuesta), `plan` (id del plan propuesto), `done` (`conversationId`) o `error` (`code`, `message`, `conversationId`) |
| `POST /api/conversations/{id}/stop` | Detiene la respuesta en curso |
| `POST /api/conversations/{id}/resume` | Continúa la respuesta que cortó un error, desde su último paso guardado, sin repetir el mensaje ni las herramientas que ya corrieron |
| `GET /api/conversations`, `GET …/{id}/messages`, `DELETE …/{id}` | Historial del usuario (paginado), sus mensajes y el borrado. Si está trabajando, primero se detiene; si no se detiene a tiempo, 409 y no se borra |
| `GET /api/conversations/{id}/plans`, `GET /api/plans/{id}`, `GET /api/plans/{id}/events` | Los planes de una conversación, un plan con sus etapas y lo que fue pasando en ellas |
| `POST /api/plans/{id}/approve`, `…/reject`, `…/cancel` | Decidir un plan propuesto o interrumpir uno que está corriendo |
| `GET/POST /api/me/api-keys`, `PATCH/DELETE …/{id}`, `GET /api/providers` | Las claves de IA del usuario (`{provider, label?, key, url?, model?}`; la respuesta solo trae `maskedKey`) y el catálogo de proveedores |
| `GET /api/me/memories`, `DELETE /api/me/memories/{id}` | Lo que el agente recuerda del usuario |
| `GET /api/me/github`, `POST …/connect`, `DELETE` | Están por el contrato del frontend. Aquí los repositorios son carpetas del servidor: no hay cuenta vinculada y conectar responde 501 |
| `POST /api/broadcasting/auth` | Autoriza el canal privado del usuario |

Errores más comunes:

| Estado | Código | Cuándo |
|---|---|---|
| 404 | `TENANT_NOT_FOUND` | Empresa desconocida o sin header |
| 401 | `UNAUTHENTICATED` | Sin sesión o token de otra empresa |
| 403 | `ACCOUNT_SUSPENDED` | La cuenta o la empresa están suspendidas |
| 422 | `NO_AI_CREDENTIALS` | El usuario no tiene clave de IA |
| 409 | `CONVERSATION_BUSY` | La conversación está respondiendo otro mensaje |
| 403 | `PLAN_NOT_APPROVABLE` | Al aprobar, el plan ya no cumple los permisos del usuario |
| 409 | `PLAN_NOT_PENDING`, `PLAN_NOT_RUNNING` | El plan ya se decidió, o ya no está corriendo para interrumpirlo |
| 409 | `NOTHING_TO_RESUME`, `AWAITING_APPROVAL` | No hay respuesta que continuar, o espera una aprobación |
| 429 | `TOO_MANY_REQUESTS` | Más de 5 intentos de login o 20 mensajes de chat por minuto; trae `Retry-After` |
| 502 | `AI_PROVIDER_ERROR` | El modelo no pudo responder con ninguna clave |

## Empresas (tenancy)

- **Base central** (`central`): la lista de empresas (`tenants`) y los jobs fallidos. Migraciones en
  `database/migrations`.
- **Una base por empresa** (`tenant_yomar`): usuarios, tokens, roles, conversaciones, planes, memorias y
  claves de IA. Migraciones en `database/migrations/tenant`. Ninguna tabla lleva `tenant_id`.
- **Crear una empresa:** `Tenant::create(['id' => 'acme', 'nombre' => 'Acme'])` crea su base, corre sus
  migraciones y su seeder. Borrarla **borra su base**; para quitarle el acceso sin perder datos se
  suspende.
- **Cada petición** cambia a la base de la empresa del header `X-Tenant`. **Cada job** guarda su empresa y
  el worker la restaura. **Los comandos** corren en todas con `php artisan tenants:run …`, y
  `tenants:migrate` las migra.
- La caché, los archivos y los repositorios también están separados: una etapa solo usa una carpeta que
  quede dentro de `/repos/<su empresa>`.

## Permisos y seguridad

**Roles.** Un rol reúne permisos, agentes y repositorios. Una persona lo tiene en toda la empresa o en un
solo repositorio; lo que puede en cada repositorio es la suma. Proponer un plan exige `plan.create`,
aprobarlo `plan.approve`, y una etapa con acceso `escribir` exige `repository.write`.

**Lo que protege cada paso:**

1. El esquema de `registrar_plan` solo ofrece al modelo los agentes y repositorios del usuario.
2. `PlanValidator` valida el plan al proponerlo y otra vez al aprobarlo. Un plan con rutas de archivos
   protegidos (`.git`, `.env`, claves) o cuyas instrucciones nombran una ruta prohibida (`../otro`,
   `/etc/passwd`) vuelve al modelo antes de pedir aprobación.
3. Cada etapa, al empezar y en cada herramienta, comprueba que quien pidió el plan siga activo y conserve
   el agente y el repositorio. Si le quitaron el permiso, la etapa falla sin ejecutar nada.
4. Las herramientas de lectura y los comandos solo aceptan rutas que, con sus enlaces resueltos, quedan
   dentro de las rutas de la etapa.
5. Un comando corre sin shell, con el programa y los argumentos fijos que pone Laravel, con límite de
   tiempo y de salida, y sin las variables del worker (ni `APP_KEY` ni la base). Un repositorio sin su
   propio `.git` o con filtros se rechaza.
6. El agente tiene límites (`AgentLimits`): 10 pasos por mensaje y 40 por etapa; se corta a los 3 rechazos
   (4 por etapa) o a los 2 pedidos no permitidos.
7. El contenido de los archivos nunca va al log ni a los eventos de la etapa.

**Suspender** una cuenta o una empresa cierra sus sesiones, cancela sus planes y detiene su chat; desde
ahí todo responde 403 `ACCOUNT_SUSPENDED`.

## Workers, tiempos y tareas programadas

Cada worker de Horizon corre una etapa a la vez: varias etapas a la vez son varios workers (3 en local, 10
en producción, `config/horizon.php`). No hay límite por usuario ni por empresa; las etapas que no
encuentran un worker libre esperan en la cola. La cantidad de workers es fija (`balance` `simple`), porque
con `auto` Horizon mata al worker que sobra aunque esté ocupado. Cada job lleva los tags `tenant:{id}` y
`etapa:{id}` para filtrarlo en el panel.

Una etapa **no tiene límite de tiempo**: puede tardar horas, y quien pidió el plan puede interrumpirla.
Los tiempos que sí existen:

| Tiempo | Valor | Para qué |
|---|---|---|
| Lease (`AGENT_LEASE_SECONDS`) | 600 s | Mientras una etapa corre, NeuronAI renueva su reserva en cada paso. Si el worker muere, otro la retoma cuando vence |
| `retry_after` de la cola | lease + 60 s | La cola vuelve a entregar la etapa: si sigue corriendo, esa entrega espera sin gastar intentos; si su worker murió, la retoma |
| Lock del turno (`AGENT_TURN_LOCK_SECONDS`) | 660 s | Una conversación se libera sola si el proceso muere a mitad de un turno |
| Comando (`AGENT_COMMAND_TIMEOUT`) | 120 s | Lo máximo que dura un comando de una etapa |
| Silencio del modelo (`AGENT_SILENCE_SECONDS`) | 30 s | Una llamada que no recibe nada se corta y se prueba la clave siguiente |

Al detenerse, Horizon espera hasta 600 s a las etapas en curso; las demás siguen después desde su último
paso.

El scheduler (`routes/console.php`) corre:

| Tarea | Cada | Qué hace |
|---|---|---|
| `etapas:reencolar` | minuto | Vuelve a encolar las etapas cuyo job se perdió antes de llegar a Redis |
| `cuentas:cerrar-suspendidas` | minuto | Cierra sesiones y detiene el trabajo de quien fue suspendido directo en la base |
| `horizon:snapshot` | 5 minutos | Las métricas del panel de Horizon |
| `passport:purge` | día | Borra los tokens revocados o caducados de cada empresa |
| `queue:prune-failed` | día | Borra los jobs fallidos de hace más de una semana |

## Configuración

Lo propio del agente está en `config/agent.php`. Las variables de `.env` que más importan:

| Variable | Para qué |
|---|---|
| `AGENT_MODEL` | El modelo con que se crea el proveedor Anthropic del catálogo |
| `AGENT_BASE_URL` | Otra URL para Anthropic: un proxy o gateway. Vacía, la de Anthropic |
| `AGENT_MAX_TOKENS`, `AGENT_CONTEXT_WINDOW` | Tamaño de la respuesta y ventana de contexto |
| `AGENT_REPOSITORIES` | La carpeta con los repositorios de todas las empresas (`/repos`) |
| `A6_REPOS` | La carpeta de la máquina que Docker monta en `/repos` |
| `APP_PORT`, `APP_BIND` | Puerto y dirección de la API (`9292`, `127.0.0.1`) |

No hay ninguna variable con una clave de IA: cada usuario la configura por la API.

## Pruebas

```bash
docker compose run --rm app php artisan test --compact
docker compose run --rm app php artisan test --compact tests/Feature/Plans/PlanExecutionTest.php
```

Usan la base `testing` y no necesitan red ni claves reales: el modelo lo responde `FakeAIProvider` de
NeuronAI, y las pruebas con procesos reales apuntan a un servidor falso de Anthropic
(`tests/Support/fake-anthropic.php`).

| Carpeta | Qué comprueba |
|---|---|
| `tests/Feature/Api` | La API: sesión, chat en streaming, conversaciones, planes, claves de IA, memorias y formato de los errores |
| `tests/Feature/Agent` | El orquestador: historial y resumen, aprobación del plan, herramientas de memoria, límites, cambio de clave y de proveedor, herramientas de las etapas |
| `tests/Feature/Plans` | Validación del plan, roles y permisos, orden de las etapas, reintentos, interrupción, y workers reales en paralelo (también con uno que muere) |
| `tests/Feature/Tenancy` | Empresas separadas: base, caché, jobs, sesiones y canal privado |

La prueba de escala (48 etapas en 48 workers) solo corre con `PRUEBA_ESCALA=1`.

**Postman.** `postman/A6_LaravelNeuron.postman_collection.json` prueba lo mismo a mano contra el modelo
real, con `docker compose up -d`. Antes de empezar, pon tu clave en la variable `claveIa`. Las carpetas van
numeradas y se corren en orden: sesión, conversación, plan con aprobación, rechazo, plan no permitido,
paralelo, aislamiento entre empresas, memoria, claves de IA y respaldo, interrumpir un plan, clasificación
y herramientas de las etapas (esta última necesita el repositorio de prueba en
`storage/app/repos/yomar/api`).

## Dónde está cada cosa

| Qué | Dónde |
|---|---|
| Orquestador y turno de conversación | `app/Neuron/Agents/OrchestratorAgent.php`, `app/Neuron/ConversationTurn.php` |
| Agente de una etapa | `app/Neuron/Agents/StageAgent.php` |
| Instrucciones de los agentes | `resources/orquestador/` |
| Herramientas | `app/Neuron/Tools/` |
| Límites y resumen | `app/Neuron/Middleware/` |
| Proveedores y claves de IA | `app/Neuron/Providers/`, `app/Models/AiKey.php`, `app/Models/AiProvider.php` |
| Validación y registro del plan | `app/Plans/` (`PlanValidator`, `PlanRegistry`, `PlanProposals`, `Paths/`) |
| Ejecución del plan | `app/Plans/PlanExecution.php`, `app/Jobs/RunStageJob.php` |
| Avance e interrupción | `app/Neuron/StageActivity.php`, `app/Neuron/StopSignal.php` |
| Permisos y suspensión | `app/Permissions/`, `app/Http/Middleware/EnsureActiveAccount.php` |
| API | `routes/api.php`, `app/Http/Controllers/Api/`, `app/Http/Resources/` |
| Errores de la API | `app/Http/ApiError.php`, `app/Exceptions/ExpectedError.php` |
| Tenancy | `config/tenancy.php`, `app/Providers/TenancyServiceProvider.php`, `database/migrations/tenant/` |
| Workers y tareas programadas | `config/horizon.php`, `routes/console.php`, `app/Console/Commands/` |
| Configuración del agente | `config/agent.php` |
| Entorno | `compose.yaml`, `docker/` |

## Límites conocidos

- **Las etapas solo leen.** Los repositorios se montan de solo lectura y los únicos comandos son de git.
  No corren pruebas ni formateadores: ejecutan código del repositorio y necesitan un entorno aislado.
- **El avance no llega por WebSocket.** El canal privado de cada usuario (`tenant.{tenantId}.user.{userId}`)
  ya se autoriza y el avance del plan se publica en él, pero no hay un servidor de WebSockets instalado:
  el frontend pide `GET /api/plans/{id}` cada 1,5 s.
- **No recuerda solo lo hablado en otras conversaciones.** Solo lo que el usuario pide guardar. La memoria
  semántica de NeuronAI necesita un modelo de embeddings y un almacén de vectores.
- **El resumen no conserva el contenido de las herramientas.** De un plan resumido queda lo que dijo el
  texto de la conversación; el plan sigue completo en sus tablas.
- **Interrumpir no corta al modelo mientras calla:** la llamada se corta cuando llega su siguiente evento.
