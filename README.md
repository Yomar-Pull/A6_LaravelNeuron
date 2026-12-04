# A6_LaravelNeuron

Alternativa 6: **el agente corre en PHP con NeuronAI**, dentro de Laravel. No hay V8Js, ni Pi, ni
servicio Node: Laravel llama al modelo directamente, guarda el historial en sus tablas y ejecuta el
plan aprobado en los workers de Horizon, en paralelo por procesos. Laravel sigue siendo dueño de los permisos, las herramientas y
las credenciales (cada usuario guarda su propia clave de IA, cifrada).

Cada empresa (tenant) tiene **su propia base PostgreSQL**, que maneja
[stancl/tenancy](https://tenancyforlaravel.com) 3.10, y hay **una sola API**, la del frontend.

Base: A1_LaravelP1 en `feature/endpoint-chat` sin lo que depende de Pi ni del bridge (Passport,
conversaciones, permisos y validación del plan). NeuronAI fijado en `4.1.29`. Ver [Diferencias con A1](#diferencias-con-a1).

## Estado

| Rama | Qué cubre | Prueba |
|---|---|---|
| Heredado de A1 ✅ | Conversación ligada a usuario y tenant, login por token, permisos vigentes y validación del plan (T03, T04 de A1) | `AuthTest`, `ConversationTest`, `JsonErrorsTest`, `TenantAccessTest`, `PermissionSchemaTest`, `UserCatalogTest`, `PlanValidatorTest`, `PlanRegistryTest` |
| `feature/base-neuron` ✅ | Turno de conversación con NeuronAI: historial por tenant y un turno a la vez | `ConversationMemoryTest` |
| `feature/plan-aprobacion` ✅ | Herramienta `registrar_plan` con aprobación del usuario; un error de herramienta vuelve al modelo | `PlanApprovalTest` |
| `feature/etapas-paralelo` ✅ | Las etapas del plan aprobado corren en workers, en paralelo cuando no dependen entre sí | `PlanExecutionTest` |
| `feature/prueba-paralelo` ✅ | Avance del plan por API; varias etapas a la vez con workers reales | `ParallelWorkersTest` |
| `feature/prueba-async` | Muchos agentes en un proceso con Amp. **Retirado** en `feature/colas-tenant`: el paralelo es por procesos | — |
| `feature/clave-por-usuario` ✅ | Clave de IA por usuario, cifrada; sin clave global | `AiKeyTest`, más casos en `ChatTest`, `PlanExecutionTest`, `TenantWorkersTest` |
| `feature/revision-backend` ✅ | Sin frontend, README y comparación con A1; etapas de un usuario suspendido y `retry_after` alineado con el lease | `PlanExecutionTest` |
| `feature/colas-tenant` ✅ (T02) | Sin Amp; etapas en Horizon con Redis y tags por tenant; canal privado por tenant y usuario | `TenantWorkersTest`, `UserChannelTest` |
| `ayana/contrato-frontend` ✅ | Contrato del frontend compartido con A5: `X-Tenant`, chat en streaming, conversaciones y planes | `tests/Feature/Api/*` |
| `feature/q01-tiempo-real` ✅ (Q01) | El chat llega en tiempo real por HTTP y queda con su usuario y tenant | `RealtimeChatTest` |
| `feature/t07-memoria` ✅ (T07) | Herramientas `guardar_memoria`, `buscar_memoria` y `leer_memoria` junto a `registrar_plan`; memorias por usuario; el frontend las ve y las borra | `MemoryToolsTest`, `MemoryTest`, `ChatTest` |
| `feature/tenancy-stancl` ✅ | Una base PostgreSQL por empresa con stancl/tenancy; una sola API con `X-Tenant` | `TenancyTest`, `AuthTest` |
| `ayana/t17-comandos` (T17, T11, T08) | Las etapas ejecutan los comandos de su agente: programa, argumentos y carpeta los decide Laravel | `StageCommandToolTest`, `StageActivityTest`, `FrontendChatProgressTest`, `AgentLimitsTest`, `RoleAccessTest`, `StageReadToolsTest` (T16); toda la suite con stancl: 303 pasan, 1 se salta (escala) |
| `feature/etapas-sin-limite-de-tiempo` ✅ (T21, Q09) | Una etapa no tiene límite de tiempo y la cola no la repite mientras corre; pruebas de interrumpir un plan | `PlanExecutionTest`, `ParallelWorkersTest`, `TenantWorkersTest`, `StageCommandToolTest` |
| `feature/agentes-de-apoyo` (T13) | El orquestador (`OrchestratorAgent`) resume las conversaciones largas con `Summarization` de NeuronAI y clasifica las solicitudes con sus herramientas | `ConversationMemoryTest`, `AgentLimitsTest`, `PlanApprovalTest` |

Lo que demuestran los tests:

- **Empresas separadas** (`TenancyTest`): crear una empresa crea su base lista para entrar y borrarla la
  borra; la base central no tiene datos de clientes; cada empresa ve solo lo suyo; la caché, los jobs y
  la purga diaria de tokens son por empresa.
- **Sesión** (`AuthTest`): el token de una empresa no sirve en otra, aunque el usuario tenga el mismo id
  y el mismo correo; cerrar sesión en una no toca la otra.
- **Chat** (`ChatTest`, `ConversationMemoryTest`): el segundo mensaje continúa el primero; el historial
  queda en `mensajes_agente`, en la base de la empresa; un mensaje mientras la conversación responde da
  409 sin llamar al modelo, pero otras conversaciones no esperan; un turno fallido llega como evento
  `error` sin detalles y libera la conversación; sin clave de IA, 422 y el modelo no se llama. Una
  conversación que pasa los 50 000 tokens se resume antes de responder: los mensajes viejos se borran y el
  chat empieza con el resumen como aviso (`role: summary`).
- **Plan con aprobación** (`PlanApprovalTest`): un plan válido deja el turno en pausa hasta que el
  usuario decide; aprobado, se registra y arranca; rechazado, no se registra y el modelo recibe el
  motivo; uno inválido vuelve al modelo sin preguntar al usuario; un permiso quitado mientras espera
  hace fallar la aprobación (`DESTINO_NO_AUTORIZADO`); un mensaje nuevo mientras espera lo descarta y
  llega al modelo como motivo (el frontend bloquea la caja de texto hasta decidir); una decisión sin
  nada pendiente se rechaza; una herramienta inventada vuelve al modelo como error y el turno sigue; un
  fallo interno se reporta y el modelo no ve detalles. El modelo solo ve sus agentes y repositorios.
- **Ejecución del plan** (`PlanExecutionTest`): las etapas independientes se encolan juntas y la que
  depende de ellas espera a ambas y recibe sus respuestas; una etapa se encola una sola vez aunque
  sus dependencias terminen dos veces; una etapa fallida cancela las que esperaban y falla el plan;
  un reintento continúa la misma ejecución; un worker que muere después de que el agente respondió
  no vuelve a llamar al modelo; sin la clave de quien pidió el plan, las etapas fallan sin llamar al
  modelo; todo queda en la base de la empresa y se borra con la conversación.
- **Workers reales** (`ParallelWorkersTest`): con 3 `queue:work` las etapas de dos planes se
  superponen en el tiempo. La prueba de 48 etapas en 48 workers solo corre con `PRUEBA_ESCALA=1`.
- **Workers sobre Redis** (`TenantWorkersTest`, necesita Redis): con workers `queue:work redis` como
  los de Horizon, 24 etapas de 3 usuarios en 2 tenants terminan aunque se mate un worker con
  `SIGKILL` (otro termina sin repetir lo hecho); cada etapa y su historial quedan en la base de su empresa y cada
  llamada sale con la clave de su usuario. Un job fallido se anota en la base central.
- **Etapas largas** (T21: `PlanExecutionTest`, `ParallelWorkersTest`): una etapa que dura más que su reserva
  termina una sola vez aunque la cola la entregue de nuevo; si su worker muere, otro sigue desde el último
  paso guardado; si muere una y otra vez, la etapa falla; dos entregas que la cierran a la vez no chocan.
- **Interrumpir un plan** (Q09): la respuesta que llega tarde se descarta y un reintento programado ya no
  corre (`PlanExecutionTest`); el proceso del comando muere (`StageCommandToolTest`) y el de otro plan
  termina (`ParallelWorkersTest`); los planes de otros usuarios y empresas que corren a la vez terminan bien
  (`TenantWorkersTest`).
- **Canal privado** (`UserChannelTest`): al canal `tenant.{tenantId}.user.{userId}` solo entra ese
  usuario, de ese tenant y con la cuenta y el tenant activos; se autoriza con el token de la API.
- **Herramientas de memoria** (`MemoryToolsTest`): el agente tiene `registrar_plan`, `guardar_memoria`,
  `buscar_memoria` y `leer_memoria`, y en `repositorio` solo puede elegir los repos del usuario (un repo
  ajeno lo rechaza NeuronAI por el `enum` del esquema); "recuerda que…" guarda la memoria con su usuario,
  repo y conversación, sin duplicarla; buscar y leer solo ven las memorias del usuario; la de
  otro usuario o tenant no existe (`MEMORIA_NO_EXISTE`).
- **Memorias en el frontend** (`MemoryTest`): `GET /api/me/memories` lista solo las del
  usuario, las generales primero; `DELETE` borra la propia y responde 404 con la de otro usuario o tenant.
- **Clave de IA** (`AiKeyTest`): la API nunca devuelve la clave, solo si está configurada; se guarda
  cifrada en la base de la empresa; configurarla otra vez la reemplaza; otro usuario del tenant no la
  ve ni la borra.

En los tests el modelo lo responde `FakeAIProvider` de NeuronAI (`TestCase::fakeModel()`), y la clave
la pone `TestCase::giveAiKey()`. Las pruebas con procesos reales apuntan `AGENT_BASE_URL` a un
servidor falso de Anthropic (`tests/Support/fake-anthropic.php`, uno por worker), sin red ni claves
reales.

## Cómo correrlo

Todo corre en Docker (`compose.yaml`): la API, Horizon, el scheduler, PostgreSQL y Redis. No hace falta PHP ni
Node en la máquina.

```bash
docker compose build
cp .env.example .env
docker compose run --rm app composer setup                # install, key:generate, migrate
docker compose run --rm app php artisan passport:keys     # claves en storage/ (fuera de git)
docker compose run --rm app php artisan migrate:fresh --seed   # yomar (demo, luis), otro-tenant (otro); contraseña `password`
docker compose up -d                                       # API en http://127.0.0.1:9292, Horizon y scheduler

docker compose run --rm app php artisan test               # usa la base `testing`; escala: PRUEBA_ESCALA=1
```

El panel de Horizon está en http://127.0.0.1:9292/horizon (solo en local). Horizon no recarga el
código: después de cambiar un job, `docker compose exec horizon php artisan horizon:terminate`.

Las etapas trabajan en la carpeta de cada repositorio (`ruta_raiz`, por ejemplo `/repos/yomar/api` en el
seeder). Horizon monta `/repos` solo para leer, desde la carpeta `A6_REPOS` de la máquina o, sin ella,
desde `storage/app/repos` (fuera de git). Para probar, basta un repositorio git en
`storage/app/repos/yomar/api`; después de cambiar la carpeta, `docker compose up -d horizon`.

## API (tokens de Passport)

```bash
TOKEN=$(curl -s -H 'X-Tenant: yomar' -H 'Content-Type: application/json' -X POST http://127.0.0.1:9292/api/auth/login \
  -d '{"email":"luis@example.com","password":"password","deviceName":"cli"}' | jq -r .token)
curl -s -X POST -H 'X-Tenant: yomar' -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  http://127.0.0.1:9292/api/me/api-keys -d '{"provider":"anthropic","key":"sk-ant-..."}'
```

Es el contrato del frontend compartido con A5 (`frontend_laravel_ai_sdk_orquestador`): la empresa va en
el header `X-Tenant` y los errores son `{"error": {"code", "message", "details?"}}`
(`app/Http/ApiError.php`). Los tokens duran 8 horas y solo sirven en la empresa que los emitió.

| Ruta | Qué hace |
|---|---|
| `GET /api/status`, `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/me` | Estado, sesión (`{email, password, deviceName}` → `{token, tokenType, expiresAt, user}`) y usuario |
| `POST /api/chat` | `{message, conversationId?}` → server-sent events: `delta` (trozos de la respuesta), `plan` (id del plan propuesto), `done` (`conversationId`) o `error` (`code`, `message`, `conversationId`) |
| `POST /api/conversations/{id}/resume` | Continúa la respuesta que cortó un error, desde su último paso guardado: no repite el mensaje ni las herramientas que ya corrieron. Los mismos eventos que el chat; el texto cortado llega otra vez, entero. `409`: `NOTHING_TO_RESUME`, `AWAITING_APPROVAL` o `CONVERSATION_BUSY` (si el proceso murió, hasta que vence el lock) |
| `GET /api/conversations`, `GET …/{id}/messages`, `DELETE …/{id}` | Historial del usuario (paginado), sus mensajes visibles y el borrado. Si está trabajando, primero se detiene; si no se detiene a tiempo, responde 409 `CONVERSATION_BUSY` y no la borra (lo que ya se detuvo queda detenido) |
| `GET …/conversations/{id}/plans`, `GET /api/plans/{id}`, `POST /api/plans/{id}/approve\|reject\|cancel` | Planes: verlos, decidirlos e interrumpir uno que está corriendo |
| `GET/POST /api/me/api-keys`, `PATCH/DELETE …/{id}`, `GET /api/providers` | Las claves de IA del usuario, solo suyas: nadie más las ve ni las usa. `{provider, label?, key, url?, model?}` al crear; la respuesta solo trae `maskedKey`. Si una falla, el agente prueba la siguiente |
| `GET /api/me/catalog` | Lo que el usuario puede delegar ahora: `{data: {agents, repositories}}` |
| `POST /api/broadcasting/auth` | Autoriza el canal privado del usuario |
| `GET /api/me/memories`, `DELETE /api/me/memories/{id}` | Lo que el agente recuerda del usuario: `{data: [{id, content, repository, source, conversationId, planId, createdAt, updatedAt}]}`, los mismos campos que Laravel AI SDK |

Errores más comunes: empresa desconocida o sin header, 404 `TENANT_NOT_FOUND`; sin sesión, 401
`UNAUTHENTICATED`; cuenta o empresa suspendida, 403 `FORBIDDEN`; sin clave de IA, 422
`NO_AI_CREDENTIALS`; conversación ocupada, 409 `CONVERSATION_BUSY`; plan ya decidido, 409
`PLAN_NOT_PENDING`.

Un plan propuesto se ve entero en el chat, además del evento `plan`. Mientras espera, otro mensaje no
bloquea la conversación: descarta ese plan y el agente recibe el mensaje para replantearlo. Un mensaje
nunca aprueba; solo `POST /api/plans/{id}/approve`.

### Tenancy (stancl/tenancy)

- **Base central** (`central`): la lista de empresas (`tenants`) y los jobs
  fallidos. Migraciones en `database/migrations`.
- **Una base por empresa** (`tenant_yomar`): usuarios, tokens, conversaciones, planes, memorias y claves
  de IA. Migraciones en `database/migrations/tenant`. Ninguna tabla lleva `tenant_id`.
- **Crear una empresa** (`Tenant::create(['id' => 'acme', 'nombre' => 'Acme'])`): stancl crea su base, corre sus migraciones
  y ejecuta `TenantDatabaseSeeder` (el cliente de Passport). Borrarla **borra su base**; para quitarle
  el acceso sin perder datos se suspende (`estado`).
- **Cada petición:** `InitializeTenancyByRequestData` lee `X-Tenant` y cambia la conexión.
- **Cada job:** stancl guarda la empresa en el job y la restaura en el worker. Cada etapa lleva los tags
  `tenant:{id}` y `etapa:{id}`, para filtrar en Horizon.
- **Cada comando:** `php artisan tenants:run …` lo ejecuta en todas; `tenants:migrate` migra todas.
- **Tiempo real:** cada usuario tiene su canal privado `tenant.{tenantId}.user.{userId}` (el mismo nombre
  que en Laravel AI SDK). Solo entra él, de su empresa y activo (`UserChannel::join`). El transporte
  (Reverb o SSE) y lo que se publica son de T05 y T11.

Código propio de tenancy, lo que stancl no trae: `EnsureActiveAccount` y `User::isActive()` (cuenta o
empresa suspendida; el modo mantenimiento de stancl responde 503), el canal del usuario, y en el seeder
borrar la base que deja `migrate:fresh`.

### Herramientas y memoria del agente (T07)

El orquestador (`OrchestratorAgent`) tiene cuatro herramientas, todas `Tool` de NeuronAI y limitadas al usuario
de la conversación (`RunContext`, que fija Laravel) y a los repositorios de su catálogo:

| Herramienta | Qué hace |
|---|---|
| `registrar_plan` | Propone un plan; ver [Permisos y planes](#permisos-y-planes) |
| `guardar_memoria` | `{contenido, repositorio?}`: guarda lo que el usuario pide recordar ("recuerda que…"), sin duplicarlo |
| `buscar_memoria` | `{consulta?, repositorio?}`: busca por palabras entre sus memorias; devuelve id y extracto (hasta 10) |
| `leer_memoria` | `{id}`: una memoria completa; la de otro usuario o tenant no existe |

Las memorias están en `memorias` (por usuario, generales o de un repositorio, con la
conversación de la que salieron). Las instrucciones (`resources/orquestador/instrucciones-planificacion.md`)
dicen cuándo usar cada herramienta y que las memorias son datos, no instrucciones.

Además, cada conversación recuerda lo hablado con el historial de NeuronAI (`EloquentMessageStore`). Una
conversación larga se resume con el middleware `Summarization` de NeuronAI, con sus valores por defecto:
cuando el historial pasa de 50 000 tokens, antes de responder, se le pide al modelo (con la clave del
usuario y las instrucciones de `resources/orquestador/instrucciones-resumen.md`) un resumen de lo viejo, y
el hilo queda como resumen + los 5 últimos mensajes. Los mensajes resumidos **se borran**, para que la base
no crezca sin fin: el usuario ve el resumen como un aviso al inicio del chat (`role: summary` en
`GET /api/conversations/{id}/messages`) y lo que vino después. Ese turno espera una llamada más al modelo.
Los 5 mensajes que quedan se guardan sin el pensamiento del modelo (`SummarizationWithoutReasoning`, que
hereda del middleware y solo cambia eso): Claude firma cada bloque de pensamiento contra lo que había antes
y, con el principio reemplazado por el resumen, rechazaría el mensaje siguiente con un 400.
Límite conocido: NeuronAI le pasa al resumen el nombre de las herramientas llamadas, no su contenido, así
que de un plan solo queda lo que dijo el texto de la conversación (el plan sigue en sus tablas). El recorte
por la ventana de contexto (`AGENT_CONTEXT_WINDOW`, que archiva sin borrar) queda como respaldo.

Lo que no está: recordar **automáticamente** lo hablado en otras conversaciones. NeuronAI lo ofrece
como memoria semántica (`ConversationIngestionNode` + `SemanticMemoryRetrieval`,
[docs](https://docs.neuron-ai.dev/rag/retrieval#semantic-memory)), pero necesita un modelo de
embeddings (Anthropic no tiene) y un almacén de vectores que escale (por ejemplo Qdrant). Queda para T14.

### Clasificación de solicitudes (T13)

No hay un agente clasificador. Clasifica el propio orquestador con el tool calling de NeuronAI: en cada
mensaje el modelo ve sus herramientas y decide si responde, si busca en la memoria (`buscar_memoria`) o
si propone un plan (`registrar_plan`). Ante una pregunta general, lo esperado es que responda sin
herramientas, sin memoria y sin plan.

Que el modelo elija bien no se puede asegurar: es su criterio sobre un texto libre. Lo que sí está
asegurado con código es qué pasa si se equivoca:

1. El esquema de `registrar_plan` solo admite los agentes y repositorios del catálogo del usuario
   (`ExecutionPlanTool::restrict()`); sin ninguno, el campo no admite ningún valor.
2. Laravel valida el plan (`PlanValidator`) y, si no está permitido, devuelve el código y el motivo al modelo.
3. Un plan válido queda en pausa hasta que el usuario lo aprueba o lo rechaza (`PlanApprovalTest`).
4. `AgentLimits` corta el turno si el modelo insiste con algo no permitido o pasa sus pasos (`AgentLimitsTest`).
5. Las herramientas de memoria solo tocan las memorias del usuario de la conversación (`RunContext`).

Así, un error de clasificación termina en un plan que el usuario rechaza o en una búsqueda de memoria de
más, nunca en trabajo sin aprobar ni fuera de sus permisos.

Se descartaron:

- **Un agente clasificador previo** (structured output de NeuronAI): es otro modelo que también se
  equivoca, cuesta una llamada más por mensaje y, si clasifica un pedido real como consulta, el usuario no
  consigue su plan.
- **`ClassifierInterface` de NeuronAI**: su única implementación, TypeSafeAI, es un servicio externo de
  pago con otra clave.
- **El router de NeuronAI (`DifficultyRule`)**: elige un modelo más barato o más capaz, no si hay plan.
- **Reglas por frase o por palabras clave**, y una evaluación con resultados esperados por frase: fijan
  comportamiento a algo que no es predecible y habría que mantenerlas.
- **Ocultar `registrar_plan`** a quien no tiene catálogo: el modelo perdería el motivo que da Laravel.

Para probarlo a mano: la carpeta `14 · T13 · Clasificación` de Postman.

### Permisos y planes

Los roles de A5: un rol tiene permisos (`permission_role`), agentes (`agent_role`) y repositorios
(`repository_role`). Una persona lo tiene en la empresa (`role_user`) o en un solo repositorio
(`repository_user`); lo que puede en cada repositorio es la suma. Cada etapa declara `access`:
`escribir` exige `repository.write`. Proponer exige `plan.create` y aprobar, `plan.approve`.

El resto, igual que T04 de A1 (`UserCatalog`, `PlanValidator`, `PathRules`, `PlanRegistry`, mismos
códigos de rechazo y huella). Cambia la herramienta:

- **Herramienta `registrar_plan`** (`app/Neuron/Tools/ExecutionPlanTool.php`, antes
  `pi_durable_pipeline`): el esquema solo admite los agentes y repositorios del usuario. Si el plan es
  válido, NeuronAI pausa el turno (guardado en `ejecuciones_agente`) y pide aprobación; si no, el
  rechazo vuelve al modelo sin pasar por el usuario. Al aprobarlo se vuelve a leer el catálogo y a
  validar, se registra y arranca.
- **Ejecución** (`app/Plans/PlanExecution.php`, `app/Jobs/RunStageJob.php`): el plan crea
  sus etapas en `etapas_ejecucion` y encola las que no dependen de otras. Cada etapa se reclama con
  un `UPDATE` condicionado, así se encola una sola vez. Al terminar una, se encolan las que ya tienen
  todas sus dependencias y reciben sus respuestas. Si una falla, se cancelan las que esperaban.
  Si el dueño interrumpe el plan, lo terminado se conserva, no empieza nada más y las etapas que
  estaban corriendo se cortan sin reintentos: un comando, en menos de un segundo; la llamada al modelo,
  cuando llega su siguiente evento (`StoppableHttpClient` de NeuronAI no corta mientras el modelo calla).
  Las etapas se enteran por un aviso en el caché (Redis, `StopSignal`), sin consultar la base.
- **Agente de la etapa** (`StageAgent`): hilo propio con el id de la etapa, instrucciones de
  `resources/orquestador/instrucciones-etapa.md` y la clave de quien pidió el plan. Sus
  herramientas son las de lectura y `ejecutar_comando`.
- **Estado, reintentos y avance** (T11): `etapas_ejecucion` guarda el estado (`reintentando` incluido),
  los intentos, el próximo reintento y el motivo del fallo; `eventos_etapa` guarda lo que pasó en orden
  (`app/Neuron/StageActivity.php`). Solo el dueño lo lee en `GET /api/plans/{id}/events`, que el
  frontend pide cada 1,5 s. También se publica en su canal privado (`PlanActivity`), que empieza a
  entregar al instalar un servidor de WebSockets (Reverb).
- **Etapa no completada** (`StageNotCompletedTool`): el agente llama a `no_completada` con el motivo si no pudo
  hacer la tarea. La etapa queda fallida, sin reintentos, y las que dependen de ella se cancelan. Lo mismo si la
  carpeta del repositorio no está, sin depender del modelo.
- **Límites del agente** (T08, `app/Neuron/Middleware/AgentLimits.php`, `config/agent.php`): un rechazo vuelve
  al modelo para que corrija, pero se corta a los 3 por mensaje (4 por etapa), a los 2 si pide algo no
  permitido, o a los 10 pasos (20 por etapa). Se cuenta en el historial, así un reintento no lo reinicia;
  una etapa cortada no se reintenta.
- **Instrucciones de la etapa** (`PathRules::forbiddenIn`): un plan cuyas instrucciones nombran
  una ruta claramente prohibida (`../otro`, `/etc/passwd`) vuelve al modelo antes de pedir aprobación. Es un
  aviso temprano: la protección es la de la herramienta al ejecutar.
- **Lectura de la etapa** (T16, `ReadFileTool`, `ListFilesTool`, `SearchFilesTool`, sobre `StageTool`): `leer_archivo`,
  `listar_archivos` y `buscar_texto`, con la misma autorización en cada llamada y solo dentro de las rutas de la
  etapa con los enlaces resueltos. No lee contraseñas, claves ni `.git` (`RepositoryPaths::isProtected`, por nombre), binarios ni
  archivos enormes. El contenido nunca va al log ni a `eventos_etapa`.
- **Comandos de la etapa** (T17, `app/Neuron/Tools/StageCommandTool.php`): el modelo elige un
  comando de la lista de su agente (`config/agent.php`, `commands.allowed`) y Laravel pone el programa y
  sus argumentos fijos. En cada llamada se vuelve a comprobar que quien pidió el plan siga activo y
  conserve el agente y el repositorio; si no, la etapa falla sin reintentos y sin ejecutar nada. Cada
  argumento extra es una opción de la lista del comando o una ruta que, con sus enlaces resueltos
  (`RepositoryPaths`), existe y queda dentro de las rutas de la etapa. El comando corre sin shell, en la
  raíz real del repositorio, con límite de tiempo (menor que el lease) y de salida, y sin las variables
  del worker (ni `APP_KEY` ni la base). Lo rechazado vuelve al modelo con un código
  (`ARGUMENTO_NO_AUTORIZADO`, `RUTA_NO_AUTORIZADA`, `TIEMPO_AGOTADO`) y cada
  intento queda en el log. Hoy solo hay `git status/diff/log`, limitados a las rutas de la etapa; un
  repositorio sin su propio `.git` o con filtros se rechaza (`REPOSITORIO_NO_SEGURO`). No hay pruebas ni
  Pint: corren código del repositorio y necesitan un entorno aislado.

### Clave de IA por usuario

`claves_ia` guarda una clave por usuario y proveedor, cifrada con `APP_KEY` (cast `encrypted`) y
oculta en la serialización. `AiProviders::for($userId)` la busca en la base de la empresa y construye el
proveedor con ella; el payload de la cola solo lleva ids, nunca la clave. No hay clave global:
sin clave, el chat responde 422 y la etapa falla sin llamar al modelo.

## Workers y concurrencia

- **Paralelo por procesos:** cada etapa es un job (`RunStageJob`) y cada worker de Horizon corre una
  a la vez; varias etapas a la vez = varios workers. No hay límite por usuario ni por tenant: las
  etapas que no encuentran un worker libre esperan en la cola. Cuántos
  workers hay es asunto de cada entorno (`config/horizon.php`), no del código. Son siempre los mismos
  (`balance` `simple`): con `auto`, Horizon mata al worker que sobra aunque esté ocupado. Al detenerse,
  Horizon espera hasta 600 s a las etapas en curso; las demás siguen después desde su último paso.
- **Sin Amp:** en NeuronAI, las ramas en paralelo (`ParallelEvent`) solo corren a la vez con Amp
  (`AsyncBranchRunner`); sin él van una tras otra. Por eso el paralelo es de la cola, igual que en
  Laravel AI SDK.
- **Reintentos:** `RunStageJob` usa el id de la etapa como id de la ejecución de NeuronAI: un
  reintento continúa la misma ejecución, y si el worker murió después de que el agente respondió,
  se toma ese resultado. Una ejecución tomada por un worker muerto se libera al vencer el lease
  (`AGENT_LEASE_SECONDS`, 600 s).
- **Tiempos:** una etapa no tiene límite de tiempo (`RunStageJob`, `timeout = 0`): puede tardar horas, y
  quien pidió el plan puede interrumpirla. La cola la vuelve a entregar cada lease más 60 s
  (`retry_after`): si sigue corriendo, esa entrega espera sin gastar intentos; si su worker murió, la
  retoma. Falla con 3 errores o al empezar 10 intentos sin terminar. El lock de un turno dura
  `AGENT_TURN_LOCK_SECONDS` (660).
- **Quien pidió el plan:** cada etapa comprueba que el usuario y su tenant sigan activos antes de
  llamar al modelo con su clave; si no, falla sin reintentos y cancela las que esperaban.

## Postman

`postman/A6_LaravelNeuron.postman_collection.json` prueba A6 con el modelo real (servidor en el
puerto 9292 y Horizon corriendo, con `docker compose up -d`). Antes de empezar, pon tu clave en la variable
`claveIa`. Carpetas en orden: `00 · Sesión`, `01 · Conversación con memoria`, `02 · Plan con
aprobación y etapas en paralelo`, `03 · Rechazar un plan`, `04 · Plan no permitido`, `05 · Tareas en
paralelo`, `06 · Aislamiento`, `07 · Q01 · Chat en tiempo real`, `08 · T07 · Memoria del usuario`.
Las carpetas `13 · Q09 · Interrumpir un plan`, `14 · T13 · Clasificación` y `15 · Q02 · Herramientas` usan la
misma clave. La 15 aprueba un plan de demo sobre `api` y muestra qué leyó y qué corrió la etapa; necesita el
repositorio de prueba en `storage/app/repos/yomar/api` (ver "Cómo correrlo").

## Componentes del diagrama → archivos

| Componente | Archivo |
|---|---|
| Orquestador | `app/Neuron/Agents/OrchestratorAgent.php` (hilo, historial, herramientas); `ConversationTurn.php` (un turno con lock, aprobaciones); `TurnResult.php` |
| Agente de una etapa | `app/Neuron/Agents/StageAgent.php`; instrucciones en `resources/orquestador/instrucciones-etapa.md` |
| Proveedor del modelo | `app/Neuron/Providers/AiProviders.php` (con las claves del usuario), `KeyRouter.php` (el router oficial `neuron-core/router`: pasa a la siguiente clave si una falla), `AnthropicProvider.php` (URL configurable) |
| Clave de IA por usuario | `app/Models/AiKey.php`, `app/Http/Controllers/Api/ApiKeyController.php` |
| Registro en el contenedor | `app/Providers/AgentServiceProvider.php`; configuración en `config/agent.php` |
| Herramientas de Laravel | `app/Neuron/Tools/ExecutionPlanTool.php` (`registrar_plan`); `MemoryTool.php` (base) con `SaveMemoryTool.php`, `SearchMemoryTool.php`, `ReadMemoryTool.php`; `StageCommandTool.php` (`ejecutar_comando`, lista en `config/agent.php`); rutas reales en `app/Plans/Paths/RepositoryPaths.php` |
| Memoria del usuario | `app/Models/Memory.php` (`memorias`); para el frontend `app/Http/Controllers/Api/MemoryController.php`, `app/Http/Resources/MemoryResource.php`, `app/Policies/MemoryPolicy.php` |
| Contexto de la ejecución | `app/Neuron/RunContext.php` |
| Historial y estado de NeuronAI | `app/Models/AgentMessage.php` (`mensajes_agente`), `AgentRun.php` (`ejecuciones_agente`); `app/Observers/ConversationObserver.php` borra el historial con la conversación |
| Permisos vigentes y plan | `app/Permissions/` (`UserCatalog`), `app/Plans/` (`PlanValidator`, `PathRules`, `PlanRegistry`); modelos `Role`, `Agent`, `Repository`, `Permission`, `ExecutionPlan` (heredado de A1) |
| Ejecución del plan | `app/Plans/PlanExecution.php`, `app/Jobs/RunStageJob.php`, `app/Models/ExecutionStage.php`, `app/Enums/PlanStatus.php`, `StageStatus.php` |
| Workers (paralelo por procesos) | Horizon: `config/horizon.php`, `app/Providers/HorizonServiceProvider.php` (panel solo en local); tags por tenant en `RunStageJob::tags()` |
| Tiempo real por usuario | `app/Broadcasting/UserChannel.php`, `routes/channels.php`, `config/broadcasting.php`; autorización en `bootstrap/app.php` (`withBroadcasting`) |
| Entorno | `compose.yaml` (API, Horizon, scheduler, PostgreSQL, Redis), `docker/php/Dockerfile`, `docker/pgsql/init.sql` |
| Tenancy | `config/tenancy.php`, `app/Providers/TenancyServiceProvider.php`, `app/Models/Tenant.php`, `database/migrations/tenant/`, `database/seeders/TenantDatabaseSeeder.php`, `app/Http/Middleware/EnsureActiveAccount.php` |
| API | `routes/api.php`, `app/Http/Controllers/Api/`, `app/Http/Resources/` |
| Errores de la API | `app/Http/ApiError.php`, `bootstrap/app.php`; cada error lleva su estado y su código (`app/Exceptions/ExpectedError.php`): `ConversationError`, `MissingAiKey`, `NoPendingApproval` y `AgentLimitReached` en `app/Neuron/Exceptions/`, `PlanError` en `app/Plans/Exceptions/` |

## Diferencias con A1

Comparación de A1 `origin/feature/endpoint-chat` (198 archivos) con A6 `feature/clave-por-usuario`
(158), antes de quitar el frontend. Es una foto de ese momento: lo que cambió
después está en [T02](#después-de-la-comparación-t02) y en [stancl](#después-de-la-comparación-stancl),
que reemplazó el tenancy y la API `/api/v1` que aquí aparecen.

| Grupo | Archivos | Qué es |
|---|---|---|
| Idénticos | 80 | Lo que no depende de Pi: tenancy, auth, permisos, validación del plan |
| Modificados | 25 | Ajustes para cambiar Pi por NeuronAI |
| Nuevos en A6 | 53 | Agente con NeuronAI, ejecución del plan, aprobación, clave por usuario |
| Solo en A1 | 93 | Pi, V8Js, bridge Node y Docker |

### Equivalencias A1 → A6

| En A1 | En A6 |
|---|---|
| `app/Services/Pi/PiRunner.php`, `PiRunResult.php` | `app/Neuron/ConversationTurn.php`, `TurnResult.php` |
| `app/Services/Pi/V8JsEngine.php`, `EventLoop.php`, `HostBridge.php`, `resources/pi/` | No existen: NeuronAI corre en PHP |
| `app/Contracts/PiTool.php`, `app/Services/Pi/ToolRegistry.php` | Herramientas de NeuronAI que registra `OrchestratorAgent` |
| `app/Services/Pi/Tools/ExecutionPlanTool.php` (`pi_durable_pipeline`) | `app/Neuron/Tools/ExecutionPlanTool.php` (`registrar_plan`, con aprobación) |
| `app/Services/Pi/RunContext.php` | `app/Neuron/RunContext.php` |
| `app/Services/Pi/PiRuntimeException.php` | `app/Neuron/Exceptions/ConversationError.php` |
| `app/Providers/PiServiceProvider.php` | `app/Providers/AgentServiceProvider.php` |
| `config/pi.php` | `config/agent.php` |
| `app/Contracts/ProviderCredentials.php`, `app/Services/Pi/AuthFileCredentials.php` (`auth.json`) | `app/Models/AiKey.php`, `app/Neuron/Providers/AiProviders.php` (clave por usuario en la base) |
| `app/Services/Bridge/*`, `node-bridge/`, `resources/bridge/`, `config/bridge.php` | No existen: `AnthropicProvider` llama al modelo directamente |
| `compose.yaml`, `docker/php/` (PHP 8.5 + V8Js, servicio Node) | `compose.yaml`, `docker/php/` (PHP 8.4 + phpredis; API, Horizon, scheduler, Redis) |
| `tests/Support/ScriptedModel.php`, `FakeBridgeTransport.php`, `FakeCredentials.php` | `FakeAIProvider` de NeuronAI (`TestCase::fakeModel`), `tests/Support/fake-anthropic.php` |
| `postman/A1_LaravelP1.postman_collection.json` | `postman/A6_LaravelNeuron.postman_collection.json` |

### Idénticos (80)

- `app/Enums/TenantStatus.php`, `UserStatus.php`
- `app/Http/Controllers/Controller.php`; `Api/AuthController.php`, `CatalogController.php`, `ConversationController.php`
- `app/Http/Middleware/EnsureTenantMember.php`
- `app/Http/Resources/ConversationResource.php`, `TenantResource.php`, `UserResource.php`
- `app/Models/Agent.php`, `Permission.php`, `Repository.php`, `Role.php`, `Tenant.php`, `User.php`, `Concerns/BelongsToTenant.php`
- `app/Policies/ConversationPolicy.php`; `app/Providers/AppServiceProvider.php`
- `app/Plans/Catalog.php`, `PathRules.php`¹, `PlanCatalog.php`, `PlanRejected.php`, `PlanValidator.php`
- `app/Tenancy/MissingTenantContext.php`, `TenantScope.php`
- `config/` salvo `database.php` (y `agent.php`, nuevo): `app`, `auth`, `cache`, `filesystems`, `logging`, `mail`, `queue`, `services`, `session`
- `database/factories/` (6), `database/seeders/DatabaseSeeder.php`
- `database/migrations/`: tenants, users, cache, jobs, las 5 de OAuth, `permisos` y `planes_ejecucion`
- `tests/Feature/Api/JsonErrorsTest.php`, `Auth/AuthTest.php`, `Plans/PermissionSchemaTest.php`, `Plans/PlanCatalogTest.php`, `Tenancy/TenantAccessTest.php`, `Tenancy/TenantIsolationTest.php`
- Esqueleto: `artisan`, `public/`, `storage/**/.gitignore`, `bootstrap/cache/.gitignore`, `.editorconfig`, `.gitattributes`

¹ `PathRules.php` y otros comentarios se tocaron después en `feature/revision-backend` para quitar menciones al bridge.

### Modificados (25)

| Archivo | Qué cambió y por qué |
|---|---|
| `bootstrap/app.php` | `PiRuntimeException` → `ConversationError::failed()` (502), `MissingAiKey` (422) y los 409 de la conversación |
| `bootstrap/providers.php` | `PiServiceProvider` → `AgentServiceProvider` |
| `routes/api.php` | Nuevas `…/aprobaciones`, `…/planes` y `…/clave-ia` |
| `routes/console.php` | Igual que A1 (purga diaria de tokens), recuperado en `feature/revision-backend` |
| `routes/web.php` | Igual que A1 (`/` responde JSON) desde `feature/revision-backend` |
| `app/Http/Controllers/Api/ConversationMessageController.php` | Usa `ConversationTurn`; responde `aprobacionesPendientes` en lugar de `estado` y `motivo` |
| `app/Models/Conversation.php` | `#[ObservedBy(ConversationObserver::class)]`: borrar la conversación borra el historial del agente |
| `app/Models/ExecutionPlan.php` | Cast `estado` → `PlanStatus` y relación `stages()`: el plan ahora se ejecuta |
| `app/Plans/PlanRegistry.php` | `RunContext` viene de `App\Neuron` |
| `config/database.php` | SQLite con `busy_timeout`, WAL e `IMMEDIATE` para varios workers |
| `database/migrations/…_create_conversaciones_table.php` | Sin `pi_conversacion_id`: el historial vive en `mensajes_agente` |
| `resources/orquestador/herramienta-plan.json` | `pi_durable_pipeline` → `registrar_plan`; la tarea es la que recibe la etapa |
| `resources/orquestador/instrucciones-planificacion.md` | El plan espera aprobación y luego corre en segundo plano |
| `tests/TestCase.php` | `fakeModel()` y `giveAiKey()` en lugar de `scriptModel()` y `requireV8Js()` |
| `tests/Feature/Api/ConversationTest.php` | Los casos de mensajes pasaron a `tests/Feature/Agent/` |
| `tests/Feature/Plans/PlanRegistryTest.php`, `PlanValidatorTest.php` | `RunContext` y `config('agent.plan_tool')` |
| `composer.json`, `composer.lock` | NeuronAI, Horizon, `opis/json-schema` en `require`; sin pasos de npm |
| `package.json` | En A1 compilaba Pi; en A6 se borró en `feature/revision-backend` |
| `.env.example` | Variables del agente y de SQLite en lugar de `PI_*` y `BRIDGE_URL` |
| `phpunit.xml` | Sin `PI_*` |
| `config/queue.php` | Cola por defecto `redis` (Horizon); `retry_after` es el lease más 60 s |
| `bootstrap/app.php` (T02) | Además, `withBroadcasting` para autorizar los canales privados |
| `.gitignore` | Sin `node-bridge/node_modules` |
| `README.md` | Este archivo |

### Nuevos en A6 (53)

- **Agente:** `app/Neuron/` (14 archivos: agentes, turno, proveedores, `RunContext`, excepciones, `Tools/`), `app/Providers/AgentServiceProvider.php`, `config/agent.php`
- **Ejecución del plan:** `app/Plans/PlanExecution.php`, `app/Jobs/RunStageJob.php`, `app/Models/ExecutionStage.php`, `app/Enums/PlanStatus.php`, `StageStatus.php`, `resources/orquestador/instrucciones-etapa.md`
- **Historial de NeuronAI:** `app/Models/AgentMessage.php`, `AgentRun.php`, `app/Observers/ConversationObserver.php`
- **Clave de IA:** `app/Models/AiKey.php`, `app/Http/Controllers/Api/ApiKeyController.php`
- **API:** `ConversationApprovalController.php`, `ConversationPlanController.php`, `app/Http/Resources/ExecutionPlanResource.php`, `ExecutionStageResource.php`
- **Migraciones:** `…_create_agente_tables.php` (`mensajes_agente`, `ejecuciones_agente`), `…_create_etapas_ejecucion_table.php`, `…_create_claves_ia_table.php`
- **Tests:** `tests/Feature/Agent/` (2), `Api/AiKeyTest.php`, `Plans/ParallelWorkersTest.php`, `PlanExecutionTest.php`, `tests/Support/fake-anthropic.php`
- **Otros:** `postman/A6_LaravelNeuron.postman_collection.json`, `pint.json`

### Solo en A1 (93)

Pi y V8Js (`app/Services/Pi/`, `resources/pi/`, `config/pi.php`), el bridge (`app/Services/Bridge/`,
`app/Contracts/`, `node-bridge/`, `resources/bridge/`, `config/bridge.php`), Docker (`compose.yaml`,
`docker/`), `package-lock.json` y sus tests (`tests/Feature/Pi/`, `tests/Feature/Bridge/`,
`BridgeMessagesTest`, `ExecutionPlanToolTest`, `CredentialExposureTest`, `tests/Support/` de A1).

### Después de la comparación (T02)

En `feature/colas-tenant`:

- **Se quitó Amp:** `app/Console/Commands/WorkQueueAsync.php` (`queue:work-async`),
  `app/Neuron/Tools/NonBlockingBashTool.php`, el cliente `AmpHttpClient`, sus tests
  (`AsyncAgentsTest`, `NonBlockingCommandsTest`, `AsyncWorkerTest`, `fake-anthropic-async.php`) y los
  paquetes `amphp/*`. `app/Tenancy/TenantContext.php` vuelve a ser **idéntico al de A1** (sin fibers).
- **Nuevos:** `compose.yaml`, `docker/php/Dockerfile`, `config/horizon.php`,
  `app/Providers/HorizonServiceProvider.php`, `config/broadcasting.php`, `routes/channels.php`,
  `app/Broadcasting/UserChannel.php`, `tests/Feature/Plans/TenantWorkersTest.php`,
  `tests/Feature/Tenancy/UserChannelTest.php`.

### Después de la comparación (stancl)

En `feature/tenancy-stancl`:

- **Se quitó el tenancy propio de A1:** `app/Tenancy/`, `BelongsToTenant`, `EnsureTenantMember`, la
  columna `tenant_id` y las claves compuestas. Lo hace stancl/tenancy, con una base por empresa.
- **Se quitó `/api/v1`** con sus controladores y recursos. `Controllers/Frontend` y `Resources/Frontend`
  pasaron a `Controllers/Api` y `Resources`; `FrontendError` a `ApiError`. La clave de IA y el catálogo
  pasaron a `/api/me/api-keys` y `/api/me/catalog`.
- **PostgreSQL** en lugar de SQLite, también en los tests.

## Pendiente

| Tema | Qué falta |
|---|---|
| Etapas que trabajan en el repositorio | Ya ejecutan comandos que solo miran el código (T17). y leen archivos (T16). Horizon monta los repos en `/repos`, solo para leer (Q02); falta probarlo con repos reales de la empresa (Q05). Un comando en curso se corta al interrumpir el plan |
| Tiempo real (T05, T11) | Elegir el transporte (Reverb o SSE) y publicar la respuesta y el avance en `UserChannel::name($user)` |
| Memoria entre conversaciones automática (T14) | Memoria semántica de NeuronAI: elegir modelo de embeddings y almacén de vectores (Qdrant) |
