# Implementation Plan

## Request Summary
- Objective: entrega em tempo real das mutações da lista de compras (criar, editar/merge, toggle `finish`, excluir, limpar) entre telas/abas do mesmo usuário, em web e PWA instalado, via Laravel Reverb self-hosted substituindo o broadcaster `log`; com autorização de canal privado (`private-list.{userId}`) e ressincronização de estado pós-reconexão.
- Scope: in — emissão/consumo de eventos de mutação da lista, Reverb self-hosted, autorização de canal, resync pós-reconexão, cliente Echo em web+PWA. Out — listas compartilhadas entre usuários, push offline, mudanças nas regras de domínio (upsert upper-case/merge, soft delete, `whereUserId`, pt-BR), novos endpoints CRUD, fila offline de mutações.
- Tier: standard
- Architecture references (lidas e citadas): `AGENTS.md` (§1 gate CI `pint --test`+`phpstan analyse`+`pest --parallel`; §2 "All features are Livewire 3 components under `app/Livewire/`", validação pt-BR, soft deletes; §3 Pest test sob `tests/Feature/` espelhando estrutura), `docs/agents/architecture.md` (layer table: `app/Livewire` é dono de todo comportamento de feature; `routes/` só faz mapping; `app/Models` dono de `SoftDeletes`/fillable; nenhuma camada HTTP JSON própria), `docs/agents/domain_rules.md` (items estritamente por usuário — `whereUserId`/FK `items.user_id`; upsert upper-case com merge de quantidade; exclusão soft com diálogos; `quantity >= 1`; eventos `CLEAR::ALL`/`CLEAR::SELECTED` consumidos por `Index` via `#[On]`).
- Init chain `.spec/init/*`: ausente — nenhum template de fases para espelhar (informational).

## AS IS — Componentes impactados

```mermaid
flowchart LR
  TabA["Aba A - app/Livewire/List/Index.php"] -->|"save/toggle/delete persistem"| DB[("tabela items - SQLite")]
  TabA -->|"clearAll/clearSelected + dispatch CLEAR::"| Trash["app/Livewire/List/Trash.php"]
  Trash --> DB
  Env[".env.example:36 - BROADCAST_CONNECTION=log"] -->|"broadcaster log (so registra em log)"| Log["log do Laravel - nenhuma entrega em tempo real"]
  BS["resources/js/bootstrap.js (so axios)"] --> AppJS["resources/js/app.js"]
  TabB["Aba B / PWA - serviceworker.js"] -->|"colecao items em memoria"| Stale["lista dessincronizada ate refresh"]
  PWAConf["config/laravelpwa.php + public/serviceworker.js"] -->|"apenas cache offline"| Stale
```

Legenda (PT-BR): estado atual verificado por leitura direta — mutações persistem em `items` via `Index`/`Trash`, o broadcaster `log` (`.env.example:36`) não entrega nada a clientes, `resources/js/bootstrap.js` contém apenas axios (sem Echo/pusher-js — verificado), `composer.json`/`package.json` não têm `laravel/reverb`/`laravel-echo`/`pusher-js`, e não existem `routes/channels.php` nem `app/Events/`. Nenhuma entrega em tempo real; outras abas/PWA ficam dessincronizadas.

## TO BE — Componentes propostos

```mermaid
flowchart LR
  Idx["app/Livewire/List/Index.php (alterado)"] -->|"emite apos persistir - T04"| Evt["app/Events/ListItemMutated (novo) - T02"]
  Trash["app/Livewire/List/Trash.php (alterado)"] -->|"emite apos limpar - T04"| Evt
  Evt -->|"ShouldBroadcast no canal privado"| Reverb["Reverb self-hosted - BROADCAST_CONNECTION=reverb - T01"]
  Reverb -->|"entrega apos autorizacao"| Echo["Echo client em resources/js/bootstrap.js (alterado) - T05"]
  Chans["routes/channels.php (novo) - T03"] -->|"autoriza private-list.<userId> - 403 para nao-dono"| Echo
  Echo -->|"reconcilia + resync pos-reconexao - T06"| WS["view Livewire list - estado ressincronizado"]
  WS --> DB[("tabela items - SQLite")]
```

Legenda (PT-BR): T02 cria o evento `ListItemMutated` (payload CT-02); T04 altera `Index`/`Trash` para emitir o evento após cada mutação persistida; T01 instala o Reverb (`laravel/reverb`) e troca `BROADCAST_CONNECTION` para `reverb`; T03 cria `routes/channels.php` com a closure de autorização `private-list.{userId}` (CT-01/RF-03); T05 instala `laravel-echo`+`pusher-js` e inicializa o Echo; T06 subscreve o canal e reconcilia re-executando a consulta por usuário (resolve RF-01, RF-02, RF-04, UI-01). Nenhum endpoint HTTP novo — `Index`/`Trash` continuam donos do comportamento.

## Tasks

### T01 — Instalar Laravel Reverb e trocar o broadcaster
- **Files**: `composer.json`, `composer.lock` (via composer), `config/reverb.php` (publicado), `.env.example`, `bootstrap/app.php` (se necessário para provider discovery — usualmente automático via package discover)
- **Change**: `composer require laravel/reverb`; publicar config do Reverb; em `.env.example` trocar linha 36 `BROADCAST_CONNECTION=log` → `BROADCAST_CONNECTION=reverb` e adicionar bloco `REVERB_APP_ID/KEY/SECRET/HOST/PORT` + espelhamentos `VITE_REVERB_APP_ID/KEY/HOST/PORT` (usados pelo Echo — FLEXIBLE). Adicionar `php artisan reverb:start` ao script `composer dev` (`npx concurrently ... --names=server,queue,logs,vite,reverb`). Sem credenciais de terceiros (RNF-02).
- **Covers**: RF-05, RNF-02
- **Tests**: `tests/Feature/Livewire/List/IndexTest.php` (existente, regressão) — suite passa com `BROADCAST_CONNECTION=reverb` em teste
- **Risk**: Low — infraestrutura aditiva; broadcaster `log` só é usado porque não havia delivery
- **Dependencies**: none

### T02 — Criar evento `ListItemMutated` (payload CT-02)
- **Files**: `app/Events/ListItemMutated.php` (novo)
- **Change**: classe de evento implements `ShouldBroadcast`, `broadcastOn()` retorna `PrivateChannel('list.'.$this->userId)` (`private-list.{userId}`, CT-01), payload público com `id`, `product`, `quantity`, `finish`, `action` (criar/editar/toggle/excluir/limpar) e `userId` (CT-02). Construtor recebe os campos; sem lógica de domínio (camada de feature continua em `app/Livewire` — `docs/agents/architecture.md`).
- **Covers**: RF-01, RF-02, CT-02
- **Tests**: `tests/Feature/Events/ListItemMutatedTest.php` (novo) — assert de payload/canal (T08)
- **Risk**: Low — arquivo novo isolado
- **Dependencies**: none (usa API nativa `illuminate/broadcasting` já presente no framework)

### T03 — Autorização do canal privado `private-list.{userId}`
- **Files**: `routes/channels.php` (novo), `bootstrap/app.php` (registrar `->withRouting(..., channels: ...)` conforme Laravel 12 slim bootstrap)
- **Change**: closure de canal: `Broadcast::channel('list.{userId}', fn (User $user, int $userId) => $user->id === $userId)` — escopo por usuário idêntico ao domínio (`items.user_id`, `docs/agents/domain_rules.md`). Sessão de não-dono → recusa 403 no endpoint de autenticação de canal fornecido pelo framework; nenhum evento entregue (RF-03).
- **Covers**: RF-03, CT-01
- **Tests**: `tests/Feature/Broadcast/ChannelAuthorizationTest.php` (novo) — request `POST /broadcasting/auth` com sessão do dono (200) e de outro usuário (403)
- **Risk**: Low — roteamento novo, sem tocar regras existentes
- **Dependencies**: none

### T04 — Emitir o evento nas mutações de `Index` e `Trash`
- **Files**: `app/Livewire/List/Index.php`, `app/Livewire/List/Trash.php`
- **Change**: após cada mutação persistida, emitir `ListItemMutated` com a ação correspondente: `save()` (criar e editar/merge), `toggle()`, `delete()` em `Index`; `clearAll()` e `clearSelected()` em `Trash`. Emissão APÓS a persistência, sem alterar qualquer regra de domínio — upsert upper-case, merge de quantidade, `finish`, soft delete e `whereUserId` permanecem intactos (RNF-01). `fillItensByUser` permanece a única fonte da coleção `$items`.
- **Covers**: RF-01, RF-02
- **Tests**: `tests/Feature/Livewire/List/IndexTest.php` + `tests/Feature/Livewire/List/TrashTest.php` (existentes, regressão RNF-01) + novo teste de emissão (T08)
- **Risk**: Medium — toca o núcleo de comportamento da lista; qualquer vazamento de escopo por usuário ou alteração de merge/upsert seria regressão de domínio
- **Dependencies**: T02 (o evento existe)

### T05 — Instalar e inicializar Echo no frontend
- **Files**: `package.json`/`package-lock.json` (via npm), `resources/js/bootstrap.js`
- **Change**: `npm install laravel-echo pusher-js`; em `bootstrap.js` importar `Echo` e configurar `broadcaster: 'reverb'` com `key`/`wsHost`/`wsPort`/`wssPort`/`forceTLS` lidos de `import.meta.env.VITE_REVERB_*` (FLEXIBLE — vars criadas em T01), mantendo o axios existente. `window.Echo` disponível para as views Livewire.
- **Covers**: RF-01, UI-01 (habilita cliente), RF-04 (transporte da ressincronização)
- **Tests**: `npm run build` passa; teste manual documentado (sem suite browser no repo — SPEC FLEXIBLE reconhece)
- **Risk**: Low — aditivo ao bundle JS
- **Dependencies**: T01 (variáveis `VITE_REVERB_*` existem no `.env.example`)

### T06 — Subscrever o canal e reconciliar/resync no cliente
- **Files**: `resources/views/livewire/list/index.blade.php` (script) ou `resources/js/app.js` — ponto de consumo do `window.Echo` na tela da lista
- **Change**: na tela da lista (componente Livewire `List\Index`), subscrever `window.Echo.private('list.'+userId)`; ao receber `ListItemMutated`, reconciliar chamando o próprio servidor Livewire (`$wire.fillItensByUser`-equivalente — re-executar a consulta por usuário, idempotente, sem deltas por evento — SPEC FLEXIBLE); no listener de reconexão do socket (`.connect()`/evento de reconexão do Echo), re-executar a mesma ressincronização (RF-04). Nada de endpoints novos — permanece tudo dentro do componente Livewire.
- **Covers**: RF-01, RF-02, RF-04, UI-01
- **Tests**: `npm run build` passa; verificação manual entre duas abas e PWA instalado (documentada como passo de validação, fora do gate CI — SPEC FLEXIBLE)
- **Risk**: Medium — ponto de integração JS/Livewire; erros aqui quebram a atualização em tempo real silenciosamente
- **Dependencies**: T03 (autorização existe), T04 (evento emitido), T05 (Echo inicializado)

### T07 — Teste Pest de autorização de canal (RF-03/CT-01)
- **Files**: `tests/Feature/Broadcast/ChannelAuthorizationTest.php` (novo)
- **Change**: feature test Pest com `RefreshDatabase` (`tests/Pest.php`): requisição de autorização de canal `private-list.{userIdA}` com sessão do usuário A → aceita; com sessão do usuário B → 403 e nenhum payload entregue. Segue convenção `tests/Feature/` espelhando estrutura (AGENTS.md §3), sem `withFaker` fora de factories.
- **Covers**: RF-03, CT-01
- **Tests**: o próprio arquivo — `./vendor/bin/pest --parallel --filter ChannelAuthorizationTest`
- **Risk**: Low
- **Dependencies**: T03

### T08 — Testes Pest de emissão do evento + regressão de domínio (RNF-01)
- **Files**: `tests/Feature/Livewire/List/BroadcastTest.php` (novo; nome final livre respeitando estrutura `tests/Feature/Livewire/List/`)
- **Change**: com `Event::fake([ListItemMutated::class])` (ou `Broadcast::fake()`), exercitar `save` (criar e editar/merge), `toggle`, `delete`, `clearAll`, `clearSelected` via Livewire test e assertar evento emitido com payload CT-02 (`id`, `product`, `quantity`, `finish`, `action`, `userId`) no canal privado do dono; assertar que nenhum evento é emitido para canal de outro usuário. Suite existente de `List\Index`/`List\Trash` continua passando sem alteração (RNF-01).
- **Covers**: RF-01, RF-02, CT-02, RNF-01
- **Tests**: o próprio arquivo + suite existente — `./vendor/bin/pest --parallel tests/Feature/Livewire/List`
- **Risk**: Low
- **Dependencies**: T04

## Execution Phases
| Phase | Tasks | Parallel-safe? |
|-------|-------|----------------|
| 1 — Fundações backend (infra + evento + canal) | T01, T02, T03 | Sim — arquivos disjuntos (composer/.env vs `app/Events` vs `routes/channels.php`) |
| 2 — Emissão e cliente Echo | T04, T05 | Sim — PHP (`Index`/`Trash`) vs JS (`package.json`/`bootstrap.js`); T04 depende de T02 (fase 1) |
| 3 — Integração cliente (subscrição + reconciliação + resync) | T06 | Não — único ponto de integração; depende de T03, T04, T05 |
| 4 — Testes Pest + gate CI | T07, T08 | Sim — arquivos de teste distintos; valida RF-03/CT-01 e RF-01/RF-02/CT-02/RNF-01; fecha RNF-03 (`pint --test` + `phpstan analyse` + `pest --parallel`) |

## Risks
| Risk | Blast radius | Mitigation | Rollback |
|------|-------------|------------|----------|
| Emissão do evento alterar comportamento de `save`/`toggle`/`delete`/`clear*` (RNF-01) | Regressão nas regras de domínio (upsert upper-case, merge, soft delete, `whereUserId`) | Emissão estritamente APÓS persistência, sem tocar validação nem queries; suite Pest existente como guardião (T08) | Reverter `Index.php`/`Trash.php` — evento órfão não entrega nada |
| Autorização de canal mal escopada vazar lista entre usuários | Violação de RF-03 (dado por usuário exposto) | Closure compara `$user->id === $userId`; teste dedicado T07 com dois usuários | Remover `routes/channels.php` + registro em `bootstrap/app.php` |
| `BROADCAST_CONNECTION=reverb` exigir servidor WS em ambientes que não o rodam (CI/testes) | Suite Pest falhar fora de ambiente com Reverb rodando | Guardar `broadcasting.php` default sensível; testes usam fakes (`Event::fake`/`Broadcast::fake`) e não exigem servidor WS | Voltar `.env.example` para `log` e remover `config/reverb.php` |
| PWA (`serviceworker.js`) cachear assets JS antigos e não carregar Echo | Tempo real "misteriosamente" ausente apenas no PWA instalado (UI-01) | Verificar `npm run build` + service worker não cacheia endpoints `/broadcasting/*`/WS; teste manual documentado | Reinstalar PWA / atualizar service worker |
| `composer dev` com `reverb:start` a mais tornar o ambiente local pesado | Atrito de DX local | Comando separado no concurrently (`--names=...,reverb`); SPEC FLEXIBLE sugere exatamente isso | Remover a entrada do script `dev` |

## Open Questions
- Nenhuma bloqueante. Nota: SPEC CT-01/CT-02 são declarados como "Contracts" mas são literais internos (canal `private-list.{userId}` + payload do evento) — não são superfície de API exposta; conforme política desta execução, **nenhum arquivo formal de contrato foi emitido** (`openapi.yaml`/`service.proto`/`asyncapi.yaml`).
- Verificação ponta-a-ponta entre duas abas e PWA (RF-01/UI-01) não tem suite de browser no repo (verificado — sem Dusk/Playwright): fica como teste manual documentado, fora do gate CI, como a própria SPEC FLEXIBLE antecipa.

## Assumptions
- Laravel 12 + Livewire 3 registram `routes/channels.php` via `withRouting(channels:)` no slim bootstrap (`bootstrap/app.php`) — padrão do framework para o endpoint de autenticação de canal que RF-03 requer; provider do Reverb é descoberto automaticamente via package discover. [UNVERIFIED no runtime deste plano — verificar em T01]
- `Event::fake`/`Broadcast::fake` do Pest plugin Laravel cobrem os asserts de emissão sem servidor WS real — prática padrão do framework, alinhada ao gate CI (RNF-03) que não pode depender de processo Reverb rodando. [UNVERIFIED — validar em T08]
- `import.meta.env.VITE_REVERB_*` é o mecanismo padrão do Vite (`laravel-vite-plugin` já presente em `package.json`) para injetar as variáveis no cliente Echo — usado por `resources/js/bootstrap.js` em T05. [UNVERIFIED — validar em T05/T06]
- Reconciliação por re-execução da consulta (`fillItensByUser`-equivalente) é a opção do SPEC FLEXIBLE e é idempotente — nenhum delta por evento é aplicado no cliente.