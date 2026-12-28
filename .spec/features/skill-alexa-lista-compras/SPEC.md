# SPEC: skill-alexa-lista-compras

## Metadata
- Source: developer description via /plan
- Service: lista-compras (monólito Laravel 12 + Livewire 3, `lista.lgfsoft.com.br`)
- Tier: complete
- Version: 1.1
- Clarified: 2026-12-28 (11 questions resolved via clarifier)
- Architecture references: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md`

## Context

O app é um monólito Laravel 12 onde praticamente todo comportamento vive em componentes Livewire 3 (`app/Livewire/`), sem camada HTTP JSON API — `bootstrap/app.php:8-13` registra apenas rotas `web`, `commands`, `channels` e `health`, e `routes/` não contém `api.php` (verificado). O domínio atual é uma coleção **plana de itens por usuário** (`items.user_id` FK, sem entidade Lista — `database/migrations/2025_07_10_070548_create_items_table.php:10-19`), com produto canonicamente normalizado por `mb_strtoupper` (`app/Livewire/List/Index.php:47,74,82,92`), merge de quantidade por (produto upper-cased, user) em `List/Index::save()` (`app/Livewire/List/Index.php:74-94`), soft deletes (`app/Models/Item.php`), roles Spatie `user`/`admin` e broadcast `ListItemMutated` no canal privado `list.{userId}` (`app/Events/ListItemMutated.php:23-26`).

A feature adiciona a primeira superfície JSON API do app: um endpoint `POST /api/alexa` consumido pela Amazon (skill custom pt-BR), com account linking OAuth2 via **Laravel Passport** (`laravel/passport` não está presente em `composer.json` — verificado; será a primeira superfície OAuth2/api do app). Cada usuário vincula a própria conta Amazon à sua conta do app, sem compartilhar senha com a Amazon, e manipula sua própria lista de itens por voz.

**Regras de arquitetura que este SPEC respeita** (fontes: `AGENTS.md` seções 1–2, `docs/agents/architecture.md` "Layer responsibilities"):
- `routes/` mapeia URL → handler e aplica middleware; não contém lógica de negócio.
- `app/Http` é responsável por validação/headers HTTP, **não** por comportamento de feature.
- `app/Livewire` detém o comportamento de feature da interface web — o endpoint Alexa é fora do Livewire; a lógica de domínio de itens (upperset/merge/normalização) precisa ficar **reutilizável** entre Livewire e o novo endpoint, sem duplicar as regras de `List/Index::save()`.
- `app/Models` detém Eloquent + SoftDeletes; toda query de itens é escopada por `whereUserId` (`docs/agents/domain_rules.md` "Items are strictly per-user").
- Toda mutação de item emite `ListItemMutated` no canal privado `list.{userId}` (`docs/agents/domain_rules.md` "Broadcast").

**Discrepâncias de domínio (resolvidas pelo desenvolvedor em 2026-12-28)**: a descrição fala em "lista ativa/padrão do usuário", mas o domínio não possui entidade Lista — **decisão confirmada**: a feature opera sobre a **coleção única de itens do usuário** (o que hoje é a tela `/list`), sem entidade Lista. A descrição sugere normalização em minúsculas, mas o domínio canoniza com `mb_strtoupper` — **decisão confirmada**: prevalece a regra existente do domínio (`mb_strtoupper` + trim); a UI web continua exibindo o `product` canônico, e o `original_text` preservado destina-se apenas a suporte/logs, sem papel na exibição.

## AS IS — Estado atual

```mermaid
flowchart LR
  U["Usuário autenticado<br/>browser session"] -->|"interação UI"| IDX["app/Livewire/List/Index.php<br/>save() / toggle() / delete()"]
  IDX -->|"mb_strtoupper(product)<br/>whereUserId lookup"| ITEM["App/Models/Item<br/>SoftDeletes"]
  ITEM --> DB[("items<br/>product, quantity, finish,<br/>user_id FK, deleted_at")]
  IDX -->|"event()"| EVT["App/Events/ListItemMutated"]
  EVT -->|"broadcast"| RVB["Reverb<br/>canal privado list.userId"]
```

Legenda PT-BR: fatia atual do domínio de itens — todo o comportamento vive em `app/Livewire/List/Index.php`, com normalização `mb_strtoupper` e merge de quantidade por (produto, usuário). Cada mutação emite `ListItemMutated` no canal privado do dono. Não existe superfície JSON API nem camada OAuth2.

## TO BE — Estado proposto

```mermaid
sequenceDiagram
  participant E as Echo - app Alexa
  participant AZ as Amazon Alexa - skill pt-BR
  participant EP as NEW_EndpointAlexa POST /api/alexa
  participant VF as NEW_VerificacaoPedidoAlexa
  participant PP as NEW_Passport OAuth2
  participant SV as NEW_ServicoItensVoz
  participant DB as items - coleção por usuário
  participant BC as ListItemMutated - canal privado

  E->>AZ: comando de voz pt-BR
  AZ->>EP: IntentRequest assinado + accessToken
  EP->>VF: validar assinatura, timestamp 150s, applicationId
  VF-->>EP: valido ou rejeitado
  EP->>PP: resolver usuario e escopos lista:read lista:write
  PP-->>EP: User dono do token
  EP->>SV: despachar intent
  SV->>DB: upsert + merge quantidade<br/>source=alexa e texto original novo
  SV->>BC: event ListItemMutated
  SV-->>EP: confirmacao falada pt-BR
  EP-->>AZ: JSON outputSpeech + shouldEndSession
  AZ-->>E: resposta falada
```

Legenda PT-BR: novos elementos `NEW_EndpointAlexa`, `NEW_VerificacaoPedidoAlexa`, `NEW_Passport OAuth2` e `NEW_ServicoItensVoz` realizam RF-01 a RF-06 e RF-14 (endpoint, verificação de pedido, account linking OAuth2 e dispatch); a gravação em `items` com `source=alexa` e texto original preservado realiza RF-12, o broadcast em `ListItemMutated` realiza RF-13, e a resposta `outputSpeech` pt-BR realiza RF-14. As colunas `source`, `original_text` e `unit` são novas na tabela `items` (RF-05, RF-12).

## Scope
- **In**: Account linking OAuth2 Authorization Code Grant via Passport (escopos `lista:read`, `lista:write`); endpoint `POST /api/alexa` com verificação de pedido Alexa (assinatura, timestamp, `applicationId`); intents Adicionar/Listar/Remover/MarcarComprado + Launch/SessionEnded/Help/Stop/Cancel/Fallback; slot `unidade` persistido em nova coluna `unit` (string, nullable) de `items`; registro de origem `source = 'alexa'` com texto original; página de dispositivos conectados com revogação; rate limit (60 req/min por token + 1000 req/min por IP) e mascaramento de token em logs; modelo de interação pt-BR com invocação fixada "minha lista de compras" (artefato do console Amazon).
- **Fases de entrega**: **Fase A** = Fatia 1 da descrição (Passport + account linking + Adicionar/Listar + teste em Echo real do próprio desenvolvedor); **Fase B** = Fatia 2 (Remover/Marcar comprado + slot `unidade`/coluna `unit` + página de dispositivos conectados com revogação). O planejamento deve respeitar essa ordem, com o teste em Echo real como marco entre as fases.
- **Out**: Publicação/certificação da skill na loja Amazon e programa beta com testadores (Fatia 3 da descrição); entidade Lista/múltiplas listas por usuário; integração com lista nativa da Alexa, IFTTT ou webhooks; Lambda/AWS; mudanças no app PWA/serviceworker; alteração do fluxo de login web existente.

## RIGID (Non-Negotiable)

### Functional Requirements

- RF-01 [State-Driven]: Quando o usuário inicia o vínculo no app Alexa, o sistema **deve** executar o fluxo OAuth 2.0 Authorization Code Grant com Laravel Passport como servidor de autorização, com escopos `lista:read` e `lista:write`, sem que a senha do usuário seja transmitida ou exibida para a Amazon.
  - AC: Com um client confidencial da skill registrado no Passport, o fluxo `oauth/authorize` → login → consentimento → redirect com `code` → troca em `oauth/token` retorna `access_token` + `refresh_token` válidos; nenhuma etapa expõe a senha do usuário à Amazon.
- RF-02 [Event-Driven]: Quando o endpoint `POST /api/alexa` recebe uma requisição, o sistema **deve** verificar a assinatura (`Signature` + `SignatureCertChainUrl`), a frescura do timestamp (tolerância máxima de 150 segundos, padrão documentado da Alexa) e a igualdade do `applicationId` com o da skill registrada, e **deve** rejeitar qualquer divergência sem processar a intent.
  - AC: Requisição com assinatura inválida, timestamp fora da tolerância de 150s, ou `applicationId` divergente recebe resposta de erro sem mutação em `items` e sem resposta de intent.
- RF-03 [Conditional]: Quando a requisição Alexa não contém `context.System.user.accessToken`, o sistema **deve** responder com card de vínculo de conta (LinkAccountCard) e mensagem em pt-BR instruindo vincular a conta no app Alexa, sem processar a intent.
  - AC: Requisição sem `accessToken` retorna JSON Alexa com card de vínculo e não altera `items`.
- RF-04 [Event-Driven]: Quando a requisição Alexa contém `accessToken`, o sistema **deve** resolver o usuário dono do token via Passport e validar que o token concede o escopo exigido pela intent (`lista:read` para leitura; `lista:read` + `lista:write` para mutação), e **deve** rejeitar token inválido, expirado ou com escopo insuficiente.
  - AC: Token válido com escopos corretos processa a intent contra a coleção de itens do dono do token (não de outro usuário); token inválido/expirado recebe HTTP 401 e token com escopo insuficiente recebe HTTP 403 (CT-01), ambos sem envelope Alexa e sem mutação em `items`.
- RF-05 [Event-Driven]: Quando o usuário dispara `AdicionarItemIntent` com slot `item` (obrigatório), `quantidade` (opcional, default 1) e `unidade` (opcional), o sistema **deve** gravar o item na coleção de itens do usuário do token, seguindo o upsert canônico existente (produto normalizado via `mb_strtoupper` para deduplicação, verificado em `app/Livewire/List/Index.php:47,74,82,92`), persistir o slot `unidade` na nova coluna `unit` (string, nullable — ausente = null) e **deve** responder com confirmação falada em pt-BR contendo item e quantidade, incluindo a unidade quando informada (ex.: "Adicionei 2 pacotes de arroz à sua lista"). O `quantity` persistido é sempre inteiro ≥ 1 (coluna integer, regra de domínio): slot `quantidade` não-inteira é rejeitada/arredondada para inteiro ≥ 1 antes da gravação.
  - AC: Utterance "adiciona 2 pacotes de arroz" cria (ou soma a) linha em `items` do usuário do token com `quantity` resultante, `unit = 'pacote'`, `source = 'alexa'` e texto original preservado, e a resposta falada contém item, quantidade e unidade em pt-BR; utterance sem unidade persiste `unit = null`; utterance com quantidade não-inteira resulta em `quantity` inteira ≥ 1 persistida.
- RF-06 [State-Driven]: Quando o item de `AdicionarItemIntent` já existe na coleção ativa (não soft-deletada) do usuário, o sistema **deve** somar a quantidade nova à existente (merge canônico de `List/Index::save()`, verificado em `app/Livewire/List/Index.php:87-89`) e **deve** avisar na resposta falada que o item já existia e a quantidade foi somada. O merge **não deve** alterar `source`, `original_text` nem `unit` da linha existente (metadados de origem imutáveis pós-criação — ver RF-12).
  - AC: Item pré-existente com `quantity = 1` + comando "adiciona 2" resulta em `quantity = 3` na mesma linha (sem linha duplicada para o mesmo produto normalizado), e a resposta falada informa a soma; `source`, `original_text` e `unit` da linha permanecem inalterados pelo merge.
- RF-07 [Event-Driven]: Quando o usuário dispara `ListarItensIntent`, o sistema **deve** ler em voz alta, em pt-BR, no máximo os 10 primeiros itens da coleção ativa (não soft-deletada) do usuário, ordenados por `finish` asc (pendentes primeiro) e `id` asc (ordem de criação), incluindo a quantidade de cada item, e **deve** resumir o restante ("e mais N itens").
  - AC: Coleção com 13 itens gera resposta que menciona 10 itens nominalmente (com quantidade) e termina com resumo dos 3 restantes; coleção com ≤ 10 itens menciona todos, sem resumo; a ordenação é sempre `finish asc, id asc` (itens pendentes antes de comprados, ordem de criação dentro de cada grupo).
- RF-08 [Event-Driven]: Quando o usuário dispara `RemoverItemIntent` com slot `item`, o sistema **deve** aplicar soft delete no item correspondente da coleção do usuário (regra de deleção do domínio, `app/Models/Item.php` SoftDeletes) e **deve** responder com confirmação falada; item inexistente **ou presente apenas na lixeira** (soft-deletado) gera resposta falada de não encontrado, sem erro.
  - AC: Item existente fica com `deleted_at` preenchido após o comando; comando para item inexistente ou que esteja apenas na lixeira não altera `items` e retorna resposta falada de não encontrado.
- RF-09 [Event-Driven]: Quando o usuário dispara `MarcarCompradoIntent` com slot `item`, o sistema **deve** alternar o flag `finish` do item correspondente para `true` (mapeando o conceito "comprado" para o estado `finish` existente, `database/migrations/2025_07_10_070548_create_items_table.php:14`) e **deve** responder com confirmação falada; item já com `finish = true` recebe confirmação idempotente informando que já está comprado, sem erro e sem alteração; item inexistente gera resposta falada de não encontrado, sem erro.
  - AC: Item com `finish = false` passa a `finish = true` após o comando, com resposta falada de confirmação; item já comprado mantém `finish = true` e recebe resposta falada informando o estado; item inexistente gera resposta falada de não encontrado, sem erro.
- RF-10 [State-Driven]: Quando o sistema recebe `LaunchRequest`, **deve** responder com saudação em pt-BR descrevendo as ações possíveis; quando recebe `SessionEndedRequest`, **deve** encerrar a sessão sem resposta falada e sem registrar erro.
  - AC: `LaunchRequest` retorna `outputSpeech` de saudação; `SessionEndedRequest` retorna resposta sem `outputSpeech` e sem log de erro.
- RF-11 [State-Driven]: Quando o sistema recebe `IntentRequest` de `AMAZON.HelpIntent`, `AMAZON.StopIntent`, `AMAZON.CancelIntent` ou `AMAZON.FallbackIntent`, **deve** responder adequadamente em pt-BR (Help explica as ações; Stop/Cancel encerram com despedida e `shouldEndSession = true`; Fallback indica não compreensão e repete as ações possíveis).
  - AC: Cada uma das 4 intents obrigatórias produz resposta pt-BR não vazia e apropriada ao tipo (ajuda, despedida, despedida, não compreensão, respectivamente).
- RF-12 [State-Driven]: Quando um item é criado por voz, o sistema **deve** registrar a origem (`source = 'alexa'`) e o texto original falado pelo usuário, mantendo o produto canonicamente normalizado (`mb_strtoupper` + trim, regra existente do domínio) para deduplicação. Itens criados pela interface web continuam com origem distinta (ex.: `source = 'web'`). Metadados de origem (`source`, `original_text`) são **imutáveis pós-criação**: um merge por voz (RF-06) soma a quantidade mas preserva a origem registrada na criação da linha. O `original_text` preservado destina-se a suporte/logs — a UI web continua exibindo o `product` canônico.
  - AC: Item criado por voz persiste `source = 'alexa'` e o texto falado original; deduplicação por voz contra item criado pela web com o mesmo produto normalizado ocorre na mesma linha de `items` e, após o merge, a linha permanece com `source = 'web'` e o `original_text` da criação web, apenas com `quantity` somada.
- RF-13 [Event-Driven]: Quando uma mutação de item é realizada por voz (adicionar/somar, remover, marcar comprado), o sistema **deve** emitir `ListItemMutated` no canal privado `list.{userId}` do dono do token, preservando o contrato de broadcast existente (`app/Events/ListItemMutated.php:23-26`). Os valores de `action` reutilizam exatamente o vocabulário existente (`'updated'`, `'toggled'`, `'deleted'`, `'cleared'` — `app/Livewire/List/Index.php:65,150,173`, `app/Livewire/List/Trash.php:37,66`): adicionar/somar por voz → `'updated'`; remover → `'deleted'`; marcar comprado → `'toggled'`. Nenhum valor novo de `action` é introduzido.
  - AC: Cada mutação por voz dispara o evento no canal privado do usuário correto, com payload `{id, product, quantity, finish, action, userId}` e `action` no vocabulário existente (`updated`/`deleted`/`toggled`).
- RF-14 [Unwanted]: Quando o endpoint responde a qualquer request Alexa, o sistema **não deve** expor detalhes internos (stack traces, SQL, identificadores de outros usuários) na resposta, e **deve** responder sempre no envelope JSON da Alexa (`outputSpeech` em pt-BR, `shouldEndSession` conforme o tipo de request/intent).
  - AC: Todas as respostas de intents/requests tratados são JSON válido do envelope Alexa, sem chave com stack trace ou dados internos.

### UI Requirements

- UI-01 [State-Driven]: Quando o usuário autenticado acessa a área "Dispositivos conectados / Alexa" no perfil, o sistema **deve** exibir os tokens/sessões OAuth ativos vinculados à Alexa (com identificação do client e data de criação) e um botão para revogar cada token, com confirmação antes da revogação.
  - AC: Página acessível a partir do perfil lista tokens do client da skill com botão de revogar; revogar um token faz a próxima requisição Alexa com esse `access_token` falhar na resolução de usuário (RF-04) e remove a entrada da listagem.
- UI-02 [State-Driven]: Quando o usuário chega à tela de consentimento do OAuth (account linking), o sistema **deve** exibir a tela em pt-BR com a marca do app, nome do client (skill), escopos `lista:read` e `lista:write` e suas descrições em linguagem clara, com botões autorizar/negar.
  - AC: A tela de consentimento renderiza em pt-BR, identifica o client e descreve os dois escopos; negar retorna erro de access denied ao fluxo OAuth; autorizar prossegue com o `code`.

### Contracts

- CT-01: `POST /api/alexa` (novo, sem CSRF, fora do Livewire): corpo = envelope Alexa request (`version`, `session`, `context.System.user.accessToken`, `request` com `type`, `timestamp`, `requestId`, `intent.name`, `intent.slots`); headers `Signature` e `SignatureCertChainUrl`. Respostas: envelope Alexa (`version: "1.0"`, `response.outputSpeech` pt-BR SSML/plain, `response.card` quando aplicável — inclusive LinkAccountCard de RF-03, `response.shouldEndSession`) com **HTTP 200** para todo request assinado e verificado, inclusive erros semânticos (tratados como fala) e token ausente (RF-03, LinkAccountCard). Códigos de erro HTTP, **sem** envelope Alexa: **400** para falha de verificação de assinatura/timestamp/`applicationId` (RF-02); **401** para access token inválido ou expirado (a Amazon re-prompt de vínculo); **403** para token válido com escopo insuficiente (RF-04).
- CT-02: Superfície OAuth2 (Passport, novo): `GET /oauth/authorize` (authorization code grant, tela UI-02), `POST /oauth/token` (troca de code e refresh), escopos `lista:read` e `lista:write`, client confidencial da skill com redirect URIs da Amazon. As 3 redirect URIs (`https://pitangui.amazon.com/...`, `https://layla.amazon.com/...` etc.) existem apenas no Alexa Developer Console e não são verificáveis neste repositório — **decisão (procedural)**: as URIs são configuradas via env/config na implementação, com step explícito "copiar do console" e teste manual documentado (account linking executado no simulador do console e em Echo real na Fase A); `client_id` e `client_secret` do client Passport vivem em env — o `client_secret` nunca é versionado no repositório.
- CT-03: Modelo de interação da skill (artefato JSON do Alexa Developer Console, pt-BR): invocação customizada fixada: **"minha lista de compras"** (distinta da lista nativa da Alexa, decidida no SPEC para evitar decisão em tempo de implementação); intents `AdicionarItemIntent` (slots: `item` customizado/`AMAZON.SearchQuery` obrigatório, `quantidade` `AMAZON.NUMBER` opcional, `unidade` customizado kg/pacote/caixa/litro/dúzia opcional), `ListarItensIntent`, `RemoverItemIntent` (slot `item`), `MarcarCompradoIntent` (slot `item`), `AMAZON.HelpIntent`, `AMAZON.StopIntent`, `AMAZON.CancelIntent`, `AMAZON.FallbackIntent`. O slot `unidade` persiste na nova coluna `unit` (string nullable) de `items` (RF-05); `quantity` permanece integer ≥ 1 (valor não-inteiro é rejeitado/arredondado para inteiro ≥ 1).

### Non-Functional Requirements

- RNF-01: Requisições Alexa com timestamp fora da tolerância de 150 segundos da hora corrente do servidor **devem** ser descartadas (padrão de certificação Amazon — verificado em documentação oficial Alexa "Check the request timestamp").
- RNF-02: Access token OAuth **deve** expirar em 60 minutos; refresh token **deve** ter vida longa suficiente para renovação automática pela Amazon durante a vigência do vínculo (permanecer válido até revogação pelo usuário).
- RNF-03: `POST /api/alexa` **deve** ter rate limit duplo, configurado no nível de rota via rate limiter custom (não `throttle:` padrão): **60 requests/minuto por token/usuário** (todo fluxo de voz legítimo cabe) e **1000 requests/minuto por IP** como guarda anti-DoS (IPs de egress da Amazon são compartilhados entre usuários — o limite por IP é guarda de abuso, não de usuário individual).
- RNF-04: Logs da aplicação **não devem** conter `access_token` completo — qualquer log de requisição Alexa **deve** mascarar o token (ex.: primeiros 4 caracteres + comprimento).
- RNF-05: O endpoint `POST /api/alexa` **deve** ser servido exclusivamente sobre HTTPS com certificado válido (o domínio `lista.lgfsoft.com.br` já é HTTPS público; a Alexa exige cadeia de certificado válida para o endpoint da skill).

## FLEXIBLE (Implementation Suggestions)

- **Nova camada de serviço**: extrair a lógica de upsert/merge/normalização de `app/Livewire/List/Index.php::save()` para um serviço de domínio compartilhado (ex.: `app/Services/Items/` ou Action class) consumido tanto pelo Livewire quanto pelo endpoint Alexa — evita duplicar as regras canônicas. O endpoint em si pode ser um controller fino em `app/Http/Controllers/` delegando ao serviço (mantém `routes/` como puro mapeamento e `app/Http` sem lógica de feature, conforme `docs/agents/architecture.md` "Layer responsibilities").
- **Verificação de pedido Alexa**: middleware ou objeto dedicado (ex.: `app/Http/Middleware/VerifyAlexaRequest.php`) validando `Signature`/`SignatureCertChainUrl`/timestamp/`applicationId`, com o `applicationId` da skill em config/env.
- **Passport**: `laravel/passport` via Composer; guard `api` com driver `passport` em `config/auth.php`; client confidencial criado via artisan/console com as redirect URIs do console Amazon lidas de env/config (nunca hardcoded; `client_secret` apenas em env); tela de consentimento sobre as views do Passport publicadas e traduzidas para pt-BR com o layout do app (`<x-app-layout>`).
- **Schema**: nova migration em `items` adicionando coluna `source` (string, default `'web'`), coluna de texto original (ex.: `original_text` string nullable) e coluna `unit` (string nullable) para o slot `unidade` — decisões de nome/tipo a cargo do planejamento; manter os invariantes de domínio (uma linha por produto normalizado + usuário; `quantity` integer ≥ 1; `source`/`original_text` imutáveis pós-criação).
- **Página de dispositivos**: componente Livewire em `app/Livewire/User/` (ex.: `ConnectedDevices.php`), rota autenticada sob o grupo `auth` de `routes/web.php`, usando dialogs TallStackUI (trait `Interactions`) para confirmação de revogação — consistente com as convenções observadas em `app/Livewire/User/Profile.php`.
- **Rate limit**: rate limiter custom (não `throttle:` padrão) sobre `/api/alexa`, implementando 60 req/min por token/usuário + 1000 req/min por IP (RNF-03).
- **Respostas Alexa**: classe/objeto de resposta que monta o envelope JSON (`outputSpeech`, `card`, `shouldEndSession`) por intent, mantendo as falas em pt-BR centralizadas (similar ao padrão de mensagens pt-BR de `app/Livewire/List/Index.php:198-213`).
- **Testes**: Pest em `tests/Feature/` — suite para verificação de pedido (assinatura/timestamp/applicationId), dispatch de intents contra token Passport de teste, e revogação na página de dispositivos, espelhando `tests/Feature/Broadcast/ChannelAuthorizationTest.php` para o RF-13.

## Acceptance Criteria Summary

| ID | Criterion | Testable? |
|----|-----------|-----------|
| RF-01 | OAuth2 Authorization Code Grant via Passport, escopos `lista:read`/`lista:write`, senha nunca exposta à Amazon | Sim |
| RF-02 | Assinatura/timestamp (150s)/`applicationId` verificados; divergência rejeitada sem processar | Sim |
| RF-03 | Sem `accessToken` → card de vínculo de conta, sem mutação | Sim |
| RF-04 | Usuário resolvido pelo token com escopo validado; token inválido/sem escopo rejeitado | Sim |
| RF-05 | `AdicionarItemIntent` grava item na coleção do dono do token com unidade em `unit`, `quantity` inteira ≥ 1, e confirmação falada com item/quantidade/unidade | Sim |
| RF-06 | Item existente soma quantidade (merge canônico) e resposta avisa a soma; `source`/`original_text`/`unit` imutáveis no merge | Sim |
| RF-07 | `ListarItensIntent` lê até 10 itens (`finish asc, id asc`, com quantidade) e resume o restante | Sim |
| RF-08 | `RemoverItemIntent` soft delete + confirmação; inexistente ou só na lixeira → falado sem erro | Sim |
| RF-09 | `MarcarCompradoIntent` alterna `finish` para true + confirmação (idempotente se já comprado); inexistente → falado sem erro | Sim |
| RF-10 | `LaunchRequest` saudação; `SessionEndedRequest` encerra sem erro | Sim |
| RF-11 | Help/Stop/Cancel/Fallback respondem adequadamente em pt-BR | Sim |
| RF-12 | `source = 'alexa'`, produto normalizado (`mb_strtoupper`), texto original preservado; metadados de origem imutáveis pós-criação | Sim |
| RF-13 | Mutação por voz emite `ListItemMutated` no canal privado do dono, `action` no vocabulário existente (`updated`/`deleted`/`toggled`) | Sim |
| RF-14 | Respostas sempre no envelope JSON Alexa, sem dados internos | Sim |
| UI-01 | Página "Dispositivos conectados / Alexa" com revogação funcional | Sim |
| UI-02 | Tela de consentimento OAuth em pt-BR com marca e escopos descritos | Sim |
| CT-01 | Contrato do envelope request/response de `POST /api/alexa` com códigos definidos (200 envelope; 400 assinatura; 401 token inválido/expirado; 403 escopo) | Sim |
| CT-02 | Contrato OAuth2 (authorize/token, escopos, redirect URIs via env/config com step "copiar do console"; `client_secret` só em env) | Sim (URIs procedurais) |
| CT-03 | Modelo de interação pt-BR (invocação fixada "minha lista de compras"; `unidade` → coluna `unit`) | Sim |
| RNF-01 | Tolerância de timestamp ≤ 150s | Sim |
| RNF-02 | Access token 60 min, refresh longo | Sim |
| RNF-03 | Rate limit: 60 req/min por token + 1000 req/min por IP (rate limiter custom) | Sim |
| RNF-04 | Logs mascaram `access_token` | Sim |
| RNF-05 | HTTPS com certificado válido | Sim |

## Distribution by Repo

Single-repo (`lista-compras`): todas as RFs, UIs e Contracts residem neste repositório. O modelo de interação (CT-03) é um artefato de configuração externo no Alexa Developer Console, mas sua fonte de verdade e manutenção acompanham este repo.