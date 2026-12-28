# Implementation Plan

## Request Summary
- Objective: Ajustar a integração Alexa existente para os dados reais da skill "Lista de Compras LGF" — invocação "minha lista l. g. f.", `AdicionarItemIntent` com slot único `item` (extração de quantidade por extenso/dígito e unidade do texto), rename da env `ALEXA_SKILL_APPLICATION_ID` → `ALEXA_SKILL_ID`, nome do client OAuth "Alexa Lista de Compras LGF", modelo de interação regenerado e runbook de deploy.
- Scope: in = delta RF-01..RF-10 (Speech, interaction-model, AdicionarItem + extrator novo, config/env, ConnectedDevicesTest, docs/skill); out = novas intents, handlers `ListarItens`/`RemoverItem`/`MarcarComprado` (exceto textos de `Speech`), fluxo OAuth/Passport além do nome do client, endpoint/rate limits, UI web, `docs/agents/*.md`.
- Tier: standard
- Architecture references: `AGENTS.md` (§2 convenções, §3 testes, §Never gate `composer ci`), `docs/agents/architecture.md` (§Layer responsibilities: serviços em `app/Services/Alexa/` são donos da lógica de intent e retornam arrays/`Item`, nunca respostas HTTP; HTTP layer só parsing/verificação/status codes), `docs/agents/domain_rules.md` (§Item upsert and merge, §Alexa intent routing matrix, §Alexa scope enforcement matrix, §Alexa request verification, §Unit pluralization). Init chain: inexistente.

## AS IS — Componentes impactados

```mermaid
flowchart LR
  AZ["Amazon Alexa<br/>invocação: minha lista de compras"] -->|"POST /api/alexa<br/>slots item, quantidade, unidade"| MW["app/Http/Middleware/VerifyAlexaRequest<br/>assinatura, cert, timestamp, applicationId"]
  CFG["config/alexa.php<br/>env ALEXA_SKILL_APPLICATION_ID"] -->|"application_id"| MW
  MW --> CO["app/Http/Controllers/AlexaSkillController"]
  CO --> TR["app/Services/Alexa/TokenResolver<br/>Passport guard api, escopos"]
  CO --> DI["app/Services/Alexa/IntentDispatcher"]
  DI --> HA["app/Services/Alexa/IntentHandlers/AdicionarItem<br/>lê slots quantidade e unidade<br/>parseQuantity só aceita dígitos"]
  HA --> UP["app/Services/Items/UpsertItem"]
  UP --> DB[("items<br/>source, original_text, unit")]
  HA --> SP["app/Services/Alexa/Speech<br/>textos citam a lista de compras"]
  IM["resources/skill/interaction-model.json<br/>invocationName: minha lista de compras<br/>slots quantidade e unidade, tipo LISTA_UNIDADE"] -.-> AZ
  CDT["tests/Feature/Livewire/User/ConnectedDevicesTest.php<br/>client Skill Alexa Minha Lista de Compras"] --> CFG
```

Legenda PT-BR: fluxo Alexa atual verificado no código — `AdicionarItem.php:37-38` lê os slots `quantidade`/`unidade` e `parseQuantity` (`AdicionarItem.php:82-101`) só aceita dígitos; `config/alexa.php:15` lê `ALEXA_SKILL_APPLICATION_ID` e `config/alexa.php:55` fixa o default do client como "Skill Alexa Minha Lista de Compras"; `interaction-model.json:4,16-26,93-140` carrega `invocationName` antiga, slots extras e o tipo `LISTA_UNIDADE`. Persistência via `UpsertItem` e verificação de assinatura em `VerifyAlexaRequest` já estão cobertos por testes e permanecem como regressão.

## TO BE — Componentes propostos

```mermaid
flowchart LR
  AZ["Amazon Alexa (alterado)<br/>invocação: minha lista l. g. f."] -->|"POST /api/alexa<br/>somente slot item"| MW["app/Http/Middleware/VerifyAlexaRequest"]
  CFG["config/alexa.php (alterado)<br/>env ALEXA_SKILL_ID + client Alexa Lista de Compras LGF"] -->|"application_id"| MW
  MW --> CO["app/Http/Controllers/AlexaSkillController"]
  CO --> TR["app/Services/Alexa/TokenResolver"]
  CO --> DI["app/Services/Alexa/IntentDispatcher"]
  DI --> HA["app/Services/Alexa/IntentHandlers/AdicionarItem (alterado)<br/>lê somente slot item"]
  EX["NEW_QTY app/Services/Alexa/QuantityUnitExtractor.php (novo)<br/>extenso 1-100 + gênero, 10 unidades, kg abreviado"] -->|"quantity, unit, product"| HA
  HA --> UP["app/Services/Items/UpsertItem<br/>product, quantity, unit separados"]
  UP --> DB[("items<br/>source, original_text, unit")]
  HA --> SP["app/Services/Alexa/Speech (alterado)<br/>textos citam minha lista l. g. f."]
  IM["resources/skill/interaction-model.json (alterado)<br/>invocationName: minha lista l. g. f., slot único, sem LISTA_UNIDADE"] -.->|"upload ao console - RF-09"| AZ
  CDT["tests/Feature/Livewire/User/ConnectedDevicesTest.php (alterado)<br/>client Alexa Lista de Compras LGF"] --> CFG
```

Legenda PT-BR: `config/alexa.php` é alterado por T01 (rename da env do Skill ID + default do nome do client); `QuantityUnitExtractor` é o único nó novo, produzido por T02 (RF-02/RF-03), consumido por `AdicionarItem` reescrito em T03 (RF-02, regressão RF-05/RF-06 via `UpsertItem` inalterado); `Speech` é alterado por T04 (RF-01), `interaction-model.json` por T05 (RF-07/CT-02), `ConnectedDevicesTest` por T06 (RF-08) e os docs de skill por T07 (RF-09). `VerifyAlexaRequest`, `TokenResolver`, `IntentDispatcher`, `AlexaSkillController` e `UpsertItem` permanecem inalterados (regressão RF-04 parcial, RF-05, RF-06, RNF-02) — o middleware lê `config('alexa.application_id')`, então só a fonte da env muda.

## Tasks

### T01 — Rename da env do Skill ID e nome do client OAuth
- **Files**: `config/alexa.php`, `.env.example`
- **Change**: Em `config/alexa.php:15`, trocar `env('ALEXA_SKILL_APPLICATION_ID')` por `env('ALEXA_SKILL_ID')` — rename puro, sem fallback para a var antiga (RF-04; decisão Q-01 do clarifier). Em `config/alexa.php:55`, trocar o default do client para `Alexa Lista de Compras LGF`. Em `.env.example`, substituir a linha `ALEXA_SKILL_APPLICATION_ID=` por `ALEXA_SKILL_ID=` (sem valor) e o valor de `ALEXA_SKILL_CLIENT_NAME` para `"Alexa Lista de Compras LGF"`. Atualizar os comentários de bloco do config que citam a var antiga. `VerifyAlexaRequest` não muda (lê `config('alexa.application_id')`); os testes injetam via `config(['alexa.application_id' => ...])` e não dependem do nome da env.
- **Covers**: RF-04, RNF-01 (parcial)
- **Tests**: `tests/Feature/Alexa/RequestVerificationTest.php` (existente, sem edição) — cenário de `applicationId` divergente continua rejeitando; `tests/Feature/Livewire/User/ConnectedDevicesTest.php` (atualizado em T06) cria o client com o nome novo.
- **Risk**: Medium — superfície de quebra é o `.env` de produção: se o `.env` do servidor não for atualizado com `ALEXA_SKILL_ID` antes do deploy, toda requisição Alexa é rejeitada (mitigado pelo passo 5 do runbook, T07/RF-09).
- **Dependencies**: none

### T02 — Serviço extrator de quantidade e unidade (QuantityUnitExtractor)
- **Files**: `app/Services/Alexa/QuantityUnitExtractor.php` (novo), `tests/Feature/Services/QuantityUnitExtractorTest.php` (novo)
- **Change**: Criar classe pura e testável em `app/Services/Alexa/` (FLEXIBLE do SPEC; respeita `docs/agents/architecture.md` §Layer responsibilities — lógica de intent pertence à camada de serviços). Método único ex. `extract(string $text): array{quantity: ?int, unit: ?string, product: string}`: (a) normaliza o texto (trim, lower, remoção de acentos para matching); (b) casa quantidade no início — dígito numérico ou número por extenso cobrindo 1–20 + compostos até 100 ("um"…"vinte e nove", "trinta"…"cem"), com formas femininas para concordância ("duas", "duas dúzias", "duas garrafas"); (c) casa unidade opcional do vocabulário fixo de 10 unidades (quilo/kg, pacote, caixa, litro, dúzia, garrafa, lata, saco, bandeja, unidade) em singular OU plural, com OU sem acento, case/accent-insensitive ("pacotes" → "pacote", "duzia"/"dúzias" → "dúzia"), com o conector `de` opcional; abreviação apenas para quilo ("quilo"/"quilos"/"kg"/"kgs" → `kg`); (d) o resíduo restante é o produto; se o resíduo ficar vazio após remover quantidade+unidade, a palavra restante vira o produto com `quantity = 1`, `unit = null` (decisão Q-06); (e) fallback: nada casa → produto = texto integral, `quantity = null` (handler aplica default 1), `unit = null`. "Meio/meia" e frações ficam fora do vocabulário — caem no fluxo existente (`< 1` → 1, RF-03 AC). Regex sugerida no SPEC (FLEXIBLE): `^(\d+|<extenso>)\s+(<unidade>\s*)?(de\s+)?(?<produto>.+)$`.
- **Covers**: RF-02 (extração), RF-03
- **Tests**: `tests/Feature/Services/QuantityUnitExtractorTest.php` — casos nomeados: "2 pacotes de arroz" → (2, "pacote", "arroz"); "dois quilos de arroz" → (2, "kg", "arroz"); "três dúzias de ovo" → (3, "dúzia", "ovo"); "duas garrafas de água" → (2, "garrafa", "água"); "vinte e dois kgs de arroz" → (22, "kg", "arroz"); "arroz" → (null, null, "arroz"); "um pacote" → (1, null, "pacote"); "meio quilo de arroz" → cai na regra `< 1` → 1 com unit "kg"; formas sem acento ("duzia", "pacotes") e compostos ("vinte e nove", "cem").
- **Risk**: Low — código novo isolado, sem touchpoints em produção até T03.
- **Dependencies**: none

### T03 — Reescrita do handler AdicionarItem para slot único
- **Files**: `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `tests/Feature/Alexa/AdicionarItemIntentTest.php`
- **Change**: Remover a leitura dos slots `quantidade` e `unidade` (`AdicionarItem.php:37-38`); ler somente o slot `item` e delegar ao `QuantityUnitExtractor` (injetado no constructor ao lado de `UpsertItem`). Aplicar `parseQuantity` existente (normalização de vírgula, `< 1` → 1, arredondamento — `AdicionarItem.php:82-101`) como camada final sobre a quantidade extraída (extenso já devolve int; dígitos podem vir decimais). Persistir via `UpsertItem` com `product` = resíduo do extrator, `quantity`, `source = 'alexa'`, `original_text` = texto integral do slot, `unit`. Manter `ListItemMutated` (action `updated`) e os speeches `itemAdded`/`itemMerged` com o produto extraído. Guarda existente: slot `item` ausente/vazio → `Speech::missingItem()` com reprompt, sem mutação. Regressão a preservar: isolamento por dono do token (RF-05), merge por produto normalizado sem alterar `source`/`original_text`/`unit` originais (RF-06). Reescrever `AdicionarItemIntentTest.php` para o modelo de slot único, garantindo os 6 cenários nomeados do RF-08: adição válida via slot único (dígito), extração com número por extenso, extração de unidade com sinônimo/plural, ausência de quantidade (→ 1), ausência de token (→ LinkAccount, já coberto em `AlexaEndpointTest.php`), `applicationId` errado (→ rejeitado, já coberto em `RequestVerificationTest.php`); cenários de merge, round, resíduo vazio e isolamento por dono são reescritos mantendo as asserções atuais adaptadas ao slot único.
- **Covers**: RF-02, RF-03 (integração), RF-06 (regressão), RF-08 (cenários 1–4), CT-01
- **Tests**: `tests/Feature/Alexa/AdicionarItemIntentTest.php` (reescrito) — ex.: slot `item = "2 pacotes de arroz"` cria item `product = "ARROZ"`, `quantity = 2`, `unit = "pacote"`, `source = "alexa"`, `original_text = "2 pacotes de arroz"`; slot `item = "arroz"` → `quantity = 1`, `unit = null`; `item = "três dúzias de ovo"` → 3/dúzia; `item = "um pacote"` → produto "pacote", 1, null; nenhuma leitura dos slots `quantidade`/`unidade` no handler (grep de `slotValue($slots, 'quantidade'|'unidade')` retorna 0 no arquivo). Cenários 5–6 (sem token, app id errado) permanecem cobertos por `tests/Feature/Alexa/AlexaEndpointTest.php` e `tests/Feature/Alexa/RequestVerificationTest.php` sem edição de comportamento.
- **Risk**: Medium — heart do delta; regressão de merge/isolamento protegida pelos testes reescritos; extrator já coberto isoladamente em T02.
- **Dependencies**: T02

### T04 — Reescrita dos textos de Speech com a invocação nova
- **Files**: `app/Services/Alexa/Speech.php`, `tests/Feature/Alexa/AlexaResponseTest.php`
- **Change**: Reescrever `welcome()`, `help()`, `fallback()` e `linkAccount()` (e qualquer outro texto que cite a invocação antiga) para citar literalmente "minha lista l. g. f." (RF-01; decisão Q-03: literal + ban da frase exata "minha lista de compras"). Menções genéricas à lista ("sua lista de compras", "à sua lista") permanecem permitidas. `stop()` — revisar e ajustar se citar a frase exata banida. Não alterar `pluralizeUnit` (regredir `Speech::itemAdded/itemMerged` quebraria T03). Estender `AlexaResponseTest.php` com asserções dos novos textos.
- **Covers**: RF-01
- **Tests**: `tests/Feature/Alexa/AlexaResponseTest.php` — casos: welcome/help/fallback/linkAccount contêm "minha lista l. g. f."; varredura `Speech.php` por "minha lista de compras" (case-insensitive) retorna 0 ocorrências.
- **Risk**: Low — strings de fala, sem lógica.
- **Dependencies**: none (paralelizável com T01–T03; textos consumidos por T03 não mudam de assinatura)

### T05 — Regeneração do modelo de interação (slot único, invocação nova)
- **Files**: `resources/skill/interaction-model.json`, `tests/Feature/Alexa/InteractionModelTest.php` (novo)
- **Change**: `invocationName` → `"minha lista l. g. f."`; `AdicionarItemIntent` com exatamente 1 slot (`item`, `AMAZON.SearchQuery`); remover os slots `quantidade`/`unidade` e o tipo `LISTA_UNIDADE` inteiro (bloco `types` fica vazio ou removido); reescrever todos os samples sem `{quantidade}`/`{unidade}` e sem a frase exata "minha lista de compras" (ex.: "adiciona {item}", "adiciona {item} na lista", "coloca {item} na lista"); manter as 8 intents (4 custom + Help/Stop/Cancel/Fallback). Samples das demais intents reescritos quando citarem a frase banida ("ler minha lista de compras" → "ler minha lista", etc.). Criar teste estrutural que valida o artefato (CT-02).
- **Covers**: RF-07, RF-01 (artefato), CT-02
- **Tests**: `tests/Feature/Alexa/InteractionModelTest.php` — decodifica o JSON e asserts: `invocationName === "minha lista l. g. f."`; `AdicionarItemIntent` tem exatamente 1 slot nomeado `item` tipo `AMAZON.SearchQuery`; nenhum slot/tipo chamado `quantidade`/`unidade`/`LISTA_UNIDADE` em nenhuma intent; nenhum sample contém `{quantidade}`/`{unidade}`; 8 intents presentes; busca case-insensitive por "minha lista de compras" no conteúdo do arquivo retorna 0.
- **Risk**: Medium — artefato carregado manualmente ao console; sem o upload pós-deploy (T07/RF-09) a skill em produção mantém os slots antigos e o backend novo ignora slots extras graciosamente (extrator recebe o texto integral), mas a invocação antiga deixa de casar.
- **Dependencies**: none (paralelizável; coerência textual com T04)

### T06 — Atualização do ConnectedDevicesTest para o nome novo do client
- **Files**: `tests/Feature/Livewire/User/ConnectedDevicesTest.php`
- **Change**: Substituir as 4 referências a `'Skill Alexa Minha Lista de Compras'` (linhas 21, 79, 119, 121) por `'Alexa Lista de Compras LGF'` — no helper `connectedDevicesSkillClient()` (criação do client) e nos `assertSee`/`assertDontSee`. Sem mudança de comportamento do componente `ConnectedDevices` (ele lista tokens do client filtrado por `config('alexa.client.id')`, inalterado).
- **Covers**: RF-08 (ConnectedDevicesTest), RF-04 (parcial — default do client de T01)
- **Tests**: `tests/Feature/Livewire/User/ConnectedDevicesTest.php` (o próprio arquivo) — os 4 casos existentes passam com o nome novo; `grep "Skill Alexa Minha Lista de Compras"` no arquivo retorna 0.
- **Risk**: Low — renome de strings de teste.
- **Dependencies**: T01 (o default do config muda junto; o teste cria o client pelo nome literal, então pode rodar independente, mas o par T01+T06 deve ser coerente)

### T07 — Runbook pós-deploy em docs/skill (upload do modelo + .env prévio)
- **Files**: `docs/skill/alexa-setup.md`, `docs/skill/alexa-e2e-checklist.md`
- **Change**: Atualizar os dois docs (propriedade manual — `docs/agents/*.md` é intocável, AGENTS.md §Never) substituindo toda referência à invocação antiga e à env antiga: `ALEXA_SKILL_APPLICATION_ID` → `ALEXA_SKILL_ID`, nome do client → "Alexa Lista de Compras LGF", invocação → "minha lista l. g. f.". Documentar os 6 passos pós-deploy numerados (RF-09): (1) migrations/keys do Passport no servidor; (2) upload do `resources/skill/interaction-model.json` regenerado ao Alexa Developer Console (passo manual obrigatório); (3) criação do client OAuth com as 3 redirect URIs da Amazon (nome "Alexa Lista de Compras LGF", client confidencial); (4) account linking no console (Authorization/Token URI `https://lista.lgfsoft.com.br/oauth/authorize` e `/oauth/token`, HTTP Basic, escopos `lista:read`/`lista:write`); (5) atualização **prévia** do `.env` do servidor com `ALEXA_SKILL_ID` antes de habilitar o deploy; (6) teste de fala final ("abre minha lista l. g. f. e adiciona 2 pacotes de arroz"), com a soletração "minha lista ele-ge-efe" documentada apenas como instrução de teste por voz. Re-aproveitar as tabelas de fases do e2e-checklist com a invocação nova (FLEXIBLE).
- **Covers**: RF-09, RF-01 (docs), RF-04 (passo 5)
- **Tests**: sem teste automatizado (docs); AC verificável por varredura — `grep -ri "minha lista de compras" docs/skill/` retorna 0; os 6 passos numerados presentes.
- **Risk**: Low — documentação; risco operacional maior é pular o passo 2 ou 5 no deploy real (mitigado pela numeração obrigatória).
- **Dependencies**: T01, T05 (referem o artefato e a env final)

### T08 — Gate final: composer ci + varreduras RF-01/RNF-01 + relatório chat-only
- **Files**: nenhum arquivo de aplicação (validação); relatório apenas no chat
- **Change**: Executar `composer ci` (Pint test-mode + PHPStan Larastan nível 5 + Pest `--parallel`) e confirmar verde. Varreduras de aceitação: (a) `grep -ri "minha lista de compras" app/Services/Alexa/Speech.php resources/skill/interaction-model.json docs/skill/` → 0 ocorrências; (b) `grep -rn "ALEXA_SKILL_APPLICATION_ID" . --exclude-dir=vendor --exclude-dir=node_modules` → 0 ocorrências; (c) `grep -rn "amzn1.ask.skill." . --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git` → 0 (só o placeholder `amzn1.ask.skill.test` do `AlexaRequestFactory` é permitido — verificar e confirmar); (d) rate limits e tolerância ±150 s inalterados em `config/alexa.php` (RNF-02). Entregar o relatório final **apenas no chat** (RF-10, decisão Q-08): arquivos criados/alterados, nomes das env vars novas (`ALEXA_SKILL_ID`, `ALEXA_SKILL_CLIENT_NAME`) sem valores, e comandos de servidor (`php artisan migrate`, `php artisan passport:keys`, upload do modelo ao console, atualização prévia do `.env`).
- **Covers**: RF-01 (AC varredura), RF-10, RNF-01, RNF-02
- **Tests**: saída do `composer ci` verde + varreduras (a)–(d) com resultado esperado.
- **Risk**: Low — etapa de validação; qualquer vermelho aponta para a task responsável.
- **Dependencies**: T01, T02, T03, T04, T05, T06, T07

## Execution Phases
| Phase | Tasks | Parallel-safe? |
|-------|-------|----------------|
| 1 — Fundação do slot único (env/config + extrator + handler + testes) | T01, T02, T03 | Parcial: T01 e T02 paralelos; T03 depende de T02 |
| 2 — Invocação, modelo de interação e docs | T04, T05, T06, T07 | Sim (arquivos distintos; T07 referencia T01/T05) |
| 3 — Gate final e relatório | T08 | Não aplicável (validação) |

## Contracts emitted
| Artifact | Path | RFs covered | Compatibility |
|---|---|---|---|
| OpenAPI 3.1 — endpoint `POST /api/alexa` com o shape pós-mudança do `AdicionarItemIntent` (CT-01) | `.spec/features/ajustes-alexa-skill-lgf/openapi.yaml` | RF-02, RF-04, RF-05, CT-01 | Compatível — nenhum `openapi.yaml`/`.proto`/`asyncapi.yaml` pré-existente no repo; schema espelha o envelope `AlexaResponse` v1.0 e os códigos 400/401/403 verificados em `AlexaSkillController.php` e `VerifyAlexaRequest` |
| CT-02 — artefato `resources/skill/interaction-model.json` | Não emitido como contrato separado (não é superfície REST/gRPC/async) — o artefato versionado é produzido por T05 com teste estrutural próprio | RF-07, CT-02 | N/A |

## Risks
| Risk | Blast radius | Mitigation | Rollback |
|------|-------------|------------|----------|
| `.env` de produção sem `ALEXA_SKILL_ID` no deploy | Toda requisição Alexa rejeitada (skill fora do ar para usuários) | Passo 5 obrigatório e prévio do runbook (T07/RF-09); rename puro sem fallback é deliberado (Q-01) | Restaurar `ALEXA_SKILL_APPLICATION_ID` no `.env` + reverter `config/alexa.php` |
| Modelo de interação não re-uploaded ao console | Skill em produção mantém slots antigos e invocação antiga; backend novo ignora slots extras (extrator recebe texto integral), mas invocação "minha lista de compras" deixa de casar | Passo 2 obrigatório do runbook; teste estrutural T05 valida o artefato versionado | Re-upload do JSON anterior ao console |
| Extenso/gênero mal parseado cria item errado (ex.: "duas" vira produto) | Itens com quantidade/produto incorretos na lista do usuário | T02 cobre tabela de casos nomeados (dígito, extenso 1–100, feminino, plural, sem acento, kg abreviado, resíduo vazio); fallback produto = texto integral | Reverter handler ao estado anterior (slots são ignorados graciosamente pelo código novo) |
| Regressão de merge/isolamento por dono (RF-05/RF-06) | Dados de outros usuários afetados | Testes reescritos em T03 preservam asserções de merge, `source`/`original_text`/`unit` e isolamento; RF-05 já coberto por `AlexaEndpointTest` sem edição | Reverter T03; testes antigos delimitam o contrato |
| `Speech::pluralizeUnit` quebrado por edição descuidada de T04 | Falas de confirmação incorretas | T04 restringe-se aos textos de welcome/help/fallback/linkAccount/stop; T03 tem asserções de speech com unidade pluralizada | Reverter T04 |
| Edição de `docs/agents/*.md` | Viola AGENTS.md §Never (pipeline ai-context) | Nenhuma task toca `docs/agents/`; docs de skill ficam em `docs/skill/` (T07) | N/A |

## Open Questions
- Nenhuma bloqueante. As 8 decisões do clarifier (Q-01..Q-08) foram incorporadas ao SPEC v1.1 e refletidas diretamente nas tasks (rename puro em T01, resíduo vazio em T02/T03, chat-only em T08).

## Assumptions
- `VerifyAlexaRequest` não precisa de edição: ele compara `applicationId` contra `config('alexa.application_id')` (verificado em `app/Http/Middleware/VerifyAlexaRequest.php` + `docs/agents/domain_rules.md` §Alexa request verification); apenas a fonte da env muda em `config/alexa.php:15`.
- Testes existentes injetam o Skill ID via `config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID])` (verificado em `AdicionarItemIntentTest.php:13`, `ConnectedDevicesTest.php:13`), portanto o rename da env não quebra a suíte.
- `tests/Feature/Services/` é o local de testes de serviços (diretório citado em `docs/agents/architecture.md` §tests) — o extrator ganha teste dedicado lá; [UNVERIFIED] se a convenção interna exige `Pest` dataset vs casos nomeados — casos nomeados seguem o estilo observado em `AdicionarItemIntentTest.php`.
- O placeholder `amzn1.ask.skill.test` em `tests/Support/AlexaRequestFactory.php:11` não é segredo real e permanece (a varredura RNF-01 do RF-04 AC mira valores reais `amzn1.ask.skill.<id>`; T08 confirma explicitamente).
- `parseQuantity` permanece como camada final (arredondamento/vírgula/`< 1` → 1) sobre a quantidade extraída — comportamento atual preservado, inclusive para "meio/meia" (RF-03 AC).
- Skills/interações verbais reais da Amazon (transcrição exata do extenso, ex.: "vinte e nove" vs "vinte e nove" com pausas) podem variar; o vocabulário fixo de 10 unidades e a escala 1–100 são suficientes para o AC do SPEC — ulteriores formas viriam como ajuste follow-up.