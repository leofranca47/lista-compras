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
