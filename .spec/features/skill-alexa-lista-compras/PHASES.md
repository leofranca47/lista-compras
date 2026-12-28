# Phases: skill-alexa-lista-compras

Gerado por /plan a partir de PLAN.md — view executável para o ralph (global, em `~/.config/opencode/scripts/ralph.sh`). Executar com engine opencode, dashboard e seleção de modelo:

```sh
~/.config/opencode/scripts/ralph.sh --engine opencode --dashboard --model select .spec/features/skill-alexa-lista-compras/PHASES.md
```

## Phase 1: Fase A — Passport, account linking, verificação de pedido e Adicionar/Listar (gate: Echo real + composer ci)

Antes de implementar, leia:
1. `.spec/features/skill-alexa-lista-compras/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/skill-alexa-lista-compras/PLAN.md` — decomposição completa, dependências e riscos
3. `.spec/features/skill-alexa-lista-compras/openapi.yaml` — contrato de `POST /api/alexa` e da superfície OAuth2 (CT-01, CT-02)

Gate de fase: `composer ci` (`pint --test` + `phpstan analyse` + `pest --parallel`) verde e checklist manual T10 registrado antes de avançar à Phase 2.

- [ ] T01 — Migration: colunas source e original_text em items
      Arquivos: `database/migrations/2026_12_28_000001_add_source_and_original_text_to_items_table.php`, `app/Models/Item.php`
      Mudança: Adicionar `source` (string, default 'web') e `original_text` (string, nullable) a `items`; incluir ambas em `$fillable` de `Item`.
      Cobre: RF-12, RF-05
      Acceptance criteria: Migration reversível (`down` remove as colunas); `Item::create` com `source`/`original_text` persiste os valores; rows pré-existentes recebem `'web'` após migrate.
      Testes: cobertura via `tests/Feature/Services/Items/UpsertItemTest.php` (T02) e suítes Alexa (T08) sob `RefreshDatabase`.
- [ ] T02 — Serviço de domínio compartilhado: upsert/merge canônico de itens
      Arquivos: `app/Services/Items/UpsertItem.php`, `app/Livewire/List/Index.php`
      Mudança: Extrair de `List/Index::save()` a normalização `mb_strtoupper`+trim, o lookup `whereProduct`+`whereUserId` e o merge de quantidade para `UpsertItem` (aceita User, product, quantity, e opcional source/original_text/unit); serviço retorna Item + flag isNew e não emite eventos; merge nunca altera source/original_text/unit da linha existente; `List/Index::save()` delega ao serviço mantendo comportamento e broadcasts idênticos.
      Cobre: RF-05, RF-06, RF-12
      Acceptance criteria: `List/Index::save()` não contém mais o lookup/merge inline (delega a `UpsertItem`); merge soma quantidade preservando `source`/`original_text`/`unit` originais; criação por voz persiste `source='alexa'` e produto normalizado.
      Testes: `tests/Feature/Services/Items/UpsertItemTest.php` — criação com metadados, merge preserva metadados e soma quantidade, isolamento por usuário; `tests/Feature/Livewire/List/IndexTest.php` e `tests/Feature/Livewire/List/BroadcastTest.php` verdes sem edição.
- [ ] T03 — Instalar Laravel Passport: guard API, escopos, expiração de token
      Arquivos: `composer.json`, `config/auth.php`, `app/Providers/AppServiceProvider.php`, `config/passport.php`
      Mudança: `composer require laravel/passport`; migrations do Passport; criar/publicar `config/auth.php` com guard `api` driver `passport` (guard `web` intocado); escopos `lista:read`/`lista:write` via `Passport::tokensCan()` com descrições pt-BR; access token TTL 60 min, refresh token de vida longa.
      Cobre: RF-01, RNF-02, CT-02
      Acceptance criteria: Authorization code grant com client confidencial emite `access_token` + `refresh_token`; access token expira em 60 min; login web (sessão) inalterado.
      Testes: `tests/Feature/Oauth/PassportTokenTest.php` — grant completo emite tokens, token resolve o usuário dono, refresh funciona, token inválido não resolve.
- [ ] T04 — Tela de consentimento OAuth em pt-BR (UI-02)
      Arquivos: `resources/views/vendor/passport/authorize.blade.php`, `resources/views/vendor/passport/layouts/`
      Mudança: Publicar views do Passport e sobrescrever a tela de autorização com layout do app e copy pt-BR — marca, nome do client, escopos `lista:read`/`lista:write` descritos em linguagem clara, botões autorizar/negar.
      Cobre: UI-02, RF-01
      Acceptance criteria: Tela renderiza em pt-BR identificando o client e descrevendo os dois escopos; negar retorna `access_denied` no redirect; autorizar emite `code`.
      Testes: `tests/Feature/Oauth/ConsentScreenTest.php` — render pt-BR com client + escopos, negar → access_denied, autorizar → code no redirect.
- [ ] T05 — Verificação de pedido Alexa: assinatura, timestamp, applicationId
      Arquivos: `app/Services/Alexa/RequestVerifier.php`, `app/Http/Middleware/VerifyAlexaRequest.php`, `config/alexa.php`
      Mudança: `RequestVerifier` valida header `Signature` + `SignatureCertChainUrl` (URL HTTPS permitida, cadeia baixada com cache, verificação sobre o corpo bruto), `request.timestamp` dentro de 150s e `session.application.applicationId` igual ao configurado em `ALEXA_SKILL_APPLICATION_ID`; middleware fino rejeita com HTTP 400 sem envelope.
      Cobre: RF-02, RNF-01
      Acceptance criteria: Assinatura inválida, timestamp com 151s+ de diferença ou applicationId divergente → HTTP 400 sem envelope Alexa e sem mutação em `items`; requisição válida segue para o controller.
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — os três casos de rejeição → 400 sem mutação, com fixtures de certificado e `Http::fake` para a URL da cadeia.
- [ ] T06 — Construtor de respostas Alexa (envelope JSON pt-BR)
      Arquivos: `app/Services/Alexa/AlexaResponse.php`, `app/Services/Alexa/Speech.php`
      Mudança: Classe que monta o envelope `version "1.0"` com `outputSpeech` (SSML/PlainText pt-BR), `card` (Simple/LinkAccount), `reprompt` e `shouldEndSession`; strings pt-BR centralizadas em `Speech`; nunca expõe stack trace/SQL/dados de outros usuários.
      Cobre: RF-14, RF-03, RF-10, RF-11
      Acceptance criteria: Envelope sempre válido com `version: "1.0"`; `LinkAccountCard` com `type: "LinkAccount"`; `shouldEndSession: true` em Stop/Cancel e `false` em Adicionar/Help; nenhuma chave de dados internos.
      Testes: `tests/Feature/Alexa/AlexaResponseTest.php` — forma do envelope, card de vínculo, shouldEndSession por tipo, ausência de dados internos.
- [ ] T07 — Endpoint POST /api/alexa: roteamento, resolução de token e requests built-in
      Arquivos: `routes/api.php`, `bootstrap/app.php`, `app/Http/Controllers/AlexaSkillController.php`, `app/Services/Alexa/TokenResolver.php`
      Mudança: Registrar `api` em `bootstrap/app.php`; `POST /api/alexa` sob `VerifyAlexaRequest`; controller fino que lê o envelope e delega — sem accessToken → 200 + LinkAccountCard (RF-03); `TokenResolver` via Passport → token inválido/expirado = 401 sem envelope, escopo insuficiente = 403 sem envelope (RF-04); token válido despacha ao dispatcher; trata LaunchRequest (saudação), SessionEndedRequest (200 sem outputSpeech, sem log de erro), AMAZON.Help/Stop/Cancel/Fallback em pt-BR.
      Cobre: RF-03, RF-04, RF-10, RF-11, RF-14, CT-01
      Acceptance criteria: Sem token → 200 com `card.type = "LinkAccount"` e sem mutação; token inválido → 401 sem envelope; token só `lista:read` em intent de mutação → 403 sem envelope; Launch → saudação pt-BR; SessionEnded → 200 sem `outputSpeech`; Help/Stop/Cancel/Fallback → respostas pt-BR com `shouldEndSession` correto.
      Testes: `tests/Feature/Alexa/AlexaEndpointTest.php` — todos os casos acima, com tokens Passport de teste (`Passport::actingAs`).
- [ ] T08 — Intents AdicionarItemIntent e ListarItensIntent (Fase A)
      Arquivos: `app/Services/Alexa/IntentDispatcher.php`, `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `app/Services/Alexa/IntentHandlers/ListarItens.php`
      Mudança: Dispatcher roteia `intent.name` para handlers; AdicionarItem: slot item obrigatório (ausente → reprompt falado), quantidade default 1, não-inteira → inteiro ≥ 1, grava na coleção do dono do token via `UpsertItem` com `source='alexa'` + `original_text` falado; merge soma e a fala avisa; emite `ListItemMutated(action 'updated')` no canal privado do dono; confirmação fala item + quantidade. ListarItens: até 10 itens ativos `finish asc, id asc` com quantidade, restante resumido ("e mais N itens").
      Cobre: RF-05, RF-06, RF-07, RF-12, RF-13, CT-01
      Acceptance criteria: "adiciona 2 pacotes de arroz" cria/soma linha do dono do token com `source='alexa'`, `original_text` preservado e resposta falada com item+quantidade; merge em item pré-existente soma quantidade sem alterar metadados e a fala informa a soma; broadcast `action 'updated'` em `private-list.{userId}`; 13 itens na listagem → 10 nominais + "e mais 3"; ordenação `finish asc, id asc`; item de outro usuário intocado.
      Testes: `tests/Feature/Alexa/AdicionarItemIntentTest.php`, `tests/Feature/Alexa/ListarItensIntentTest.php` — casos acima espelhando as asserções de `tests/Feature/Livewire/List/BroadcastTest.php`.
- [ ] T09 — Artefatos da skill: modelo de interação pt-BR + config/env do console
      Arquivos: `resources/skill/interaction-model.json`, `.env.example`, `docs/skill/alexa-setup.md`, `config/alexa.php`
      Mudança: Criar JSON do modelo de interação pt-BR com invocação "minha lista de compras" e as 8 intents (4 custom + 4 built-in) com slots `item`/`quantidade`/`unidade`; documentar procedimento CT-02 — redirect URIs da Amazon copiadas do Alexa Developer Console para env/config, `client_id`/`client_secret`/`ALEXA_SKILL_APPLICATION_ID` apenas em env, `client_secret` nunca versionado.
      Cobre: CT-03, CT-02
      Acceptance criteria: `resources/skill/interaction-model.json` contém invocação "minha lista de compras" e todas as 8 intents com slots conforme CT-03; `.env.example` lista `ALEXA_SKILL_APPLICATION_ID` e variáveis do client da skill sem nenhum segredo real; `docs/skill/alexa-setup.md` documenta o passo "copiar do console".
      Testes: nenhum automatizado (artefato de console + config, sem comportamento runtime — justificativa no PLAN).
- [ ] T10 — Gate manual Fase A: account linking e teste em Echo real
      Arquivos: `docs/skill/alexa-e2e-checklist.md`
      Mudança: Configurar a skill no Alexa Developer Console a partir do modelo de interação, apontar endpoint `https://lista.lgfsoft.com.br/api/alexa` (HTTPS válido — RNF-05), executar account linking end-to-end (tela T04) e validar por voz no Echo real: Launch (saudação), AdicionarItem, ListarItens; registrar resultados no checklist.
      Cobre: RF-01, RF-05, RF-07, RNF-05, CT-02, CT-03
      Acceptance criteria: Checklist documenta account linking bem-sucedido e os três comandos de voz validados no Echo real; `composer ci` verde ao final da fase.
      Testes: manuais documentados no checklist; cobertura automatizada nas suítes de T07/T08.

## Phase 2: Fase B — Remover/Marcar comprado, slot unidade, dispositivos/revogação, rate limit e masking (gate: composer ci + revalidação Echo)

Antes de implementar, leia:
1. `.spec/features/skill-alexa-lista-compras/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/skill-alexa-lista-compras/PLAN.md` — decomposição completa, dependências e riscos
3. `.spec/features/skill-alexa-lista-compras/openapi.yaml` — contrato de `POST /api/alexa` (CT-01) que as novas intents estendem

Gate de fase: `composer ci` verde e revalidação por voz no Echo real (Remover, Marcar comprado, Adicionar com unidade, revogação) registrada no checklist antes de encerrar.

- [ ] T11 — Migration: coluna unit em items (Fase B)
      Arquivos: `database/migrations/2026_12_28_000002_add_unit_to_items_table.php`, `app/Models/Item.php`
      Mudança: Adicionar `unit` (string, nullable — slot unidade ausente = null) a `items` e a `$fillable` de `Item`; migration separada da Fase A para respeitar o corte de fases do SPEC.
      Cobre: RF-05, CT-03
      Acceptance criteria: Migration reversível; `Item::create` com `unit` persiste o valor; ausência persiste null.
      Testes: cobertura via `tests/Feature/Alexa/AdicionarItemIntentTest.php` (T12).
- [ ] T12 — Slot unidade no AdicionarItemIntent: persistência e fala
      Arquivos: `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `app/Services/Items/UpsertItem.php`, `resources/skill/interaction-model.json`
      Mudança: Persistir o slot `unidade` em `unit` na criação por voz (ausente → null); confirmação falada inclui a unidade ("Adicionei 2 pacotes de arroz à sua lista"); merge não altera `unit` da linha existente; incluir samples do slot `unidade` no modelo de interação.
      Cobre: RF-05, RF-06
      Acceptance criteria: Utterance com unidade persiste `unit` (ex.: 'pacote') e a fala inclui a unidade; sem unidade → `unit = null`; merge preserva o `unit` original da linha.
      Testes: `tests/Feature/Alexa/AdicionarItemIntentTest.php` (extensões) — os três casos.
- [ ] T13 — Intent RemoverItemIntent (soft delete por voz)
      Arquivos: `app/Services/Alexa/IntentHandlers/RemoverItem.php`, `app/Services/Alexa/IntentDispatcher.php`
      Mudança: Handler localiza item ativo (não soft-deletado) pelo produto normalizado na coleção do dono do token; encontrado → soft delete + confirmação falada + `ListItemMutated(action 'deleted')`; não encontrado ou só na lixeira → fala de não encontrado, sem erro e sem mutação.
      Cobre: RF-08, RF-13
      Acceptance criteria: Item existente fica com `deleted_at` preenchido após o comando e broadcast `action 'deleted'` no canal privado do dono; comando para item inexistente ou apenas na lixeira não altera `items` e responde fala de não encontrado; item de outro usuário intocado.
      Testes: `tests/Feature/Alexa/RemoverItemIntentTest.php` — casos acima.
- [ ] T14 — Intent MarcarCompradoIntent (finish true por voz)
      Arquivos: `app/Services/Alexa/IntentHandlers/MarcarComprado.php`, `app/Services/Alexa/IntentDispatcher.php`
      Mudança: Handler mapeia "comprado" para `finish = true` no item ativo do dono do token; `finish false` → true + confirmação falada + `ListItemMutated(action 'toggled')`; já comprado → confirmação idempotente informando o estado, sem alteração; inexistente → fala de não encontrado, sem erro.
      Cobre: RF-09, RF-13
      Acceptance criteria: Item pendente passa a `finish = true` com broadcast `action 'toggled'`; item já comprado mantém estado, sem nova mutação, com fala informando que já está comprado; item inexistente não altera `items` e responde fala de não encontrado.
      Testes: `tests/Feature/Alexa/MarcarCompradoIntentTest.php` — casos acima.
- [ ] T15 — Página "Dispositivos conectados / Alexa" com revogação (UI-01)
      Arquivos: `app/Livewire/User/ConnectedDevices.php`, `resources/views/livewire/user/connected-devices.blade.php`, `routes/web.php`, `resources/views/livewire/user/profile.blade.php`
      Mudança: Componente Livewire (convenções de `app/Livewire/User/Profile.php` — trait Alert/Interactions) listando tokens OAuth ativos do usuário vinculados ao client da skill (client, data de criação) com botão de revogar precedido de diálogo TallStackUI de confirmação; rota `GET /user/devices` no grupo `auth` de `routes/web.php`; link de acesso a partir do perfil.
      Cobre: UI-01, RF-04, RF-01
      Acceptance criteria: Página lista apenas tokens do usuário logado; revogar remove a entrada; requisição `POST /api/alexa` com o token revogado → 401 (falha na resolução de usuário); tokens de outro usuário nunca aparecem.
      Testes: `tests/Feature/Livewire/User/ConnectedDevicesTest.php` — listagem isolada por usuário, revogação remove entrada e invalida o token no endpoint.
- [ ] T16 — Rate limit combinado: 60/min por token + 1000/min por IP (RNF-03)
      Arquivos: `app/Providers/AppServiceProvider.php`, `routes/api.php`
      Mudança: `RateLimiter::for('alexa', ...)` custom (não `throttle:` padrão) aplicado a `POST /api/alexa`: 60 req/min por token/usuário + 1000 req/min por IP como guarda anti-DoS; excedido → 429 sem envelope; limites configuráveis em `config/alexa.php`; remover o throttle padrão do grupo `api` nesta rota.
      Cobre: RNF-03
      Acceptance criteria: 61ª requisição no mesmo minuto com o mesmo token → 429; guarda por IP exercitada com IPs distintos sobre tokens diferentes; requisições abaixo dos limites processam normalmente.
      Testes: `tests/Feature/Alexa/RateLimitTest.php` — casos acima com `RateLimiter::clear` entre casos.
- [ ] T17 — Mascaramento de access token em logs (RNF-04)
      Arquivos: `app/Services/Alexa/TokenResolver.php`, `app/Http/Controllers/AlexaSkillController.php`
      Mudança: Todo log de requisição Alexa mascara o `access_token` (primeiros 4 caracteres + comprimento); o token completo nunca entra em log; exceções na rota API não vazam stack trace/SQL na resposta (RF-14).
      Cobre: RNF-04, RF-14
      Acceptance criteria: Log de acesso/erro de requisição Alexa contém a forma mascarada e não contém o token completo; resposta de erro não inclui stack trace.
      Testes: `tests/Feature/Alexa/TokenMaskingTest.php` — inspeção do log disparado por requisição Alexa; assert de ausência do token completo e presença da forma mascarada.
- [ ] T18 — Gate final Fase B: CI + revalidação em Echo real
      Arquivos: nenhum novo (validação)
      Mudança: Rodar `composer ci` com toda a suíte verde; revalidar por voz no Echo real as pernas da Fase B (Remover, Marcar comprado, Adicionar com unidade) e a revogação na página de dispositivos (token revogado → Echo pede novo vínculo); registrar no checklist; conferir a matriz de AC do SPEC.
      Cobre: RF-05, RF-06, RF-08, RF-09, RF-12, RF-13, UI-01, RNF-03
      Acceptance criteria: `composer ci` verde (`pint --test` + `phpstan analyse` + `pest --parallel`); checklist manual da Fase B assinado com os comandos de voz e a revogação validados; matriz de AC do SPEC conferida.
      Testes: suíte completa verde + checklist manual registrado em `docs/skill/alexa-e2e-checklist.md`.