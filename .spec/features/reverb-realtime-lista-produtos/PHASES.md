# Phases: reverb-realtime-lista-produtos

Gerado por /plan a partir de PLAN.md — view executável para `./ralph.sh .spec/features/reverb-realtime-lista-produtos/PHASES.md`.

## Phase 1: Fundações backend (infra Reverb + evento + canal privado)

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T01 — Instalar Laravel Reverb e trocar o broadcaster
      Arquivos: `composer.json`, `config/reverb.php`, `.env.example`, `composer.json` scripts.dev
      Mudança: `composer require laravel/reverb`; publicar config; `.env.example:36` `BROADCAST_CONNECTION=log` → `reverb`; adicionar `REVERB_APP_ID/KEY/SECRET/HOST/PORT` + `VITE_REVERB_*`; adicionar `php artisan reverb:start` ao script `composer dev`
      Cobre: RF-05, RNF-02
      Acceptance criteria: `BROADCAST_CONNECTION=reverb` em `.env.example`; bloco `REVERB_*`/`VITE_REVERB_*` presente; script `dev` roda `reverb:start`; nenhuma credencial de push-as-a-service de terceiro no repo
      Testes: `./vendor/bin/pest --parallel` — suite existente passa com broadcaster reverb
- [ ] T02 — Criar evento `ListItemMutated` (payload CT-02)
      Arquivos: `app/Events/ListItemMutated.php`
      Mudança: evento implements `ShouldBroadcast`, `broadcastOn()` → `PrivateChannel('list.'.$userId)`, payload público `id`, `product`, `quantity`, `finish`, `action`, `userId`
      Cobre: RF-01, RF-02, CT-02
      Acceptance criteria: classe emite em canal privado `private-list.{userId}` com todos os campos do payload CT-02; sem lógica de domínio no evento
      Testes: `tests/Feature/Events/` — assert de payload/canal (consolidado na fase 4)
- [ ] T03 — Autorização do canal privado `private-list.{userId}`
      Arquivos: `routes/channels.php`, `bootstrap/app.php`
      Mudança: registrar `channels:` no `withRouting`; closure `Broadcast::channel('list.{userId}', fn (User $user, int $userId) => $user->id === $userId)`
      Cobre: RF-03, CT-01
      Acceptance criteria: autenticação de canal com sessão do dono é aceita; com sessão de outro usuário é recusada com 403; nenhum evento entregue a não-dono
      Testes: `tests/Feature/Broadcast/ChannelAuthorizationTest.php` — 200 dono / 403 outro usuário

## Phase 2: Emissão do evento e cliente Echo

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T04 — Emitir o evento nas mutações de `Index` e `Trash`
      Arquivos: `app/Livewire/List/Index.php`, `app/Livewire/List/Trash.php`
      Mudança: emitir `ListItemMutated` após persistir `save` (criar/editar/merge), `toggle`, `delete` em `Index` e `clearAll`/`clearSelected` em `Trash`, sem alterar upsert upper-case, merge, soft delete, `whereUserId`, validação pt-BR
      Cobre: RF-01, RF-02
      Acceptance criteria: cada mutação persistida emite exatamente um evento com a ação correspondente; nenhuma regra de domínio alterada (suite `List\Index`/`List\Trash` passa inalterada)
      Testes: `tests/Feature/Livewire/List/` — regressão suite existente + emissão na fase 4
- [ ] T05 — Instalar e inicializar Echo no frontend
      Arquivos: `package.json`, `resources/js/bootstrap.js`
      Mudança: `npm install laravel-echo pusher-js`; em `bootstrap.js` configurar `Echo` com `broadcaster: 'reverb'` e `import.meta.env.VITE_REVERB_*`, mantendo o axios existente
      Cobre: RF-01, UI-01, RF-04 (transporte)
      Acceptance criteria: `window.Echo` configurado com broadcaster reverb lendo `VITE_REVERB_*`; `npm run build` passa
      Testes: `npm run build` — build sem erro

## Phase 3: Integração cliente (subscrição + reconciliação + resync)

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T06 — Subscrever o canal e reconciliar/resync no cliente
      Arquivos: `resources/views/livewire/list/index.blade.php` (ou `resources/js/app.js`)
      Mudança: subscrever `window.Echo.private('list.'+userId)`; ao receber `ListItemMutated`, reconciliar re-executando a consulta por usuário via servidor Livewire (idempotente, sem deltas); no listener de reconexão do socket, ressincronizar o estado completo; nenhum endpoint HTTP novo
      Cobre: RF-01, RF-02, RF-04, UI-01
      Acceptance criteria: mutação em um cliente reflete no outro sem recarga manual (web e PWA); após queda/retomada do socket a lista exibida == estado persistido em `items`
      Testes: `npm run build` + teste manual documentado entre duas abas e PWA instalado (fora do gate CI)

## Phase 4: Testes Pest + gate CI

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T07 — Teste Pest de autorização de canal (RF-03/CT-01)
      Arquivos: `tests/Feature/Broadcast/ChannelAuthorizationTest.php`
      Mudança: feature test Pest com `RefreshDatabase` — request de autenticação de canal `private-list.{userIdA}` com sessão do dono A aceita; com sessão do usuário B recusada com 403
      Cobre: RF-03, CT-01
      Acceptance criteria: teste passa em `./vendor/bin/pest --parallel --filter ChannelAuthorizationTest` cobrindo 200 dono / 403 não-dono
      Testes: `tests/Feature/Broadcast/ChannelAuthorizationTest.php` — dono autorizado, não-dono 403
- [ ] T08 — Testes Pest de emissão do evento + regressão de domínio (RNF-01)
      Arquivos: `tests/Feature/Livewire/List/BroadcastTest.php`
      Mudança: com `Event::fake([ListItemMutated::class])`, exercitar `save` (criar/editar/merge), `toggle`, `delete`, `clearAll`, `clearSelected` e assertar evento emitido com payload CT-02 no canal privado do dono; nenhum evento para canal de outro usuário; suite existente passa sem alteração de comportamento
      Cobre: RF-01, RF-02, CT-02, RNF-01
      Acceptance criteria: asserts de emissão+payload passam; suite `tests/Feature/Livewire/List` inalterada passa; gate CI `./vendor/bin/pint --test && ./vendor/bin/phpstan analyse && ./vendor/bin/pest --parallel` verde (RNF-03)
      Testes: `tests/Feature/Livewire/List/BroadcastTest.php` + suite existente `tests/Feature/Livewire/List/`