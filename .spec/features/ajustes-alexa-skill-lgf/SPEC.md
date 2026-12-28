# SPEC: ajustes-alexa-skill-lgf

## Metadata
- Source: developer description via /plan (confirmed input `.spec/features/ajustes-alexa-skill-lgf/.handoff/confirmed-input.md`)
- Service: lista-compras (monólito Laravel 12 + Livewire 3)
- Tier: standard
- Version: 1.1
- Architecture references: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md`

## Context

A superfície Alexa **já está implementada e coberta por 9 arquivos de teste** em `tests/Feature/Alexa/`: endpoint `POST /api/alexa` (verificado em `routes/api.php:6`), middleware `VerifyAlexaRequest` (assinatura, cadeia de certificados, timestamp ±150 s, `applicationId` via `hash_equals`), account linking Passport (guard `api`, escopos `lista:read`/`lista:write`), dispatcher + 4 intent handlers, e persistência via `app/Services/Items/UpsertItem.php` com `source`/`original_text`/`unit` (migrations `2026_12_28_000001` e `2026_12_28_000002`).

A skill real foi criada no console da Amazon com dados que divergem do implementado:

| Aspecto | Hoje (AS IS) | Skill real (TO BE) |
|---|---|---|
| Invocação | `minha lista de compras` (`resources/skill/interaction-model.json:4`) | `minha lista l. g. f.` |
| Skill ID | env `ALEXA_SKILL_APPLICATION_ID` (`config/alexa.php:15`, `.env.example:83`) | env `ALEXA_SKILL_ID` (rename puro da var antiga — RF-04) |
| Slots de `AdicionarItemIntent` | `item` + `quantidade` (AMAZON.NUMBER) + `unidade` (LISTA_UNIDADE) (`interaction-model.json:8-26`, lidos em `app/Services/Alexa/IntentHandlers/AdicionarItem.php:37-38`) | somente `item` (AMAZON.SearchQuery) |
| Quantidade/unidade | chegam como slots distintos | extraídas do texto do slot `item` (dígito ou número por extenso; unidade opcional) |
| Nome do client OAuth | default `Skill Alexa Minha Lista de Compras` (`config/alexa.php:55`, `.env.example:84`) | `Alexa Lista de Compras LGF` |

Motivação: a Amazon **não aceita slot de texto livre (AMAZON.SearchQuery) junto com outros slots na mesma frase**; portanto `quantidade` e `unidade` deixam de existir como slots e passam a ser derivadas do texto. Ex.: "adiciona 2 pacotes de arroz" → slot `item = "2 pacotes de arroz"` → backend extrai `quantity=2`, `unit=pacote`, `product=arroz`.

Este SPEC é um **DELTA**: o que muda vs. o que é regressão a preservar está delimitado em cada requisito e no Scope.

Regras de arquitetura impostas pelas referências (`docs/agents/architecture.md` §Layer responsibilities; `AGENTS.md` §2):
- **Serviços (`app/Services/Alexa/`) são donos da lógica de intent** — handlers retornam arrays/`Item`, nunca respostas HTTP; extração de quantidade/unidade do texto pertence à camada de serviços, não ao controller.
- **HTTP layer (`app/Http/`) só faz parsing/verificação/status codes** — sem lógica de intent ou persistência.
- **Toda mudança de comportamento vem com teste Pest** em `tests/Feature/` espelhando a estrutura existente (`AGENTS.md` §3), e o gate `composer ci` (Pint + PHPStan + Pest) deve passar (`AGENTS.md` §Never).
- **Persistência de item passa pelo caminho compartilhado** `UpsertItem` (merge por produto normalizado, `source`, `original_text`, `unit`) — domínio em `docs/agents/domain_rules.md` §Item upsert and merge.
- **`docs/agents/*.md` não pode ser editado** (propriedade do pipeline ai-context); docs de skill ficam em `docs/skill/`.

## AS IS — Estado atual

```mermaid
flowchart LR
  AZ["Amazon Alexa<br/>invocação: minha lista de compras"] -->|"POST /api/alexa<br/>slots item, quantidade, unidade"| MW["VerifyAlexaRequest + throttle:alexa"]
  MW --> CO["AlexaSkillController"]
  CO --> TR["TokenResolver<br/>Passport guard api, escopos"]
  CO --> DI["IntentDispatcher"]
  DI --> HA["IntentHandlers/AdicionarItem"]
  HA -->|"lê slots quantidade + unidade<br/>parseQuantity numérico"| UP["UpsertItem"]
  UP --> DB[("items<br/>source, original_text, unit")]
  HA --> SP["Speech<br/>textos citam lista de compras"]
```

Fluxo atual do slice Alexa: a requisição assinada passa por `VerifyAlexaRequest` (com `applicationId` vindo de `ALEXA_SKILL_APPLICATION_ID`), e o handler `AdicionarItem` lê três slots distintos (`item`, `quantidade`, `unidade`), com `parseQuantity` que só aceita dígitos. Os textos de `Speech.php` referenciam "lista de compras" e o modelo de interção fixa a invocação antiga.

## TO BE — Estado proposto

```mermaid
flowchart LR
  AZ["Amazon Alexa<br/>invocação: minha lista l. g. f. (alterado)"] -->|"POST /api/alexa<br/>somente slot item"| MW["VerifyAlexaRequest + throttle:alexa<br/>applicationId via ALEXA_SKILL_ID (alterado)"]
  MW --> CO["AlexaSkillController"]
  CO --> TR["TokenResolver<br/>Passport guard api, escopos"]
  CO --> DI["IntentDispatcher"]
  DI --> HA["IntentHandlers/AdicionarItem (alterado)"]
  HA --> EX["NEW_QuantityUnitExtractor<br/>extrai dígito/extenso + unidade (novo)"]
  EX --> HA
  HA --> UP["UpsertItem<br/>product, quantity, unit separados"]
  UP --> DB[("items<br/>source, original_text, unit")]
  HA --> SP["Speech (alterado)<br/>textos citam minha lista l. g. f."]
  IM["resources/skill/interaction-model.json (alterado)<br/>slot único item, sem LISTA_UNIDADE"] -.-> AZ
```

Legenda PT-BR: o nó `NEW_QuantityUnitExtractor` (novo, RF-02/RF-03) extrai quantidade e unidade do texto do slot único `item`; o nó `AdicionarItem` (alterado, RF-02) deixa de ler os slots `quantidade`/`unidade` e passa a usar o extrator, persistindo via `UpsertItem` (RF-02, regressão RF-06). `VerifyAlexaRequest` (alterado, RF-04) passa a comparar o `applicationId` contra `ALEXA_SKILL_ID`; `Speech` (alterado, RF-01) e o modelo de interação (alterado, RF-07) adotam a invocação "minha lista l. g. f." com slot único. `TokenResolver`, `IntentDispatcher` e `UpsertItem` permanecem inalterados (regressão RF-05/RF-06).

## Scope
- **In** (delta):
  - Troca de invocação para "minha lista l. g. f." em textos de fala (`app/Services/Alexa/Speech.php`), no modelo de interação (`resources/skill/interaction-model.json`) e no nome/default do client OAuth (`config/alexa.php`, `.env.example`).
  - `AdicionarItemIntent` com somente o slot `item`; extração de quantidade (dígito ou número por extenso) e unidade (vocabulário fixo) do texto; defaults (sem quantidade → 1; sem unidade → null).
  - Env var do Skill ID: rename puro `ALEXA_SKILL_APPLICATION_ID` → `ALEXA_SKILL_ID` (RF-04); o `.env` do servidor de produção deve ser atualizado antes de habilitar o deploy (runbook — RF-09).
  - Regeneração do modelo de interação (sem slots `quantidade`/`unidade`, sem tipo `LISTA_UNIDADE`).
  - Testes: extração (dígito e extenso), adição válida via slot único; atualização dos testes existentes que alimentam slots removidos.
  - Docs de procedimento pós-deploy em `docs/skill/`.
  - Relatório de entrega (arquivos alterados, env vars novas sem valores, comandos de servidor) — RF-10.
- **In** (regressão a preservar, sem alteração de comportamento):
  - Verificação de assinatura/certificado/timestamp em toda requisição; LinkAccount sem token; resolução de usuário + escopos + isolamento por dono do token; `source = 'alexa'`; rate limit duplo; merge por produto normalizado via `UpsertItem`.
- **Out**: Novas intents; mudanças nos handlers `ListarItens`, `RemoverItem`, `MarcarComprado` (exceto textos de `Speech` que citam a invocação antiga); mudanças no fluxo OAuth/Passport além do nome do client; alteração do endpoint `POST /api/alexa` ou dos rate limits; UI web; edições em `docs/agents/*.md`; valores secretos em qualquer arquivo versionado.

## RIGID (Non-Negotiable)

### Functional Requirements

- RF-01 [Event-driven] Quando a skill gerar qualquer fala de ajuda, boas-vindas, fallback, encerramento ou pedido de vínculo de conta, o texto falado deve citar literalmente a invocação "minha lista l. g. f."; nenhum texto falado (`Speech.php`), `invocationName`/sample do modelo de interação ou doc de `docs/skill/` pode conter a frase exata "minha lista de compras". Menções genéricas à lista (ex.: "sua lista de compras") permanecem permitidas.
  - AC: busca textual case-insensitive por "minha lista de compras" em `app/Services/Alexa/Speech.php`, em `resources/skill/interaction-model.json` (`invocationName` + samples) e em `docs/skill/` retorna 0 ocorrências; `Speech.php` contém "minha lista l. g. f."; a soletração "minha lista ele-ge-efe" aparece apenas em `docs/skill/`, como instrução de teste por voz.
- RF-02 [Event-driven] Quando um `AdicionarItemIntent` chegar, o sistema deve ler somente o slot `item` (AMAZON.SearchQuery), extrair do texto do slot a quantidade inicial (dígito ou número por extenso) e a unidade opcional (vocabulário: quilo/kg, pacote, caixa, litro, dúzia, garrafa, lata, saco, bandeja, unidade), e persistir produto, quantidade e unidade separados pelo caminho de upsert existente — sem quantidade reconhecível, o sistema deve gravar `quantity = 1`; sem unidade reconhecível, `unit = null`. Se, após remover quantidade e unidade, o resíduo de produto ficar vazio (ex.: "adiciona um pacote"), a palavra restante deve ser tratada como produto (`quantity = 1`, `unit = null`), seguindo o fluxo normal — sem reprompt extra.
  - AC: payload com slot `item = "2 pacotes de arroz"` cria item com `product = "ARROZ"`, `quantity = 2`, `unit = "pacote"`, `source = "alexa"`; payload com `item = "arroz"` cria item com `quantity = 1` e `unit = null`; nenhum código do handler lê os slots `quantidade` ou `unidade` após a mudança.
- RF-03 [Event-driven] Quando o texto do slot `item` contiver quantidade por extenso ou unidade em forma flexionada, o sistema deve normalizar: (a) números por extenso cobrindo 1–20 e compostos até 100 ("um"…"vinte e nove", "trinta"…"cem"), além de dígitos numéricos, com concordância de gênero feminino quando seguidos de unidade feminina ("duas dúzias", "duas garrafas"); (b) cada uma das 10 unidades do vocabulário aceita singular e plural, com e sem acento, em matching case/accent-insensitive ("pacotes" → "pacote", "duzia"/"dúzias" → "dúzia"); abreviação apenas para quilo: "quilo"/"quilos"/"kg"/"kgs" → `kg`; as demais unidades normalizam para o singular canônico (pacote, caixa, litro, dúzia, garrafa, lata, saco, bandeja, unidade). Frações e "meio/meia" ficam fora do escopo e caem na regra existente de `parseQuantity` (`< 1` → 1), comportamento documentado neste SPEC.
  - AC: payload com `item = "dois quilos de arroz"` cria item com `quantity = 2` e `unit = "kg"`; `item = "três dúzias de ovo"` cria item com `quantity = 3` e `unit = "dúzia"`; `item = "duas garrafas de água"` cria item com `quantity = 2` e `unit = "garrafa"`; `item = "vinte e dois kgs de arroz"` cria item com `quantity = 22` e `unit = "kg"`; `item = "meio quilo de arroz"` cria item com `quantity = 1` e `unit = "kg"` (regra `< 1` → 1); comportamento de arredondamento/minimum de `parseQuantity` atual (vírgula decimal) é preservado.
- RF-04 [State-driven + Unwanted] O sistema deve validar o `applicationId` de toda requisição contra o valor da variável de ambiente `ALEXA_SKILL_ID` (rename puro da antiga `ALEXA_SKILL_APPLICATION_ID`; nunca hardcoded); se o `applicationId` divergir, o sistema deve rejeitar a requisição, mantendo a verificação de assinatura (headers `Signature`/`SignatureCertChainUrl`) e timestamp (±150 s) em toda requisição.
  - AC: `config/alexa.php` lê o Skill ID de `env('ALEXA_SKILL_ID')` sem fallback para a var antiga; `.env.example` declara somente `ALEXA_SKILL_ID=` (sem valor e sem `ALEXA_SKILL_APPLICATION_ID`); requisição com `applicationId` divergente é rejeitada (teste existente em `tests/Feature/Alexa/RequestVerificationTest.php` continua passando — os testes injetam via `config(['alexa.application_id' => ...])` e não dependem do nome da env var); busca por `amzn1.ask.skill.` em arquivos versionados retorna 0 ocorrências. O `.env` do servidor de produção deve ser atualizado com `ALEXA_SKILL_ID` **antes de habilitar o deploy** (passo obrigatório do runbook — RF-09, passo 5); sem isso, toda requisição Alexa é rejeitada.
- RF-05 [State-driven; já implementado — preservar] Quando a requisição Alexa chegar sem `accessToken`, o sistema deve responder com card `LinkAccount` sem mutar itens; com token, o sistema deve resolver o usuário via Passport, verificar escopo (`lista:read` + `lista:write` para intents de mutação, 403 caso insuficiente) e operar somente nas listas do dono do token.
  - AC: teste existente `tests/Feature/Alexa/AlexaEndpointTest.php` ("returns a LinkAccount card without mutating items when accessToken is missing") e verificação de escopo continuam passando sem alteração de comportamento.
- RF-06 [State-driven; já implementado — preservar] Quando um item for criado por voz, o sistema deve registrá-lo com `source = 'alexa'` e `original_text` preservado, com merge de quantidade por produto normalizado via `UpsertItem`.
  - AC: item criado via `AdicionarItemIntent` (slot único) permanece com `source = 'alexa'` e `original_text` = texto do slot; adição repetida do mesmo produto soma `quantity` em vez de duplicar (comportamento de `UpsertItem` inalterado).
- RF-07 [Unwanted] O modelo de interação em `resources/skill/interaction-model.json` não deve conter os slots `quantidade` e `unidade` nem o tipo `LISTA_UNIDADE`, deve fixar `invocationName = "minha lista l. g. f."` e deve reescrever os samples sem a frase "minha lista de compras", mantendo as 8 intents (4 custom + LaunchRequest/Help/Stop/Cancel/Fallback + SessionEndedRequest no tratamento do endpoint).
  - AC: `resources/skill/interaction-model.json` tem `invocationName` igual a "minha lista l. g. f.", `AdicionarItemIntent` com exatamente 1 slot (`item`, AMAZON.SearchQuery), zero ocorrências de `quantidade`/`unidade`/`LISTA_UNIDADE` como slots/tipos, e samples sem `{quantidade}`/`{unidade}` e sem a frase "minha lista de compras".
- RF-08 [Event-driven] Quando a extração de quantidade/unidade for exercitada por testes automatizados, a suíte deve cobrir, no mínimo: adição válida via slot único (dígito), extração com número por extenso, extração de unidade com sinônimo, ausência de quantidade (→ 1), ausência de token (→ LinkAccount) e `applicationId` errado (→ rejeitado). Adicionalmente, os testes existentes **fora** de `tests/Feature/Alexa/` que referenciam o nome antigo do client OAuth — `tests/Feature/Livewire/User/ConnectedDevicesTest.php` (linhas 21, 79, 119, 121) — devem ser atualizados para o nome novo "Alexa Lista de Compras LGF".
  - AC: `./vendor/bin/pest --parallel` contém casos de teste nomeados para cada um dos 6 cenários acima em `tests/Feature/Alexa/`; os testes existentes que alimentam os slots `quantidade`/`unidade` (ex.: `AdicionarItemIntentTest.php:28`) são reescritos para o modelo de slot único; `ConnectedDevicesTest.php` não referencia "Skill Alexa Minha Lista de Compras"; `composer ci` passa.
- RF-09 [Event-driven] Quando o deploy for concluído, os procedimentos pós-deploy devem estar documentados em `docs/skill/` cobrindo, na ordem: (1) migrations/keys do Passport no servidor; (2) upload do `resources/skill/interaction-model.json` regenerado ao Alexa Developer Console (passo manual obrigatório — sem isso a skill em produção mantém os slots antigos); (3) criação do client OAuth com as 3 redirect URIs da Amazon (nome "Alexa Lista de Compras LGF", client confidencial); (4) configuração do account linking no console (Authorization/Token URI `https://lista.lgfsoft.com.br/oauth/authorize` e `/oauth/token`, HTTP Basic, escopos `lista:read`/`lista:write`); (5) atualização **prévia** do `.env` do servidor com `ALEXA_SKILL_ID` antes de habilitar o deploy (rename puro — RF-04); (6) teste de fala final ("abre minha lista l. g. f. e adiciona 2 pacotes de arroz"), com a soletração "minha lista ele-ge-efe" documentada apenas como instrução de teste por voz.
  - AC: `docs/skill/alexa-setup.md` e/ou `docs/skill/alexa-e2e-checklist.md` descrevem os 6 passos acima numerados, com a invocação nova, incluindo o upload do modelo de interação e a atualização do `.env` antes de habilitar, sem nenhuma referência a "minha lista de compras".
- RF-10 [Event-driven] Quando a implementação for concluída, a entrega deve incluir, **apenas no chat final do agente implementador** (sem artefato versionado), um relatório final listando: arquivos criados/alterados, nomes das variáveis novas do `.env` (sem valores) e os comandos a rodar no servidor.
  - AC: o relatório final (apresentado no chat, não commitado no repositório) enumera os três grupos (arquivos, env vars, comandos) e nenhuma variável de ambiente aparece com valor no relatório nem no repositório.

### Contracts

- CT-01: Request `AdicionarItemIntent` (shape pós-mudança): `request.intent.slots` contém somente `item` (`{"name": "item", "value": "<texto livre>"}`); o payload não contém os membros `quantidade`/`unidade`. Response: envelope Alexa v1.0 existente (`version`, `response.outputSpeech` SSML pt-BR, `shouldEndSession=false` para adição, `card` ausente). Rejeições preservadas: 400 corpo inválido, 401 sem token/inválido, 403 escopo insuficiente, assinatura/applicationId inválidos rejeitados por `VerifyAlexaRequest` (verified at `routes/api.php:6`, `app/Services/Alexa/AlexaResponse.php:11-36`).
- CT-02: Artefato `resources/skill/interaction-model.json` (upload ao Alexa Developer Console): `invocationName = "minha lista l. g. f."`; intents `AdicionarItemIntent` (slot único `item` AMAZON.SearchQuery), `ListarItensIntent`, `RemoverItemIntent` (`item`), `MarcarCompradoIntent` (`item`), `AMAZON.HelpIntent`, `AMAZON.StopIntent`, `AMAZON.CancelIntent`, `AMAZON.FallbackIntent`; sem tipo `LISTA_UNIDADE`.

### Non-Functional Requirements
- RNF-01: Nenhum segredo no código/repositório — `git grep` por `amzn1.ask.skill.`, client secret ou chaves Passport em arquivos versionados retorna 0 ocorrências; `.env.example` declara apenas nomes vazios.
- RNF-02 (regressão a preservar): Rate limit duplo do endpoint inalterado — 60 req/min por token (sha256) + 1000 req/min por IP (`config/alexa.php:80-83`, `app/Providers/AppServiceProvider.php`); verificação de timestamp com tolerância de 150 s inalterada (`config/alexa.php:27`).

## FLEXIBLE (Implementation Suggestions)
- Extrator dedicado como serviço, ex.: `app/Services/Alexa/QuantityUnitExtractor.php` (classe pura, testável), consumido por `IntentHandlers/AdicionarItem` — respeita a regra de layering "serviços são donos da lógica de intent" (`docs/agents/architecture.md`).
- Mapa de números por extenso cobrindo 1–20 + compostos até 100 ("um"…"vinte e nove", "trinta"…"cem"), incluindo formas femininas para concordância com unidade feminina ("duas", "duas dúzias"); normalização de texto (trim, lower, acentuação) antes do matching.
- Regex para o padrão `^(\d+|<extenso>)\s+(<unidade>\s*)?(de\s+)?(?<produto>.+)$` com fallback para produto = texto integral quando nada casa.
- Preservar `parseQuantity` (normalização de vírgula, `< 1` → 1, arredondamento) como camada final sobre a quantidade extraída.
- RF-04 decidido como rename puro: remover `ALEXA_SKILL_APPLICATION_ID` do `.env.example` e documentar a remoção da var antiga no runbook (RF-09, passo 5) — a superfície de quebra é somente o `.env` de produção; os testes injetam via `config(['alexa.application_id' => ...])` e não quebram.
- Atualizar `docs/skill/alexa-e2e-checklist.md` re-aproveitando as tabelas de fases existentes com a nova invocação.

## Acceptance Criteria Summary
| ID | Criterion | Testable? |
|----|-----------|-----------|
| RF-01 | Fala cita literalmente "minha lista l. g. f."; 0 ocorrências da frase exata "minha lista de compras" em `Speech.php`, interaction-model.json e docs/skill; "ele-ge-efe" só em docs/skill | Sim |
| RF-02 | Slot único `item`; extração dígito+unidade persistida separada; sem quantidade → 1; sem unidade → null; resíduo vazio → palavra restante vira produto (1, null) | Sim |
| RF-03 | Extenso 1–100 + compostos + gênero feminino; unidades sing+plural com/sem acento (case/accent-insensitive); abreviação só kg/kgs → `kg`; "meio/meia" → regra `< 1` → 1; parseQuantity preservado | Sim |
| RF-04 | `applicationId` validado contra `ALEXA_SKILL_ID` do env (rename puro, sem fallback); divergência rejeitada; 0 hardcodes; `.env` do servidor atualizado antes de habilitar (RF-09) | Sim |
| RF-05 | Sem token → LinkAccount; com token → escopo + isolamento por dono (regressão preservada) | Sim |
| RF-06 | Item por voz com `source='alexa'`, `original_text`, merge por produto (regressão preservada) | Sim |
| RF-07 | interaction-model.json: invocação nova, slot único, sem `quantidade`/`unidade`/`LISTA_UNIDADE`; samples reescritos sem a frase "minha lista de compras" | Sim |
| RF-08 | Pest cobre 6 cenários (dígito, extenso, sinônimo unidade, sem quantidade, sem token, app id errado); `AdicionarItemIntentTest` reescrito; `ConnectedDevicesTest` atualizado para "Alexa Lista de Compras LGF"; `composer ci` passa | Sim |
| RF-09 | docs/skill/ documenta os 6 passos pós-deploy numerados (incl. upload do modelo ao console e `.env` prévio com `ALEXA_SKILL_ID`) com invocação nova | Sim |
| RF-10 | Relatório final chat-only (sem artefato versionado): arquivos alterados + env vars (nomes) + comandos de servidor | Sim |
| CT-01 | Contrato request/response de AdicionarItemIntent (slot único, envelope v1.0, códigos de rejeição) | Sim |
| CT-02 | Artefato interaction-model.json com 8 intents e slot único | Sim |
| RNF-01 | 0 segredos/Skill ID em arquivos versionados | Sim |
| RNF-02 | Rate limits (60/min token, 1000/min IP) e tolerância 150 s inalterados | Sim |