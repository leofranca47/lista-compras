# Implementation Plan

## Request Summary
- Objective: Adicionar a skill Alexa pt-BR ("minha lista de compras") ao app Lista de Compras — primeira superfície JSON API do monólito: endpoint `POST /api/alexa` com verificação de pedido Alexa, account linking OAuth2 via Laravel Passport (escopos `lista:read`/`lista:write`), intents de voz Adicionar/Listar (Fase A) e Remover/Marcar comprado + slot `unidade` + página de dispositivos com revogação + rate limit combinado (Fase B).
- Scope: in — RF-01..RF-14, UI-01, UI-02, CT-01..CT-03, RNF-01..RNF-05. Out — publicação/certificação da skill (Fatia 3), entidade Lista, integração lista nativa Alexa/IFTTT, Lambda/AWS, mudanças no PWA/serviceworker, alteração do fluxo de login web.
- Tier: complete
- Architecture references (obrigatórias, consultadas): `AGENTS.md` (seções 1–2: CI gate `composer ci`, convenções Livewire 3 + TallStackUI, testes Pest com `RefreshDatabase` em `tests/Feature/`), `docs/agents/architecture.md` ("Layer responsibilities" — `routes/` só mapeamento; `app/Http` sem lógica de feature; `app/Livewire` detém comportamento web; `app/Models` Eloquent + SoftDeletes), `docs/agents/domain_rules.md` (normalização `mb_strtoupper`, upsert/merge por (produto, usuário), soft delete, itens estritamente per-user via `whereUserId`, broadcast `ListItemMutated` no canal privado `list.{userId}`).
- Regras de layering que este plano preserva em cada tarefa:
  1. `routes/` = URL → handler + middleware, sem lógica de negócio (`docs/agents/architecture.md`).
  2. `app/Http` = validação/headers HTTP, **não** comportamento de feature → controller Alexa fino, delegando a serviços.
  3. Regras canônicas de itens (upsert/merge/normalização `mb_strtoupper`) extraídas para serviço compartilhado consumido por Livewire **e** endpoint Alexa — sem duplicar `List/Index::save()` (SPEC "Regras de arquitetura").
  4. Toda query de item escopada por `whereUserId` do dono do token (`docs/agents/domain_rules.md` "Items are strictly per-user").
  5. Toda mutação emite `ListItemMutated` no canal privado `list.{userId}` com `action` no vocabulário existente (`updated`/`toggled`/`deleted`/`cleared`).
  6. Todo comportamento novo vem com teste Pest em `tests/Feature/` espelhando a estrutura existente; gate `composer ci` (`pint --test` + `phpstan analyse` + `pest --parallel`) em ambas as fases.

## AS IS — Componentes impactados

```mermaid
flowchart LR
  U["Usuário autenticado<br/>browser session"] -->|"interação UI"| IDX["app/Livewire/List/Index.php<br/>save() / toggle() / delete()"]
  IDX -->|"mb_strtoupper(product)<br/>whereProduct + whereUserId"| ITEM["App/Models/Item<br/>SoftDeletes"]
  ITEM --> DB[("items<br/>product, quantity, finish,<br/>user_id FK, deleted_at")]
  IDX -->|"event()"| EVT["App/Events/ListItemMutated"]
  EVT -->|"broadcast"| RVB["Reverb<br/>canal privado list.userId"]
  AUTH["Auth session web<br/>LoginRequest rate-limited"] --> IDX
```

Legenda PT-BR: fatia atual do domínio de itens — todo o comportamento de upsert/merge/toggle/delete vive em `app/Livewire/List/Index.php` (verificado: linhas 40–130 para `save()`, 74–94 lookup/merge, 87–89 soma de quantidade, 124 action `'created'`, 119–126 action `'updated'`); autenticação é apenas session web (`bootstrap/app.php:8-13` registra `web`, `commands`, `channels`, `health`; sem `api.php` em `routes/`, verificado por glob). Não existe camada JSON API nem OAuth2. Nós verificados por leitura direta do código.

## TO BE — Componentes propostos

```mermaid
flowchart LR
  AZ["Amazon Alexa<br/>skill pt-BR: minha lista de compras"] -->|"POST /api/alexa<br/>Signature + accessToken"| RT["routes/api.php (novo) T07"]
  RT --> RL["RateLimiter alexa (novo) T16<br/>60/min por token + 1000/min por IP"]
  RT --> MW["VerifyAlexaRequest (novo) T05<br/>assinatura, timestamp 150s, applicationId"]
  MW -->|"400 sem envelope"| AZ
  MW --> CTRL["AlexaSkillController (novo) T07<br/>controller fino"]
  CTRL -->|"sem accessToken"| LAC["AlexaResponse (novo) T06<br/>LinkAccountCard"]
  CTRL --> RES["TokenResolver (novo) T07<br/>usuário + escopos via Passport"]
  RES -->|"401/403 sem envelope"| AZ
  RES --> DISP["IntentDispatcher (novo) T08"]
  DISP --> H1["AdicionarItem handler (novo) T08/T12"]
  DISP --> H2["ListarItens handler (novo) T08"]
  DISP --> H3["RemoverItem handler (novo) T13"]
  DISP --> H4["MarcarComprado handler (novo) T14"]
  H1 --> UPS["app/Services/Items/UpsertItem.php (novo) T02<br/>upsert/merge canônico compartilhado"]
  IDX["app/Livewire/List/Index.php (alterado) T02"] -->|"delega save()"| UPS
  UPS --> DB[("items<br/>+ source, original_text, unit")]
  H1 -->|"action updated"| EVT["App/Events/ListItemMutated"]
  H3 -->|"action deleted"| EVT
  H4 -->|"action toggled"| EVT
  EVT --> RVB["Reverb — canal privado list.userId"]
  DISP --> RESP["AlexaResponse (novo) T06<br/>envelope pt-BR"]
  RESP --> AZ
  OAUTH["Laravel Passport (novo) T03<br/>oauth/authorize + oauth/token"] --> RES
  CONSENT["views/passport authorize pt-BR (novo) T04"] --> OAUTH
  CDV["app/Livewire/User/ConnectedDevices.php (novo) T15"] -->|"revoga tokens"| OAUTH
```

Legenda PT-BR: T02 extrai o upsert/merge canônico para `app/Services/Items/UpsertItem.php` (novo) consumido pelo Livewire alterado e pelos handlers de voz; T05/T06/T07 criam verificador de pedido, construtor de respostas e o controller fino + `routes/api.php`; T08 cria o dispatcher e os handlers Adicionar/Listar; T12 estende Adicionar com o slot `unidade`→coluna `unit` (T11); T13/T14 criam Remover/Marcar comprado; T03/T04 instalam Passport e a tela de consentimento pt-BR; T15 cria a página de dispositivos com revogação; T16 o rate limiter combinado. As mutações por voz emitem `ListItemMutated` com `action` no vocabulário existente — nenhum valor novo introduzido.

## Tasks

### T01 — Migration: colunas `source` e `original_text` em `items`
- **Files**: `database/migrations/2026_12_28_000001_add_source_and_original_text_to_items_table.php` (novo), `app/Models/Item.php`
- **Change**: Nova migration adicionando `source` (string, default `'web'`) e `original_text` (string, nullable) a `items`; rows existentes recebem `'web'`. Adicionar ambas a `$fillable` em `Item`. Mantém invariantes de domínio (`docs/agents/domain_rules.md`): uma linha por (produto normalizado, usuário); metadados de origem imutáveis pós-criação são invariantes de aplicação, não de schema.
- **Covers**: RF-12 (schema), RF-05 (base de gravação)
- **Tests**: cobertura indireta via `tests/Feature/Services/Items/UpsertItemTest.php` (T02) e suítes Alexa (T08), que rodam sob `RefreshDatabase` (`tests/Pest.php`); sem teste dedicado de migration (colunas nullable/default, sem restrição nova).
- **Risk**: Low — colunas aditivas, sem alteração de colunas existentes.
- **Dependencies**: none

### T02 — Serviço de domínio compartilhado: upsert/merge canônico de itens
- **Files**: `app/Services/Items/UpsertItem.php` (novo), `app/Livewire/List/Index.php` (alterado)
- **Change**: Extrair de `List/Index::save()` (linhas 74–94) as regras canônicas — normalização `mb_strtoupper`+trim, lookup `Item::whereProduct(upper)->whereUserId(...)`, criação ou merge de quantidade — para um serviço/ação `UpsertItem` com assinatura que aceite `User`, `product`, `quantity`, e opcionalmente `source`, `original_text`, `unit`. O serviço **não** emite eventos: retorna o `Item` + flag `isNew`; quem emite `ListItemMutated` é o chamador (Livewire mantém seu código de broadcast atual intacto; handlers de voz emitem com `action` conforme RF-13). Merge soma quantidade mas **nunca** altera `source`/`original_text`/`unit` da linha existente (imutabilidade pós-criação, RF-06/RF-12). `List/Index::save()` passa a delegar ao serviço, preservando comportamento observável idêntico (inclusive `action 'created'`/`'updated'` do fluxo web, `app/Livewire/List/Index.php:119-126`). Isto realiza a regra do SPEC: lógica de domínio reutilizável entre Livewire e endpoint, sem duplicar `save()` — conforme `docs/agents/architecture.md` "Layer responsibilities" (o endpoint Alexa é fora do Livewire).
- **Covers**: RF-05 (upsert canônico), RF-06, RF-12
- **Tests**: `tests/Feature/Services/Items/UpsertItemTest.php` — cria com `source='alexa'` persiste metadados e produto normalizado; merge soma quantidade e preserva `source`/`original_text`/`unit` originais; cross-user não colide. Regressão: `tests/Feature/Livewire/List/IndexTest.php` e `tests/Feature/Livewire/List/BroadcastTest.php` existentes devem permanecer verdes **sem edição**.
- **Risk**: Medium — refactor do caminho central do fluxo web; mitigação: suíte existente (IndexTest, BroadcastTest) como rede de regressão; rollback: revert do commit (serviço novo, `save()` volta ao estado anterior).
- **Dependencies**: T01

### T03 — Instalar Laravel Passport: guard API, escopos, expiração de token
- **Files**: `composer.json`, `config/auth.php` (novo — arquivo hoje inexistente no repo, verificado), `app/Providers/AppServiceProvider.php`, `config/passport.php` (publicado)
- **Change**: `composer require laravel/passport` + migrations do Passport (`passport:install`). Criar/publicar `config/auth.php` (o repo não o possui — o app roda sobre defaults do framework) definindo o guard `api` com driver `passport` para o endpoint Alexa; o guard `web` de sessão permanece o default e intocado (login web não muda — Non-goal do SPEC). Definir escopos `lista:read` e `lista:write` via `Passport::tokensCan()` no `boot()` do `AppServiceProvider`, com labels/descrições pt-BR. Configurar `access_token` TTL 60 minutos e refresh token de vida longa (válido até revogação) conforme RNF-02.
- **Covers**: RF-01, RNF-02, CT-02 (perna servidor)
- **Tests**: `tests/Feature/Oauth/PassportTokenTest.php` — fluxo authorization code grant completo (client confidencial) emite `access_token` + `refresh_token`; token resolve o usuário dono; refresh troca token; token expirado/inválido não resolve.
- **Risk**: Medium — primeira superfície OAuth2 do app e criação de `config/auth.php` (risco de divergir dos defaults do framework); mitigação: publicar o skeleton via `php artisan config:publish auth` e alterar apenas o guard `api`; rollback: remover dependência, rota e config (nenhum fluxo web depende do guard `api`).
- **Dependencies**: none (paralelo com T01/T05/T06/T09)

### T04 — Tela de consentimento OAuth em pt-BR (UI-02)
- **Files**: `resources/views/vendor/passport/authorize.blade.php` (publicado + traduzido), eventual `resources/views/vendor/passport/layouts/` (novo)
- **Change**: Publicar as views do Passport, sobrescrever a tela de autorização com o layout do app (`<x-app-layout>`/`<x-guest-layout>`, `docs/agents/architecture.md` "resources/views") e copy pt-BR: marca do app, nome do client (skill), escopos `lista:read` ("ler sua lista de compras") e `lista:write` ("adicionar, remover e marcar itens da sua lista") em linguagem clara, botões autorizar/negar. Negar → resposta OAuth `access_denied` com redirect para a redirect URI; autorizar → segue com `code`. A tela é a única superfície do fluxo que o usuário vê — nenhuma etapa expõe a senha à Amazon (RF-01).
- **Covers**: UI-02, RF-01 (etapa de consentimento)
- **Tests**: `tests/Feature/Oauth/ConsentScreenTest.php` — tela renderiza em pt-BR identificando client e descrevendo os dois escopos; negar produz `access_denied`; autorizar emite `code` (assert no redirect).
- **Risk**: Low
- **Dependencies**: T03

### T05 — Verificação de pedido Alexa: assinatura, timestamp, applicationId
- **Files**: `app/Services/Alexa/RequestVerifier.php` (novo), `app/Http/Middleware/VerifyAlexaRequest.php` (novo), `config/alexa.php` (novo — `application_id` lido de `ALEXA_SKILL_APPLICATION_ID` no env)
- **Change**: Objeto dedicado `RequestVerifier` (+ middleware fino que o invoca, mantendo `app/Http` sem lógica de feature): validar header `Signature` + `SignatureCertChainUrl` (URL HTTPS permitida, download da cadeia, verificação criptográfica da assinatura sobre o corpo bruto da requisição, com cache da cadeia de certificados), frescura do `request.timestamp` com tolerância máxima de 150s (RNF-01) e igualdade do `session.application.applicationId` com o ID da skill configurado. Qualquer divergência → HTTP 400 **sem** envelope Alexa, sem mutação em `items` e sem processar a intent (RF-02).
- **Covers**: RF-02, RNF-01
- **Tests**: `tests/Feature/Alexa/RequestVerificationTest.php` — assinatura inválida → 400; timestamp 151s+ no passado/futuro → 400; `applicationId` divergente → 400; nenhuma mutação em `items` nos três casos; verificador com fixtures de certificado e `Http::fake` para `SignatureCertChainUrl`.
- **Risk**: Medium — verificação criptográfica é o perímetro de segurança do endpoint; mitigação: testes com fixtures de cadeia válida/inválida e allowlist de URL do certificado; rollback: middleware isolado, removível sem tocar o domínio.
- **Dependencies**: none (paralelo com T01/T03/T06/T09)

### T06 — Construtor de respostas Alexa (envelope JSON pt-BR)
- **Files**: `app/Services/Alexa/AlexaResponse.php` (novo), `app/Services/Alexa/Speech.php` (novo — strings pt-BR centralizadas, padrão de `app/Livewire/List/Index.php:198-213`)
- **Change**: Classe que monta o envelope de resposta Alexa: `version: "1.0"`, `response.outputSpeech` (SSML ou PlainText, sempre pt-BR), `response.card` (Simple quando aplicável; `LinkAccountCard` para RF-03), `response.shouldEndSession` conforme tipo de request/intent, `reprompt` quando aplicável. Helpers para saudação (RF-10), ajuda/despedida/não compreensão (RF-11), confirmações com item/quantidade/unidade (RF-05) e resumo de lista (RF-07). Nunca inclui stack trace, SQL ou dados de outros usuários (RF-14).
- **Covers**: RF-14, RF-03 (card de vínculo), RF-10, RF-11 (blocos de fala)
- **Tests**: `tests/Feature/Alexa/AlexaResponseTest.php` — envelope válido com `version "1.0"`; `LinkAccountCard` com `type: "LinkAccount"`; `shouldEndSession` true em Stop/Cancel e false em Adicionar/Help; nenhuma chave de dados internos.
- **Risk**: Low
- **Dependencies**: none (paralelo com T01/T03/T05/T09)

### T07 — Endpoint `POST /api/alexa`: roteamento, resolução de token e requests built-in
- **Files**: `routes/api.php` (novo), `bootstrap/app.php` (alterado — registrar `api: __DIR__.'/../routes/api.php'`), `app/Http/Controllers/AlexaSkillController.php` (novo), `app/Services/Alexa/TokenResolver.php` (novo)
- **Change**: Primeira rota JSON API do app: `routes/api.php` mapeia `POST /api/alexa` (mapeamento puro, sem lógica — `docs/agents/architecture.md`) sob middleware `VerifyAlexaRequest` (T05); registrar o arquivo em `bootstrap/app.php`. Controller **fino** (`app/Http` sem comportamento de feature): lê envelope, resolve token. `TokenResolver` via Passport: sem `context.System.user.accessToken` → HTTP 200 com envelope Alexa + `LinkAccountCard` e mensagem pt-BR de vínculo, sem processar intent (RF-03); token inválido/expirado → HTTP 401 sem envelope (RF-04); token válido sem escopo exigido → HTTP 403 sem envelope (RF-04). Token válido → despacha para o dispatcher (T08). Trata também, nesta task, os requests built-in: `LaunchRequest` → saudação pt-BR com ações possíveis; `SessionEndedRequest` → 200 sem `outputSpeech`, sem log de erro (RF-10); `AMAZON.HelpIntent`/`StopIntent`/`CancelIntent`/`FallbackIntent` → respostas pt-BR apropriadas (Stop/Cancel com `shouldEndSession: true`) (RF-11).
- **Covers**: RF-03, RF-04, RF-10, RF-11, RF-14, CT-01
- **Tests**: `tests/Feature/Alexa/AlexaEndpointTest.php` — sem token → 200 + `LinkAccountCard`, sem mutação; token inválido → 401 sem envelope; token apenas `lista:read` em intent de mutação → 403 sem envelope; `LaunchRequest` → saudação; `SessionEndedRequest` → 200 sem `outputSpeech` e sem erro em log; Help/Stop/Cancel/Fallback → respostas pt-BR não vazias, Stop/Cancel com `shouldEndSession: true`. Tokens de teste emitidos pelo Passport de T03 (`Passport::actingAs($user, ['lista:read'])` e variantes).
- **Risk**: Medium — primeira rota API, mudança em `bootstrap/app.php` (blast: bootstrap global do app); mitigação: grupo de rotas isolado, guard `api` separado, fluxo web intocado; rollback: remover entrada `api:` do `withRouting` + arquivo.
- **Dependencies**: T03, T05, T06

### T08 — Intents `AdicionarItemIntent` e `ListarItensIntent` (Fase A)
- **Files**: `app/Services/Alexa/IntentDispatcher.php` (novo), `app/Services/Alexa/IntentHandlers/AdicionarItem.php` (novo), `app/Services/Alexa/IntentHandlers/ListarItens.php` (novo)
- **Change**: Dispatcher invocado pelo controller: roteia `request.intent.name` para o handler (comportamento em `app/Services`, não em `app/Http`). **AdicionarItem**: slot `item` obrigatório (ausente → reprompt falado), `quantidade` opcional default 1, valor não-inteiro rejeitado/arredondado para inteiro ≥ 1 antes da gravação; grava na coleção do **dono do token** via `UpsertItem` (T02) com `source='alexa'` e `original_text` = texto falado original do slot; item pré-existente ativo → merge soma quantidade e a resposta falada avisa que o item já existia e a quantidade foi somada; emite `ListItemMutated(action: 'updated')` no canal privado do dono; confirmação falada contém item e quantidade ("Adicionei 2 unidades de arroz à sua lista"). **ListarItens**: lê em pt-BR no máximo os 10 primeiros itens ativos (não soft-deletados) do dono, ordenados por `finish` asc, `id` asc, incluindo quantidade de cada; restante resumido ("e mais N itens"); ≤ 10 itens → menciona todos sem resumo. Escopos: leitura exige `lista:read`; mutação exige `lista:read`+`lista:write` (resolução em T07).
- **Covers**: RF-05 (exceto `unit` — Fase B), RF-06, RF-07, RF-12 (perna voz), RF-13 (perna adicionar/somar), CT-01
- **Tests**: `tests/Feature/Alexa/AdicionarItemIntentTest.php` — cria item com token válido, `quantity` resultante, `source='alexa'`, `original_text` preservado, resposta com item+quantidade; utterance sem unidade persiste `unit = null` (após T12: com unidade persiste); merge soma e avisa na fala, `source`/`original_text` imutáveis; broadcast `ListItemMutated` `action 'updated'` no `private-list.{userId}` do dono (espelhar asserções de `tests/Feature/Livewire/List/BroadcastTest.php`); quantidade default 1 e não-inteira → inteiro ≥ 1; item de outro usuário intocado. `tests/Feature/Alexa/ListarItensIntentTest.php` — 13 itens → 10 nominais com quantidade + "e mais 3"; ordenação `finish asc, id asc`; ≤ 10 → todos sem resumo.
- **Risk**: Medium — interação merge voz↔web sobre as regras canônicas; mitigação: `UpsertItem` único ponto de gravação + testes de broadcast espelhando a suíte existente.
- **Dependencies**: T02, T07

### T09 — Artefatos da skill: modelo de interação pt-BR + config/env do console
- **Files**: `resources/skill/interaction-model.json` (novo — fonte de verdade do CT-03 no repo), `.env.example` (alterado), `docs/skill/alexa-setup.md` (novo — procedimento), `config/alexa.php` (com T05)
- **Change**: Criar o JSON do modelo de interação pt-BR: invocação customizada fixada **"minha lista de compras"** (decisão Q-11); intents `AdicionarItemIntent` (slots: `item` `AMAZON.SearchQuery` obrigatório, `quantidade` `AMAZON.NUMBER` opcional, `unidade` customido kg/pacote/caixa/litro/dúzia opcional), `ListarItensIntent`, `RemoverItemIntent` (slot `item`), `MarcarCompradoIntent` (slot `item`), `AMAZON.HelpIntent`, `AMAZON.StopIntent`, `AMAZON.CancelIntent`, `AMAZON.FallbackIntent`. Documentar em `docs/skill/alexa-setup.md` o procedimento CT-02: criar client confidencial Passport com as redirect URIs da Amazon **copiadas do Alexa Developer Console** (pitangui/layla/etc. — não verificáveis neste repo), `client_id`/`client_secret` apenas em env (`PASSPORT_SKILL_*`, `ALEXA_SKILL_APPLICATION_ID`), `client_secret` nunca versionado. Tarefa documental/configuracional, sem comportamento runtime novo — justificativa explícita para pular RED→GREEN (harness global, regra 6).
- **Covers**: CT-03, CT-02 (perna procedural)
- **Tests**: nenhum teste automatizado (artefato de console + config); validação manual ocorre no gate T10.
- **Risk**: Low
- **Dependencies**: none (paralelo com T01/T03/T05/T06)

### T10 — Gate manual Fase A: account linking e teste em Echo real
- **Files**: `docs/skill/alexa-e2e-checklist.md` (novo — protocolo manual documentado)
- **Change**: Executar e registrar o teste de ponta a ponta no **Echo real do próprio desenvolvedor** (marco entre as fases, SPEC "Fases de entrega"): configurar a skill no Alexa Developer Console a partir de `resources/skill/interaction-model.json`, cadastrar o endpoint `https://lista.lgfsoft.com.br/api/alexa` (HTTPS com certificado válido — RNF-05), vincular conta (account linking end-to-end via tela de consentimento T04), e validar por voz: saudação do Launch, AdicionarItem ("adiciona 2 pacotes de arroz" — sem unidade na Fase A), ListarItens. Documentar resultados no checklist. **Gate de saída da Fase A**: `composer ci` (`pint --test` + `phpstan analyse` + `pest --parallel`) verde + checklist assinado.
- **Covers**: RF-01 (e2e), RF-05, RF-07 (pernas e2e), RNF-05, CT-02 (validação manual), CT-03 (console)
- **Tests**: manual (checklist documentado); cobertura automatizada fica nas suítes de T07/T08.
- **Risk**: Low — procedural; dependência de ambiente prod (HTTPS, console).
- **Dependencies**: T04, T08, T09

### T11 — Migration: coluna `unit` em `items` (Fase B)
- **Files**: `database/migrations/2026_12_28_000002_add_unit_to_items_table.php` (novo), `app/Models/Item.php`
- **Change**: Adicionar coluna `unit` (string, nullable — slot `unidade` ausente = null) a `items` e ao `$fillable` de `Item`. Migration separada da Fase A (T01) para respeitar o corte de fases do SPEC ("Fase B = ... unidade/coluna unit").
- **Covers**: RF-05 (coluna `unit`), CT-03
- **Tests**: cobertura via `tests/Feature/Alexa/AdicionarItemIntentTest.php` (T12).
- **Risk**: Low — coluna aditiva nullable.
- **Dependencies**: T01 (ordem de migrations)

### T12 — Slot `unidade` no `AdicionarItemIntent`: persistência e fala
- **Files**: `app/Services/Alexa/IntentHandlers/AdicionarItem.php` (alterado), `app/Services/Items/UpsertItem.php` (alterado — aceita `unit` na criação), `resources/skill/interaction-model.json` (alterado — incluir samples do slot `unidade`)
- **Change**: Persistir o valor do slot `unidade` em `unit` (ausente → null) na criação de linha nova por voz; confirmação falada inclui a unidade quando informada ("Adicionei 2 pacotes de arroz à sua lista"). Merge (item pré-existente) **não** altera `unit` da linha existente (metadados imutáveis pós-criação, RF-06/RF-12).
- **Covers**: RF-05 (unit), RF-06 (imutabilidade de `unit` no merge)
- **Tests**: `tests/Feature/Alexa/AdicionarItemIntentTest.php` (extensões) — utterance com unidade persiste `unit='pacote'` e fala inclui "pacotes"; sem unidade → `unit = null`; merge preserva `unit` original da linha.
- **Risk**: Low
- **Dependencies**: T08, T11

### T13 — Intent `RemoverItemIntent` (soft delete por voz)
- **Files**: `app/Services/Alexa/IntentHandlers/RemoverItem.php` (novo), `app/Services/Alexa/IntentDispatcher.php` (alterado)
- **Change**: Localizar item ativo (não soft-deletado) pelo produto normalizado (`mb_strtoupper`+trim) **na coleção do dono do token** (`whereUserId` — `docs/agents/domain_rules.md`); encontrado → soft delete (regra de deleção do domínio, `Item` SoftDeletes) + confirmação falada + `ListItemMutated(action: 'deleted')` no canal privado do dono; não encontrado **ou presente apenas na lixeira** → resposta falada de não encontrado, sem erro e sem mutação (Q-09: item na lixeira conta como inexistente; re-adicionar pós-delete cria linha nova, paridade com o web).
- **Covers**: RF-08, RF-13 (perna remover)
- **Tests**: `tests/Feature/Alexa/RemoverItemIntentTest.php` — item existente fica com `deleted_at` preenchido + broadcast `'deleted'` + fala de confirmação; item inexistente → sem mutação, fala de não encontrado; item só na lixeira → idem inexistente; item de outro usuário intocado.
- **Risk**: Low
- **Dependencies**: T07 (infra dispatcher/controller — criada em T08)

### T14 — Intent `MarcarCompradoIntent` (`finish = true` por voz)
- **Files**: `app/Services/Alexa/IntentHandlers/MarcarComprado.php` (novo), `app/Services/Alexa/IntentDispatcher.php` (alterado)
- **Change**: Mapear "comprado" para o estado existente `finish` (`database/migrations/2025_07_10_070548_create_items_table.php:14`): item ativo do dono do token com `finish = false` → `update(['finish' => true])` + confirmação falada + `ListItemMutated(action: 'toggled')`; item já com `finish = true` → confirmação idempotente informando que já está comprado, sem alteração e sem erro; item inexistente (ou só na lixeira) → fala de não encontrado, sem erro.
- **Covers**: RF-09, RF-13 (perna marcar comprado)
- **Tests**: `tests/Feature/Alexa/MarcarCompradoIntentTest.php` — `finish` false→true + broadcast `'toggled'`; já comprado → idempotente, sem segunda mutação, fala informa estado; inexistente → sem mutação, fala de não encontrado.
- **Risk**: Low
- **Dependencies**: T07 (infra dispatcher — criada em T08)

### T15 — Página "Dispositivos conectados / Alexa" com revogação (UI-01)
- **Files**: `app/Livewire/User/ConnectedDevices.php` (novo), `resources/views/livewire/user/connected-devices.blade.php` (novo), `routes/web.php` (alterado — rota `GET /user/devices` sob o grupo `auth`), `resources/views/livewire/user/profile.blade.php` (alterado — link de acesso)
- **Change**: Componente Livewire seguindo as convenções de `app/Livewire/User/Profile.php` (namespace `App\Livewire\User`, trait `Alert`/`Interactions` TallStackUI): lista os tokens OAuth ativos do usuário logado vinculados ao client da skill (identificação do client, data de criação) e um botão de revogar por token com diálogo de confirmação (TallStackUI question dialog, padrão de `List/Index::confirmDelete`); revogar remove o token; a próxima requisição Alexa com aquele `access_token` falha na resolução de usuário (401, RF-04) e a entrada sai da listagem. Rota em `routes/web.php` dentro do grupo `auth` existente (mapeamento puro).
- **Covers**: UI-01, RF-04 (efeito da revogação), RF-01 (manutenção do vínculo sob controle do usuário)
- **Tests**: `tests/Feature/Livewire/User/ConnectedDevicesTest.php` — página lista apenas tokens do usuário logado (tokens de outro usuário não aparecem); revogar remove a entrada; requisição `POST /api/alexa` com o token revogado → 401.
- **Risk**: Medium — superfície de autenticação (revogação de tokens); mitigação: escopo estrito por usuário logado + teste de isolamento cross-user; rollback: componente e rota isolados, removíveis.
- **Dependencies**: T03, T07

### T16 — Rate limit combinado: 60/min por token + 1000/min por IP (RNF-03)
- **Files**: `app/Providers/AppServiceProvider.php` (alterado — `RateLimiter::for('alexa', ...)`), `routes/api.php` (alterado)
- **Change**: Rate limiter **custom** (não `throttle:` padrão, decisão Q-02/RNF-03) nomeado `alexa`, aplicado à rota `POST /api/alexa`: duas condições simultâneas — 60 req/min por token/usuário (todo fluxo de voz legítimo cabe) e 1000 req/min por IP como guarda anti-DoS (IPs de egress da Amazon são compartilhados). Excedido → HTTP 429 sem envelope Alexa. Não usar o `throttle` padrão do grupo `api` (remover/substituir o padrão do grupo na rota). Limites configuráveis via `config/alexa.php`.
- **Covers**: RNF-03
- **Tests**: `tests/Feature/Alexa/RateLimitTest.php` — 61ª requisição no mesmo minuto com o mesmo token → 429; guarda por IP exercitada com IPs distintos sobre tokens diferentes; `RateLimiter::clear` entre casos para evitar flakiness.
- **Risk**: Medium — limite por token pode atingir fluxo legítimo se mal calibrado + testes de rate limit propensos a flakiness; mitigação: limites em config/env (ajuste sem deploy de código), limpeza de limiter nos testes; rollback: remover middleware da rota.
- **Dependencies**: T07

### T17 — Mascaramento de access token em logs (RNF-04)
- **Files**: `app/Services/Alexa/TokenResolver.php` (alterado), `app/Http/Controllers/AlexaSkillController.php` (alterado)
- **Change**: Qualquer linha de log de requisição Alexa (acesso, erro, auditoria) mascara o `access_token` — primeiros 4 caracteres + comprimento (ex.: `abcd…(len 64)`); o token completo nunca entra em log. Garantir que exceções na rota API não vazem stack trace/SQL na resposta (RF-14) — handler devolve envelope/erro limpo.
- **Covers**: RNF-04, RF-14 (perna logs)
- **Tests**: `tests/Feature/Alexa/TokenMaskingTest.php` — requisição que dispara log de acesso/erro; `Log::shouldReceive`/inspeção do canal: log contém a forma mascarada e **não** contém o token completo.
- **Risk**: Low
- **Dependencies**: T07

### T18 — Gate final Fase B: CI + revalidação em Echo real
- **Files**: nenhum novo (tarefa de validação)
- **Change**: Rodar o gate completo `composer ci` (`pint --test` + `phpstan analyse` + `pest --parallel`) com toda a suíte Alexa/OAuth/Livewire verde; revalidar por voz no Echo real as pernas da Fase B (Remover, Marcar comprado, Adicionar com unidade — "adiciona 2 pacotes de arroz") e a revogação na página de dispositivos (token revogado → Echo pede novo vínculo); registrar no checklist `docs/skill/alexa-e2e-checklist.md`. Confere a matriz de AC do SPEC (todas as linhas RF/UI/CT/RNF).
- **Covers**: validação transversal de RF-05..RF-09, RF-12, RF-13, UI-01, RNF-03
- **Tests**: suíte completa verde (`./vendor/bin/pest --parallel`); checklist manual da Fase B assinado.
- **Risk**: Low
- **Dependencies**: T11, T12, T13, T14, T15, T16, T17

## Execution Phases
| Phase | Tasks | Parallel-safe? |
|-------|-------|----------------|
| 1 — Fase A: Passport + account linking + verificação de pedido + Adicionar/Listar (gate: Echo real + `composer ci`) | T01, T02, T03, T04, T05, T06, T07, T08, T09, T10 | Parcial — T01/T03/T05/T06/T09 paralelos entre si; sequencial: T02→T01, T04→T03, T07→T03+T05+T06, T08→T02+T07, T10→T04+T08+T09 |
| 2 — Fase B: Remover/Marcar comprado + `unit` + dispositivos/revogação + rate limit + masking (gate: `composer ci` + revalidação Echo) | T11, T12, T13, T14, T15, T16, T17, T18 | Parcial — T11/T15/T16/T17 paralelos entre si; sequencial: T12→T11+T08, T13/T14→T08 (infra dispatcher), T18→T11..T17 |

## Contracts emitted
| Artifact | Path | RFs covered | Compatibility |
|---|---|---|---|
| openapi.yaml (OpenAPI 3.1 — `POST /api/alexa` + superfície OAuth2 Passport) | `.spec/features/skill-alexa-lista-compras/openapi.yaml` | RF-02, RF-03, RF-04, RF-10, RF-11, RF-14, RF-01 (OAuth), RNF-01, RNF-02, RNF-03 (429), CT-01, CT-02, UI-02 | Compatível — nenhum contrato pré-existente no repo (glob por `openapi*/asyncapi*` sem resultados; `docs/agents/api_contracts.md` registra "No JSON/REST API" no AS IS) |
| CT-03 — modelo de interação | **não emitido como contrato formal** (artefato do Alexa Developer Console) | CT-03, RF-05 (slots) | Fonte de verdade no repo: `resources/skill/interaction-model.json` (tarefa T09); documentado no openapi via enums de `intent.name` e slots |

## Risks
| Risk | Blast radius | Mitigation | Rollback |
|------|-------------|------------|----------|
| Refactor de `List/Index::save()` (T02) quebra fluxo web | Alto — caminho central do app | Suíte existente (IndexTest, BroadcastTest) como rede de regressão sem edição; serviço novo, retorno (Item, isNew) preserva contrato do componente | Revert do commit — `save()` volta ao código inline |
| Primeira rota API + `config/auth.php` novo (T03/T07) | Alto — bootstrap global e auth | Guard `api` separado do guard `web` default; fluxo web intocado; publicar skeleton oficial do config em vez de escrever do zero | Remover `api:` do `withRouting`, rota e guard; app volta a ser web-only |
| Verificação criptográfica de assinatura Alexa com falha silenciosa (T05) | Alto — perímetro de segurança do endpoint | Testes com fixtures de cadeia válida/inválida + `Http::fake`; allowlist de `SignatureCertChainUrl` HTTPS; rejeição fail-closed (400) | Middleware isolado e removível sem tocar domínio |
| Rate limit 60/min por token atingindo fluxo legítimo (T16) | Médio — skill responde 429 na voz | Limites em `config/alexa.php`/env (ajuste sem deploy); SPEC/Q-02 confirmam que o fluxo legítimo cabe em 60/min | Remover middleware da rota |
| Testes de rate limit e OAuth flaky sob `pest --parallel` | Médio — CI instável | `RateLimiter::clear` por teste; chaves de limiter determinísticas; suítes isoladas por `RefreshDatabase` | Marcar suíte com ajuste de chave/limpar estado |
| Passo procedural do console Amazon (redirect URIs, applicationId) desconfigurado | Médio — account linking falha em produção | T09 documenta o passo "copiar do console"; T10 gate manual em Echo real valida o vínculo antes da Fase B | Reconfigurar client Passport via env/artisan sem mudança de código |
| Migration em produção travando `items` (T01/T11) | Baixo — colunas aditivas nullable/default | Migrations pequenas e separadas por fase | `migrate:rollback` da migration específica |

## Open Questions
- Nenhuma bloqueante (11 decisões do clarifier incorporadas no SPEC v1.1). Uma observação de rastreio: o SPEC fixa voz→`action 'updated'` para adicionar/somar (Q-10), mas o fluxo web hoje emite `'created'` para linha nova (`app/Livewire/List/Index.php:124`) — o vocabulário de broadcast para consumidores passa a ser `created|updated|toggled|deleted|cleared` no web e `updated|deleted|toggled` na voz. O plano segue o SPEC (voz sempre `'updated'`, nenhum valor novo introduzido); apenas registrar que clientes do canal `list.{userId}` verão `'updated'` onde o web emite `'created'`. Impacto: apenas documentação de consumidores.

## Assumptions
- `config/auth.php` será criado/publicado em T03 via skeleton (`php artisan config:publish auth`) alterando apenas o guard `api` — o arquivo não existe no repo hoje (verificado por glob; apenas `reverb/livewire/permission/laravelpwa`). [UNVERIFIED] o comando `config:publish` existe nesta instalação do Laravel 12 — fallback documentado: copiar o skeleton do framework.
- A resposta de rate limit excedido é HTTP 429 sem envelope Alexa — o SPEC define os limites (RNF-03) mas não o código; 429 é o padrão HTTP para throttling e adicionado ao openapi.yaml com rastreio RNF-03.
- `ListarItensIntent` sobre lista vazia responde fala pt-BR ("sua lista está vazia") — caso de borda não explicitado no RF-07, inferido por completude da intent; risco mínimo.
- Testes de assinatura Alexa usarão fixtures de certificado + `Http::fake` para `SignatureCertChainUrl` (a verificação real contra a Amazon não é reproduzível em CI).
- `Passport::actingAs($user, ['lista:read', 'lista:write'])` é a via de emissão de token nos testes de feature — padrão documentado do Passport. [UNVERIFIED] na versão a instalar; ajustar no momento da implementação (T07/T08).
- Slots `quantidade` não-inteiros são arredondados/rejeitados para inteiro ≥ 1 antes de chegar ao `UpsertItem` (RF-05); a decisão exata arredondar vs. rejeitar é da implementação, com teste cobrindo ambos os caminhos aceitáveis.