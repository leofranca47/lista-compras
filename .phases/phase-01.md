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

