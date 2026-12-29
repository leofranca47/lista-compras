# Implementation Plan

## Request Summary
- Objective: Superfície Alexa com respostas curtas ("Despensa certa" ou neutras, sem citar a invocação), confirmação falada por ação (com nome do item), encerramento de sessão pós-mutação, processamento de múltiplos itens por comando e resposta de erro em envelope Alexa válido.
- Scope: **in** — `Speech`, `AlexaResponse`, catch-all de `AlexaSkillController`, `IntentHandlers/` (AdicionarItem, RemoverItem, MarcarComprado, ListarItens), novo split multi-item, `mode 'set'` em `UpsertItem`, testes Pest em `tests/Feature/Alexa/` (reescrita dos 5 arquivos listados em Q-11 + 2 arquivos colaterais que guardam comportamento antigo). **out** — `interaction-model.json`/invocationName, OAuth/Passport, verificação de assinatura, rate limiting, broadcast/infra, textos web, fluxo web Livewire (merge default), respostas 400/401/403 não-envelope.
- Tier: standard
- Architecture references: `AGENTS.md` (§§2–3: convenções pt-BR, testes Pest espelhando estrutura, gate `composer ci`), `docs/agents/architecture.md` (tabela "Layer responsibilities": Alexa services são donos de extração de texto livre/dispatch/speech e **não** persistem itens — delegam a `UpsertItem`; shared domain é dono de criar-vs-merge; HTTP é dono do envelope), `docs/agents/domain_rules.md` (upsert/merge, intent matrix, extração quantidade/unidade). O plano posiciona o split na camada Alexa e a semântica set-vs-merge em `UpsertItem` conforme essas regras.

## AS IS — Componentes impactados

```mermaid
flowchart LR
  Echo["Echo device"] -->|"POST /api/alexa"| Ctrl["AlexaSkillController"]
  Ctrl -->|"LaunchRequest"| Welcome["AlexaResponse::welcome - Speech longo cita invocacao"]
  Ctrl -->|"Throwable"| Err["HTTP 500 JSON message - envelope Alexa invalido"]
  Ctrl -->|"IntentRequest"| Disp["IntentDispatcher"]
  Disp --> Add["AdicionarItem - slot unico, parseQuantity descarta null"]
  Add --> Ext["QuantityUnitExtractor"]
  Add --> Upsert["UpsertItem - merge soma sempre quantidade"]
  Upsert --> Ev["ListItemMutated - canal list.userId"]
  Add --> Spk["Speech::itemAdded / itemMerged"]
  Spk --> Resp["resposta shouldEndSession false"]
  Disp --> Rem["RemoverItem - slot unico, shouldEndSession false"]
  Disp --> Mark["MarcarComprado - slot unico, shouldEndSession false"]
  Disp --> Lst["ListarItens - todos os itens inclusive concluidos"]
```

Diagrama verificado em `app/Services/Alexa/Speech.php`, `app/Services/Alexa/AlexaResponse.php`, `app/Http/Controllers/AlexaSkillController.php:75-85` (catch-all 500), `app/Services/Alexa/IntentHandlers/*.php`, `app/Services/Items/UpsertItem.php:38-42` (merge soma), `app/Services/Alexa/IntentHandlers/AdicionarItem.php:88-107` (`parseQuantity` descarta o sinal null). Fluxo atual: mutações não encerram a sessão, textos citam "minha lista l. g. f.", um item por comando, listar inclui concluídos.

## TO BE — Componentes propostos

```mermaid
flowchart LR
  Echo["Echo device"] -->|"POST /api/alexa"| Ctrl["AlexaSkillController (alterado T04)"]
  Ctrl -->|"LaunchRequest"| Welcome["welcome curto + reprompt (alterado T02 T03)"]
  Ctrl -->|"Throwable"| Err["envelope Alexa 200 (alterado T04)"]
  Ctrl -->|"IntentRequest"| Disp["IntentDispatcher"]
  Disp --> Split["ItemTextSplitter (novo T06)"]
  Split --> Add["AdicionarItem multi-item (alterado T07)"]
  Add --> Ext["QuantityUnitExtractor por parte - sinal null preservado"]
  Add --> Upsert["UpsertItem mode set para voz (alterado T01)"]
  Upsert --> Ev["ListItemMutated por item afetado"]
  Add --> Spk["Speech reescrito - uma frase por acao (alterado T02)"]
  Spk --> End["shouldEndSession true pos-mutacao (alterado T07 T08 T09)"]
  Disp --> Rem["RemoverItem multi (alterado T08)"]
  Disp --> Mark["MarcarComprado multi (alterado T09)"]
  Disp --> Lst["ListarItens so pendentes (alterado T10)"]
```

Legenda: todos os nós novos/alterados são rastreáveis a tasks — `ItemTextSplitter` (novo, T06) fica na camada Alexa (dona de extração de texto livre, architecture.md "Layer responsibilities"); `UpsertItem` com `mode 'set'` (alterado, T01) fica no domínio compartilhado (dono de criar-vs-merge), com default `'merge'` mantendo o fluxo web intocado (Q-01); `Speech` reescrito (alterado, T02) e `AlexaResponse::welcome` com reprompt (alterado, T03) realizam RF-01/02/03/14; catch-all do controller (alterado, T04) realiza RF-04; handlers multi-item (alterados, T07/T08/T09/T10) realizam RF-05 a RF-13.

## Tasks

### T01 — UpsertItem: parâmetro `mode: 'merge'|'set'` (default merge)
- **Files**: `app/Services/Items/UpsertItem.php`, `tests/Feature/Services/Items/UpsertItemTest.php`
- **Change**: Adicionar parâmetro `string $mode = 'merge'` no fim da assinatura de `handle()` e `__invoke()` (web intocado — `List\Index::save` não passa `mode`). `'merge'` → comportamento atual (soma quantidade, preserva `source`/`original_text`/`unit` do primeiro write). `'set'` → item existente: `quantity = max(1, $quantity)` e `unit = $unit` (null → null; substituição completa, decisão Q-01); `source`/`original_text` do primeiro write permanecem. Rejeitar modo inválido com `InvalidArgumentException`. Camada correta conforme architecture.md: decisão criar-vs-merge/set permanece no domínio compartilhado.
- **Covers**: RF-06 (semântica set), Q-01
- **Tests**: `tests/Feature/Services/Items/UpsertItemTest.php` — novos casos: (1) ARROZ qty 1 sem unidade + `handle(..., mode: 'set')` com qty 2 unit 'kg' → quantity 2, unit 'kg'; (2) `mode: 'set'` com unit null → unit vira null; (3) casos existentes de merge/default permanecem verdes sem edição (prova que o default não regrediu).
- **Risk**: High — serviço compartilhado com o fluxo web (Livewire). Mitigação: default `'merge'` + casos existentes intocados + `composer ci`.
- **Dependencies**: none

### T02 — Speech: reescrita completa dos literais
- **Files**: `app/Services/Alexa/Speech.php`
- **Change**: Reescrever todos os métodos (RF-14 — nenhum cita "minha lista l. g. f."): `welcome()` = "Despensa certa. O que quer adicionar?"; novo `welcomeReprompt()` = "Pode falar o item."; `help()` = literal exato de RF-02; `stop()` = "Até logo."; `fallback()` = "Não entendi. Você pode dizer: adicione leite, ou adicione pão, batata e ovos." (neutro); `linkAccount()` = "Você precisa vincular sua conta no aplicativo da Alexa para usar a Despensa certa." (mantém substring "vincular sua conta" p/ `AlexaEndpointTest`); `missingItem()`/`missingItemToRemove()`/`missingItemToMark()` neutros (mantêm prefixo "Qual item"). Substituir `itemAdded(string, int, ?string)` por `itemAdded(string $item, ?int $quantity, ?string $unit = null)`: quantity null → "Adicionei leite à lista."; com quantidade → "Adicionei 2 pacotes de arroz à lista." (unidade pluralizada via `pluralizeUnit`, mantido). Remover `itemMerged`; adicionar `itemAlreadyOnList(string $item)` = "X já estava na lista.", `itemUpdated(string $item, int $quantity)` = "Atualizei X para {quantidade}." (sem unidade no speech, conforme AC de RF-06). Builders de enumeração pt-BR ("X e Y" / "X, Y e Z"): `addedList(array $names)` = "Adicionei {enum} à lista.", `alreadyOnList(array $items)` = "X já estava na lista." / "X e Y já estavam na lista." (concordância estava/estavam), `removedList(array)` = "Removi {enum} da lista.", `notFoundList(array)` = "X não estava na lista." / "X e Y não estavam na lista.", `markedList(array)` = "Marquei {enum} como comprado.", `itemAlreadyPurchased(string)` = "X já estava comprado.", `itemRemoved(string)` = "Removi X da lista.", `itemNotFound(string)` = "X não estava na lista.", `itemMarkedAsPurchased(string)` = "Marquei X como comprado.". Rework de `listItems(iterable, int)` com enumeração pt-BR ("Na sua lista: pão, batata e 20 ovos." — literal livre, FLEXIBLE) e vazio = "Sua lista está vazia.". Convenção de case: nomes em minúsculas, `ucfirst` apenas no início de frase (ACs: "Leite já estava..." vs "Atualizei leite para 5.").
- **Covers**: RF-01, RF-02, RF-03, RF-14, RNF-01
- **Tests**: cobertos por T05 (reescrita de `AlexaResponseTest`); TDD-first — escrever os testes de T05 junto com esta task ou antes.
- **Risk**: Medium — literais de RF-01/02/03 pinados byte a byte; typo quebra o gate.
- **Dependencies**: none

### T03 — AlexaResponse: welcome com reprompt, stop encerra
- **Files**: `app/Services/Alexa/AlexaResponse.php`
- **Change**: `welcome()` passa a incluir `reprompt: Speech::welcomeReprompt()` ("Pode falar o item.") mantendo `shouldEndSession: false` (RF-01). `stop()` já retorna `shouldEndSession: true` — apenas herda o novo literal de T02 (RF-03). `make()`/`ssml()`/`sessionEnded()`/card helpers intocados (escaping `htmlspecialchars` preservado — RNF-02; nenhum campo novo no envelope — CT-02).
- **Covers**: RF-01, RF-03, CT-02, RNF-02
- **Tests**: T05.
- **Risk**: Low
- **Dependencies**: T02

### T04 — Controller: catch-all devolve envelope Alexa válido
- **Files**: `app/Http/Controllers/AlexaSkillController.php`, `tests/Feature/Alexa/TokenMaskingTest.php`
- **Change**: No `catch (Throwable)`, manter o `Log::error` mascarado e devolver `response()->json(AlexaResponse::make('Não consegui agora. Tenta de novo.', shouldEndSession: false))` (HTTP 200, envelope v1.0 SSML — RF-04) em vez do HTTP 500 com `{"message": ...}`. Respostas 400/401/403 fora do catch-all permanecem como estão (Q-07). Atualizar o caso "returns a clean error..." de `TokenMaskingTest.php` (guarda o comportamento antigo): status 200, `version` "1.0", `response.outputSpeech.ssml` contém "Não consegui agora. Tenta de novo.", corpo sem `SQLSTATE`/`RuntimeException`/`trace`/`#0`/token, `Log::error` ainda chamado uma vez com token mascarado. HTTP continua dono do envelope (architecture.md).
- **Covers**: RF-04, CT-02, RNF-02
- **Tests**: `tests/Feature/Alexa/TokenMaskingTest.php` — caso de erro reescrito conforme acima.
- **Risk**: Medium — `TokenMaskingTest` está fora da lista Q-11; edição é mínima e necessária para o gate.
- **Dependencies**: none

### T05 — Reescrita dos testes de envelope/literais
- **Files**: `tests/Feature/Alexa/AlexaResponseTest.php`, `tests/Feature/Alexa/AlexaEndpointTest.php`
- **Change**: `AlexaResponseTest`: manter casos estruturais (envelope v1.0 SSML, reprompt/card, sessionEnded, sem chaves internas) e reescrever os de literais: welcome = "Despensa certa. O que quer adicionar?" + reprompt "Pode falar o item."; help = literal exato RF-02; stop = "Até logo."; `itemAdded` com/sem quantidade; substituir asserções de `itemMerged` por `itemAlreadyOnList`/`itemUpdated`; `listItems` com enumeração e "e mais N itens". RF-14: substituir a asserção atual (linhas 100–107, que exigia a invocação) por varredura negativa — nenhum texto produzido pelos métodos de `Speech` contém "minha lista l. g. f." (reflection sobre métodos públicos ou leitura de arquivo). RNF-02: caso com aspas/`&`/`<>` no item produz ssml escapado igual ao comportamento atual. `AlexaEndpointTest`: caso LaunchRequest → conter "Despensa certa" (não mais "Olá"/"lista de compras"); dataset help → "adicione" (literal RF-02 não contém "adicionar"); stop/cancel "Até logo" e fallback "Não entendi" permanecem compatíveis.
- **Covers**: RF-01, RF-02, RF-03, RF-04 (via T04), RF-14, RNF-01, RNF-02
- **Tests**: esta task é a suíte — casos acima.
- **Risk**: Medium — dois arquivos de teste fora da lista Q-11 (`AlexaEndpointTest`) quebram com os novos literais; edição restrita aos casos afetados.
- **Dependencies**: T02, T03, T04

### T06 — ItemTextSplitter: split multi-item (novo serviço Alexa)
- **Files**: `app/Services/Alexa/ItemTextSplitter.php` (novo), `tests/Feature/Alexa/ItemTextSplitterTest.php` (novo)
- **Change**: Novo serviço na camada Alexa (dona de extração de texto livre — architecture.md): `split(string $text): array{list<string>}` — (1) separar por vírgula; (2) separar por " e " (com espaços) dentro de cada segmento, sempre; (3) aparar espaços e descartar partes vazias; (4) dedupe order-preserving por produto normalizado (`mb_strtoupper(trim())`), primeira ocorrência vence. Slot só-separadores (", , e") → `[]`.
- **Covers**: RF-11
- **Tests**: `tests/Feature/Alexa/ItemTextSplitterTest.php` — os 8 ACs de RF-11: "1 pão, 1 batata, 20 ovos" → 3; "pão, batata e ovos" → 3; "pão de queijo" → 1; "leite, leite" → 1; "pão,, batata" → 2; "alho e óleo" → 2 (limitação documentada); "2 pães e 3 pães" → 1 ("2 pães"); ", , e" → `[]`.
- **Risk**: Low
- **Dependencies**: none

### T07 — AdicionarItem: multi-item, set, sem clobber, ordem canônica
- **Files**: `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `tests/Feature/Alexa/AdicionarItemIntentTest.php`
- **Change**: Injetar `ItemTextSplitter`. Split do slot; `[]` → reprompt `missingItem` com `shouldEndSession: false`, zero mutações (RF-10/RF-11). Por parte: `QuantityUnitExtractor` (sinal `quantity === null` preservado — remover/retrabalhar `parseQuantity`, que hoje o descarta em `:88-107`; floor 1 só quando quantidade falada). Pré-busca dos itens existentes do usuário por produto normalizado (`whereIn`, **sem** filtro `finish` — Q-09). Classificação por parte: inexistente → `UpsertItem` `mode: 'set'` (cria) → adicionado; existente + quantidade igual ou não falada → **sem mutação** (sem clobber, Q-03) → já estava; existente + quantidade diferente → `UpsertItem` `mode: 'set'` (substitui quantidade E unidade) → atualizado. `ListItemMutated` (`action: 'updated'`, canal privado atual) **por item criado ou atualizado** — sem evento para "já estava" (CT-02: paridade por item afetado). Speech na ordem canônica (Q-04): `addedList` (omitida se vazia) → `alreadyOnList` agrupada → `itemUpdated` uma por item. `shouldEndSession: true` (RF-10). Nome com quantidade na enumeração de adicionados quando falada ("Adicionei pão, batata e 20 ovos à lista.").
- **Covers**: RF-05, RF-06, RF-10, RF-12, RF-11 (aplicação), CT-02
- **Tests**: reescrita completa de `tests/Feature/Alexa/AdicionarItemIntentTest.php`: ACs de RF-05 ("adicione leite" → qty 1, "Adicionei leite à lista."; "2 pacotes de arroz" → "Adicionei 2 pacotes de arroz à lista." + `shouldEndSession: true`), RF-06 (leite qty1 + "adicione leite" → "Leite já estava na lista." sem mutação; qty2 + "5 leites" → vira 5, "Atualizei leite para 5."; qty5 + "adicione leite" → continua 5; arroz sem unidade + "2 kg de arroz" → qty 2 + unit "kg"), RF-12 (4 ACs: 3 itens novos; misto pão existente; ambos existentes; arroz novo + pão já estava + leite atualizado — speech canônico e contagem de broadcasts), slot vazio e ", , e" → reprompt sem mutação, isolamento entre usuários.
- **Risk**: High — núcleo da feature; regressão no fluxo single-item e na semântica de merge (protegida por T01 + testes).
- **Dependencies**: T01, T02, T06

### T08 — RemoverItem: multi-item com agrupamento de inexistentes
- **Files**: `app/Services/Alexa/IntentHandlers/RemoverItem.php`, `tests/Feature/Alexa/RemoverItemIntentTest.php`
- **Change**: Split do slot (T06); `[]` → reprompt `missingItemToRemove`, `shouldEndSession: false`, sem mutação. Por parte: match por produto normalizado (regra atual). Encontrado → soft-delete + `ListItemMutated` (`action: 'deleted'`) por item. Speech na ordem canônica (Q-06): `removedList` (enumeração pt-BR) → `notFoundList` (agrupada, concordância). `shouldEndSession: true` (RF-10).
- **Covers**: RF-07, RF-13, RF-10
- **Tests**: reescrita de `tests/Feature/Alexa/RemoverItemIntentTest.php`: "remova leite" existente → soft-delete + "Removi leite da lista." + `shouldEndSession: true`; sem leite → "Leite não estava na lista." sem mutação; "remova pão e leite" ambos → 2 deletes + "Removi pão e leite da lista."; "remova arroz e leite" nenhum → "Arroz e leite não estavam na lista." + zero mutações; slot vazio → reprompt.
- **Risk**: Medium — mudança de `shouldEndSession` false→true e do literal "Não encontrei"→"não estava na lista" quebram testes antigos (reescritos aqui, Q-11).
- **Dependencies**: T02, T06

### T09 — MarcarComprado: multi-item com já-marcado em frase própria
- **Files**: `app/Services/Alexa/IntentHandlers/MarcarComprado.php`, `tests/Feature/Alexa/MarcarCompradoIntentTest.php`
- **Change**: Split do slot (T06); `[]` → reprompt `missingItemToMark`, `shouldEndSession: false`, sem mutação. Por parte: match por produto normalizado. Pendente → `finish = true` + `ListItemMutated` (`action: 'toggled'`) por item; não encontrado → grupo de inexistentes; já marcado → frase própria `itemAlreadyPurchased` ("X já estava comprado."). Speech na ordem canônica (Q-06): `markedList` → `notFoundList` agrupada → `itemAlreadyPurchased` uma por item já marcado. `shouldEndSession: true` (RF-10).
- **Covers**: RF-08, RF-13, RF-10
- **Tests**: reescrita de `tests/Feature/Alexa/MarcarCompradoIntentTest.php`: "marque leite" pendente → finish true + "Marquei leite como comprado." + `shouldEndSession: true`; sem leite → "Leite não estava na lista."; "marque pão e leite" sem leite → "Marquei pão como comprado. Leite não estava na lista."; com leite pendente + pão já marcado → "Marquei leite como comprado. Pão já estava comprado." sem mutação em pão; slot vazio → reprompt.
- **Risk**: Medium — literal de já-marcado muda ("%s já está marcado como comprado na sua lista." → "X já estava comprado."); testes antigos reescritos (Q-11).
- **Dependencies**: T02, T06

### T10 — ListarItens: apenas pendentes, resumo conta só pendentes
- **Files**: `app/Services/Alexa/IntentHandlers/ListarItens.php`, `tests/Feature/Alexa/ListarItensIntentTest.php`
- **Change**: Query com `where('finish', false)`, `orderBy('id', 'asc')`; total = pendentes; `take(10)`; `remaining = pendentes − 10` (resumo conta **apenas** pendentes — Q-11). Speech via `listItems` reescrito (T02): enumeração pt-BR com quantidades; vazio → "Sua lista está vazia."; `shouldEndSession: false` (Q-10).
- **Covers**: RF-09, RF-10 (listar mantém sessão aberta)
- **Tests**: reescrita de `tests/Feature/Alexa/ListarItensIntentTest.php`: LEITE pendente + PÃO concluído → speech contém "Leite", não contém "Pão"; sem pendentes → "Sua lista está vazia."; 12 pendentes → nomeia 10 + "e mais 2 itens"; 10 pendentes + 5 concluídos → nomeia 10 sem "e mais"; `shouldEndSession: false` em todos.
- **Risk**: Low
- **Dependencies**: T02

### T11 — Gate final: composer ci + varreduras RF-14/Q-01
- **Files**: (nenhum — validação)
- **Change**: Executar `composer ci` (Pint test-mode + PHPStan + Pest). Confirmar: `tests/Feature/Alexa/InteractionModelTest.php` intocado e passando (invocationName do JSON inalterado — RF-14 AC); `grep -c 'minha lista l. g. f.' app/Services/Alexa/Speech.php` = 0; `tests/Feature/Services/Items/UpsertItemTest.php` e testes Livewire verdes sem edição dos casos de merge (web intocado — Q-01); nenhum arquivo de `docs/agents/` ou `resources/skill/` modificado.
- **Covers**: RF-14, CT-01, CT-02, RNF-01, RNF-02 (gate geral)
- **Tests**: saída do `composer ci` verde.
- **Risk**: Low
- **Dependencies**: T01–T10

## Execution Phases
| Phase | Tasks | Parallel-safe? |
|-------|-------|----------------|
| 1 — Domínio compartilhado: UpsertItem mode set | T01 | Não (tarefa única) |
| 2 — Speech/AlexaResponse/catch-all e testes de envelope | T02, T03, T04, T05 | Parcial — T02/T03/T04 tocam arquivos distintos, mas T02→T03 são sequenciais (Speech→AlexaResponse) e T05 depende de T02/T03/T04; executar na ordem |
| 3 — Split e multi-adicionar | T06, T07 | Não — T07 depende de T06 (e de T01/T02) |
| 4 — Multi remover/marcar, listar pendentes e gate final | T08, T09, T10, T11 | Parcial — T08/T09/T10 tocam arquivos distintos e dependem de T02/T06; T11 é o gate final e depende de todos |

## Risks
| Risk | Blast radius | Mitigation | Rollback |
|------|-------------|------------|----------|
| `UpsertItem` é compartilhado com o fluxo web (Livewire) — semântica de set pode regredir o merge web | App web inteiro (adicionar/editar itens) | Default `'merge'`; casos existentes de `UpsertItemTest` e testes Livewire permanecem no gate sem edição; T01 valida set isoladamente | Reverter o parâmetro `mode` (fluxo web nunca o passa) |
| Literais pinados byte a byte (RF-01/02/03/04) — typo em pt-BR quebra o gate | Superfície Alexa | ACs copiados verbatim do SPEC em T02/T05; revisão dos literais na fase 2 antes do gate | Correção pontal do literal |
| Testes fora da lista Q-11 (`AlexaEndpointTest`, `TokenMaskingTest`) guardam literais/comportamentos antigos e quebram com RF-02/RF-04 | Gate `composer ci` | T04/T05 incluem edição mínima restrita aos casos afetados (confirmar sanção — ver Open Questions) | Restringir edição aos datasets/casos citados |
| Split por " e " sempre separa — "alho e óleo" vira 2 itens; "vinte e dois ovos" por extenso seria partido | Extração de itens em comandos compostos | Limitação aceita e documentada no SPEC (RF-11/Q-08); compostos com "de" ("pão de queijo") íntegros; casos de teste pinam o comportamento | Nenhum — decisão de produto |
| Múltiplos `ListItemMutated` por comando (um por item afetado) | Frontend web (reconcile) | `List\Index::reconcile()` recarrega a lista por evento (idempotente); paridade por item definida em CT-02 | Nenhum — comportamento especificado |
| Mudança de `shouldEndSession` false→true nas mutações muda o ciclo de sessão Alexa | UX de sessão | Comportamento desejado (RF-10); testes pinam todos os casos | Nenhum |

## Open Questions
- (Impacto médio) `TokenMaskingTest.php` e `AlexaEndpointTest.php` não estão na lista Q-11 do SPEC, mas RF-02 (literal novo do help não contém "adicionar") e RF-04 (catch-all vira envelope 200) quebram casos existentes deles. O plano os inclui como edição mínima (T04/T05) porque o gate `composer ci` exige — confirmar sanção ou tratar como follow-up com skip manual.
- (Impacto baixo) Em `mode: 'set'` sem unidade falada, a unidade existente é substituída por null (replace completo, leitura de Q-01 "no set, a unidade também é substituída"). Nenhum AC cobre set com unit null sobre item com unidade — convenção adotada; confirmar se o desejado seria preservar a unidade existente quando não falada.

## Assumptions
- Nome do novo serviço: `ItemTextSplitter` em `app/Services/Alexa/` (FLEXIBLE permite alternativa interna aos handlers; serviço dedicado escolhido por reuso RF-12/RF-13 e testabilidade).
- `ListItemMutated` é emitido apenas para itens efetivamente mutados (criado/atualizado/deletado/marcado); itens "já estava"/"já marcado" não emitem evento (CT-02 "uma vez por item afetado"). [UNVERIFIED] — inferido; o fluxo single atual emite sempre.
- `fallback()` mantém a substring "Não entendi" e `linkAccount()` mantém "vincular sua conta" para minimizar churn em `AlexaEndpointTest` (literais não pinados pelo SPEC, apenas RF-14 os restringe).
- `parseQuantity` é substituído pela preservação do `null` do extrator até a decisão do handler (mecanismo FLEXIBLE — SPEC RF-06 nota explícita).
- Frase não-vazia do listar: "Na sua lista: pão, batata e 20 ovos." (sugestão FLEXIBLE do SPEC; literal livre).
- `InteractionModelTest` permanece intocado e verde (SPEC §Context: mudar `Speech` não o quebra).