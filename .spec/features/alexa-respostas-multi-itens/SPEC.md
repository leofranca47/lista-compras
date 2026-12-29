# SPEC: alexa-respostas-multi-itens

## Metadata
- Source: developer description via /plan
- Service: lista-compras (monolito Laravel 12)
- Tier: standard
- Version: 1.1
- Architecture references: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md`
- Marcadores não resolvidos: 0 (a–g e Q-01–Q-11 resolvidos em v1.1 — ver "Decisões" no Context)

## Context

A skill Alexa "Lista de Compras LGF" (endpoint `POST /api/alexa`, verificado em `routes/api.php:7-10`) hoje responde com textos longos que explicam o funcionamento da skill, não encerra a sessão após ações de mutação e processa apenas um item por comando. O usuário quer uso rápido na cozinha: respostas curtas, confirmação falada do que foi feito e vários itens num único comando ("adicione 1 pão, 1 batata, 20 ovos").

Regras de arquitetura que esta SPEC obedece (fontes: `docs/agents/architecture.md` — tabela "Layer responsibilities"; `docs/agents/domain_rules.md`; `AGENTS.md` §§2–3):

1. **Alexa services** (`app/Services/Alexa/`) são donos de extração de texto livre, dispatch de intents e construção de speech/resposta — **não** persistem itens (delegam a `UpsertItem`). O split multi-item pertence a esta camada.
2. **Domínio compartilhado** (`app/Services/Items/UpsertItem.php`) é dono da decisão criar-vs-merge. Hoje: item existente **sempre soma** quantidade (`app/Services/Items/UpsertItem.php:39-41`), nunca substitui. Decisão v1.1 (Q-01): `UpsertItem` passa a aceitar `mode: 'merge'|'set'` com **default `'merge'`** — fluxo web intocado; upserts originados por voz usam `'set'`, e no set a **unidade também é substituída**. Semântica é RIGID (RF-06); mecanismo é FLEXIBLE.
3. **HTTP** (`AlexaSkillController`) é dono do envelope JSON; o catch-all atual devolve HTTP 500 com `{"message": "Não foi possível processar a requisição."}` (`app/Http/Controllers/AlexaSkillController.php:75-85`) — **não é um envelope Alexa válido**. RF-04 o corrige.
4. Slot vazio/ausente em intent com slot → reprompt sem mutação (regra atual, mantida — `docs/agents/domain_rules.md` "Alexa intent matrix").
5. Strings voltadas ao usuário em pt-BR; testes Pest em `tests/Feature/Alexa/` espelhando estrutura existente; mudanças mínimas; gate `composer ci` (AGENTS.md).

Verificações que delimitam o escopo:

- `tests/Feature/Alexa/InteractionModelTest.php:3-23` guarda o `invocationName` do **JSON** (`minha lista l. g. f.`), não os textos de `Speech.php` — mudar Speech não quebra esse teste, e o modelo de interação não muda.
- `Speech.php` atual cita a invocação em `welcome`/`help`/`fallback`/`linkAccount` (`app/Services/Alexa/Speech.php:9,14,24,29`) — decisão v1.1 (Q-02): **nenhum texto de `Speech` cita mais "minha lista l. g. f."**; textos que citam marca usam "Despensa certa", os demais são neutros (RF-14). O `invocationName` do JSON permanece intocado (fora de escopo, `InteractionModelTest` não muda).
- `ListarItens` hoje fala **todos** os itens (inclusive concluídos, ordenados `finish asc, id asc`, limite 10) (`app/Services/Alexa/IntentHandlers/ListarItens.php:20-27`); o AC-5 restringe aos **pendentes**.

### Decisões sobre as discrepâncias (a)–(g) do router e Q-01–Q-11 (v1.1)

- **(a) Invocation name** — RESOLVIDA (Q-02): nenhum texto de `Speech` cita mais "minha lista l. g. f."; textos com marca usam "Despensa certa", os demais são neutros (RF-14). `AlexaResponseTest` é reescrito por completo para os novos literais (in-scope, Q-11).
- **(b) Semântica de merge** — RESOLVIDA (Q-01): `UpsertItem` ganha `mode: 'merge'|'set'`, default `'merge'` (web intocado); voz passa `'set'`, e no set a unidade também é substituída (RF-06).
- **(c) Split** — RESOLVIDA em RF-11: vírgula sempre separa; " e " (com espaços) **sempre** separa — limitação aceita e documentada no RF ("alho e óleo" vira 2 itens); só compostos com "de" ("pão de queijo") ficam íntegros; slot só-separadores → slot ausente (reprompt RF-10); dedupe order-preserving, **primeira ocorrência vence** (quantidade/unidade da primeira).
- **(d) Formato multi** — RESOLVIDA em RF-12/RF-13 com ordem canônica (Q-04/Q-06): adicionados em frase de enumeração pt-BR → existentes-iguais agrupados ("X e Y já estavam na lista.") → um "Atualizei X para {quantidade}." por item atualizado; em remove/mark: mutados primeiro → inexistentes agrupados ("X e Y não estavam na lista.") → já-marcado em frase própria.
- **(e) Quantidade default 1 sobre existente** — RESOLVIDA (Q-03): **sem clobber** — quantidade não falada (extrator `quantity === null`) + item existente → trata como "igual": sem mutação, "X já estava na lista." O sinal "não dito" vs "dito 1" é preservado do extrator até o handler (`parseQuantity` atual o descarta) (RF-06).
- **(f) Speech atual** — `itemMerged` ("Somei X, totalizando Y") é **substituído** pelos novos literais; `pluralizeUnit` é mantido.
- **(g) Estrutura dos handlers** — HOW → FLEXIBLE (camada de split antes do handler vs. split dentro de cada handler).
- **(Q-07) Erro** — RF-04 cobre **apenas** o catch-all `Throwable`; as respostas 400/401/403 não-envelope do controller permanecem como estão (follow-up fora de escopo).
- **(Q-09) Item concluído no adicionar** — casamento por produto **sem filtrar `finish`** (regra atual mantida); concluído + "já estava" é limitação registrada (RF-06).
- **(Q-10) Listar** — `shouldEndSession = false` após listar (RF-09).
- **(Q-11) Testes** — a edição dos testes existentes em `tests/Feature/Alexa/` (AlexaResponseTest, AdicionarItemIntentTest, RemoverItemIntentTest, MarcarCompradoIntentTest, ListarItensIntentTest) é in-scope (ACs 1–9 sancionam os novos comportamentos); o resumo do listar ("e mais N itens") conta **apenas itens pendentes** (RF-09).

## AS IS — Estado atual

```mermaid
flowchart LR
  Echo["Echo device"] -->|"POST /api/alexa"| Ctrl["AlexaSkillController"]
  Ctrl -->|"LaunchRequest"| Welcome["AlexaResponse::welcome - texto longo explicativo"]
  Ctrl -->|"Throwable"| Err["HTTP 500 - JSON message (envelope invalido)"]
  Ctrl -->|"IntentRequest"| Disp["IntentDispatcher"]
  Disp --> Add["AdicionarItem - slot item unico"]
  Add --> Ext["QuantityUnitExtractor"]
  Ext --> Upsert["UpsertItem - merge sempre soma quantidade"]
  Upsert --> Ev["ListItemMutated - canal list.userId"]
  Upsert --> Spk["Speech::itemAdded / Speech::itemMerged"]
  Spk --> Resp["resposta com shouldEndSession false"]
  Disp --> Rem["RemoverItem / MarcarComprado - slot unico"]
  Disp --> Lst["ListarItens - todos os itens, inclusive concluidos"]
  Rem --> Resp
  Lst --> Resp
```

Fluxo atual do slice Alexa: verificação e throttle intactos (fora de escopo); `LaunchRequest` responde texto longo; mutações sempre somam quantidade e nunca encerram a sessão; erro inesperado devolve HTTP 500 com JSON que não é envelope Alexa; listar fala itens concluídos também.

## TO BE — Estado proposto

```mermaid
flowchart LR
  Echo["Echo device"] -->|"POST /api/alexa"| Ctrl["AlexaSkillController"]
  Ctrl -->|"LaunchRequest"| NEWWelcome["welcome curto (alterado) - RF-01"]
  Ctrl -->|"Throwable"| NEWErr["resposta Alexa valida (alterado) - RF-04"]
  Ctrl -->|"IntentRequest"| Disp["IntentDispatcher"]
  Disp --> Split["NEW_ItemTextSplitter (novo) - RF-11"]
  Split --> Add["AdicionarItem (alterado) - RF-05, RF-06, RF-12"]
  Add --> Ext["QuantityUnitExtractor aplicado por parte"]
  Ext --> Upsert["UpsertItem - set para voz (alterado) - RF-06"]
  Upsert --> Ev["ListItemMutated por item - canal list.userId"]
  Upsert --> NEWSpk["Speech - uma frase por acao (alterado) - RF-05 a RF-13"]
  NEWSpk --> NEWEnd["shouldEndSession true pos-mutacao (alterado) - RF-10"]
  Disp --> Rem["RemoverItem / MarcarComprado (alterados) - RF-07, RF-08, RF-13"]
  Disp --> Lst["ListarItens (alterado) - so pendentes - RF-09"]
```

Nós novos/alterados e os ids RIGID que realizam: `NEW_ItemTextSplitter` (novo) realiza RF-11; `AdicionarItem` (alterado) realiza RF-05, RF-06 e RF-12; `UpsertItem` com set para voz (alterado) realiza RF-06; `Speech` com uma frase por ação (alterado) realiza RF-05 a RF-13; encerramento de sessão pós-mutação (alterado) realiza RF-10; resposta de erro válida (alterada) realiza RF-04; welcome curto (alterado) realiza RF-01; `RemoverItem`/`MarcarComprado`/`ListarItens` (alterados) realizam RF-07, RF-08, RF-09 e RF-13.

## Scope
- **In**: textos e envelope de resposta da superfície Alexa (`Speech`, `AlexaResponse`, `AlexaSkillController` catch-all, `IntentHandlers/`); split multi-item e dedupe no slot `item`; semântica set-vs-merge para upserts originados por voz em `UpsertItem` (mode `'set'`); encerramento de sessão pós-ação; testes Pest em `tests/Feature/Alexa/`, **incluindo reescrita dos testes existentes que guardam literais/comportamentos antigos** (AlexaResponseTest, AdicionarItemIntentTest, RemoverItemIntentTest, MarcarCompradoIntentTest, ListarItensIntentTest — Q-11).
- **Out**: `resources/skill/interaction-model.json` e invocation name (guardados por `tests/Feature/Alexa/InteractionModelTest.php`); OAuth/Passport; verificação de assinatura e middleware `VerifyAlexaRequest`; rate limiting; canal/infra de broadcast; textos de ajuda do app web; **comportamento do fluxo web (Livewire `List\Index::save`) — permanece com merge-soma (`mode` default `'merge'`, Q-01)**; respostas 400/401/403 não-envelope do controller (follow-up, Q-07).

## RIGID (Non-Negotiable)

### Functional Requirements

- RF-01 [Event-driven]: Quando o backend receber um `LaunchRequest` válido (request.type = "LaunchRequest"), o sistema deve responder exatamente "Despensa certa. O que quer adicionar?" com reprompt "Pode falar o item.", mantendo a sessão aberta, sem nenhum texto que explique o funcionamento da skill.
  - AC: `response.outputSpeech` decodificado = "Despensa certa. O que quer adicionar?"; `response.reprompt.outputSpeech` decodificado = "Pode falar o item."; `response.shouldEndSession` = false; a resposta NÃO contém "Eu sou a skill" nem "pacotes de arroz".
- RF-02 [Event-driven]: Quando o backend receber `AMAZON.HelpIntent`, o sistema deve responder exatamente "Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado.", mantendo a sessão aberta.
  - AC: outputSpeech decodificado = literal acima, byte a byte; `shouldEndSession` = false.
- RF-03 [Event-driven]: Quando o backend receber `AMAZON.StopIntent` ou `AMAZON.CancelIntent`, o sistema deve responder exatamente "Até logo." e encerrar a sessão.
  - AC: para ambos os intents, outputSpeech decodificado = "Até logo." e `shouldEndSession` = true.
- RF-04 [Unwanted]: Quando uma exceção não tratada ocorrer durante o processamento de um request Alexa, o sistema deve responder um envelope Alexa válido (HTTP 200, `version` "1.0", `outputSpeech` SSML) com o texto "Não consegui agora. Tenta de novo.", sem stack trace, nome de classe de exceção, mensagem de exceção ou qualquer detalhe técnico no payload, mantendo a sessão aberta para nova tentativa.
  - AC: resposta de erro tem status HTTP 200, chave `version` = "1.0" e `response.outputSpeech.ssml` contendo "Não consegui agora. Tenta de novo."; o corpo NÃO contém o nome da exceção lançada nem "Não foi possível processar a requisição."; `shouldEndSession` = false.
- RF-05 [Event-driven]: Quando o backend processar `AdicionarItemIntent` com slot `item` contendo um único item novo (não presente na lista do usuário), o sistema deve persisti-lo (floor de quantidade 1, unchanged) e responder "Adicionei {quantidade} {item} à lista." — onde {quantidade} inclui a unidade quando houver (pluralizada, comportamento atual de `pluralizeUnit`), e a quantidade NÃO é falada quando nenhum número foi dito ("Adicionei leite à lista.") — encerrando a sessão.
  - AC: "adicione leite" (sem quantidade) → item criado quantity 1, speech = "Adicionei leite à lista."; "adicione 2 pacotes de arroz" → quantity 2, unit "pacote", speech = "Adicionei 2 pacotes de arroz à lista."; `shouldEndSession` = true.
- RF-06 [State-driven]: Enquanto o slot `item` de `AdicionarItemIntent` referenciar um produto já existente na lista do usuário (match pelo produto normalizado, sem filtrar `finish` — regra atual; limitação registrada: item concluído casa como existente embora o listar o omita), o sistema NÃO deve duplicar o item. A quantidade falada é comparada à existente: **igual ou não falada** → sem mutação de quantidade, confirmação "X já estava na lista."; **diferente** → a quantidade do item é **substituída** (set, não soma) e a unidade também é substituída pela falada (quando houver), com confirmação "Atualizei X para {quantidade}." Quantidade não falada (extrator `quantity === null`) **nunca causa clobber**: preserva a quantidade existente.
  - AC: item LEITE quantity 1 + "adicione leite" → continua quantity 1, speech = "Leite já estava na lista."; item LEITE quantity 2 + "adicione 5 leites" → quantity vira 5 (não 7), speech = "Atualizei leite para 5."; item LEITE quantity 5 + "adicione leite" (sem quantidade) → continua quantity 5 (sem clobber para 1), speech = "Leite já estava na lista."; item ARROZ sem unidade quantity 1 + "adicione 2 kg de arroz" → quantity 2 e unit "kg", speech = "Atualizei arroz para 2."
  - O sinal "quantidade não dita" vs "dita" deve ser preservado do extrator até o handler (`parseQuantity` atual o descarta em `app/Services/Alexa/IntentHandlers/AdicionarItem.php:88-107` — o ajuste do mecanismo é FLEXIBLE).
- RF-07 [Event-driven]: Quando o backend processar `RemoverItemIntent` com slot `item` de um único produto, o sistema deve responder "Removi X da lista." e soft-deletar o item (com broadcast, regra atual); se o produto não existir, responder "X não estava na lista." sem mutação. Em ambos os casos encerra a sessão.
  - AC: "remova leite" com LEITE existente → item soft-deletado, speech = "Removi leite da lista.", `shouldEndSession` = true; sem LEITE → nenhuma mutação, speech = "Leite não estava na lista.", `shouldEndSession` = true.
- RF-08 [Event-driven]: Quando o backend processar `MarcarCompradoIntent` com slot `item` de um único produto, o sistema deve responder "Marquei X como comprado." e marcar `finish = true` (broadcast, regra atual); se o produto não existir, responder "X não estava na lista." sem mutação. Em ambos os casos encerra a sessão. O caso já-marcado mantém o speech atual de already-purchased.
  - AC: "marque leite como comprado" com LEITE pendente → finish = true, speech = "Marquei leite como comprado.", `shouldEndSession` = true; sem LEITE → speech = "Leite não estava na lista.", `shouldEndSession` = true.
- RF-09 [State-driven]: Enquanto a lista do usuário tiver itens pendentes, `ListarItensIntent` deve falar apenas os itens pendentes (`finish = false`, ordem `id asc`, limite 10, resumo dos restantes — regra atual de limite preservada, com total e resumo contando **apenas itens pendentes**) em formato curto de enumeração pt-BR com as quantidades; quando não houver itens pendentes, o sistema deve responder exatamente "Sua lista está vazia.". A sessão permanece aberta (`shouldEndSession = false`).
  - AC: com itens LEITE (pendente) e PÃO (finish = true), o speech contém "Leite" e NÃO contém "Pão"; lista sem pendentes → speech = "Sua lista está vazia."; `shouldEndSession` = false; com 12 pendentes, o speech nomeia 10 e resume os 2 restantes; com 10 pendentes e 5 concluídos, o speech nomeia os 10 sem resumo ("e mais" não aparece — concluídos não entram na contagem).
- RF-10 [State-driven]: Enquanto uma intent de mutação (`AdicionarItemIntent`, `RemoverItemIntent`, `MarcarCompradoIntent`) concluir seu processamento — sucesso, item já existente, atualização ou item não encontrado — a resposta deve ter `shouldEndSession = true`, sem perguntar se o usuário quer adicionar mais algo; quando o slot `item` estiver ausente ou vazio, o sistema deve responder reprompt sem mutação e com `shouldEndSession = false` (regra atual).
  - AC: toda resposta de mutação concluída tem `shouldEndSession = true` e não contém "quer adicionar mais"; slot vazio em qualquer intent com slot → reprompt presente, `shouldEndSession = false`, zero mutações no banco.
- RF-11 [Event-driven]: Quando o slot `item` de qualquer intent com slot contiver múltiplos itens, o sistema deve dividi-lo: (1) separar por vírgula; (2) separar por " e " (com espaços) dentro de cada segmento — **sempre**, inclusive dentro de nomes de produto (limitação aceita e documentada: "alho e óleo" vira 2 itens; apenas compostos com "de", como "pão de queijo", permanecem íntegros, pois não contêm " e " com espaços); (3) aparar espaços e descartar partes vazias; (4) ignorar duplicados dentro do mesmo comando por produto normalizado, **primeira ocorrência vence** (quantidade e unidade da primeira ocorrência). Se após o split nenhuma parte restar (slot só-separadores, ex.: ", , e"), o slot é tratado como ausente: reprompt sem mutação e `shouldEndSession = false` (RF-10).
  - AC: slot "1 pão, 1 batata, 20 ovos" → 3 partes; slot "pão, batata e ovos" → 3 partes; slot "pão de queijo" → 1 parte; slot "leite, leite" → 1 parte única ("leite"); slot "pão,, batata" → 2 partes; slot "alho e óleo" → 2 partes ("alho", "óleo" — limitação documentada); slot "2 pães e 3 pães" → 1 parte ("2 pães", quantidade 2 — primeira ocorrência vence); slot ", , e" → tratado como slot ausente: reprompt presente, `shouldEndSession` = false, zero mutações.
- RF-12 [Event-driven]: Quando `AdicionarItemIntent` receber múltiplos itens (pós-split de RF-11), o sistema deve aplicar o `QuantityUnitExtractor` por parte, persistir todos os itens novos do usuário autenticado (um `ListItemMutated` por item afetado, no canal privado atual) e confirmar na **ordem canônica** (Q-04): (i) frase de enumeração pt-BR dos adicionados (2 itens → "Adicionei X e Y à lista."; 3+ → "Adicionei X, Y e Z à lista."; frase omitida se nenhum for novo); (ii) frase agrupada dos existentes com quantidade igual ou não falada ("X já estava na lista." / "X e Y já estavam na lista."); (iii) uma frase "Atualizei X para {quantidade}." por item atualizado (set de RF-06). `shouldEndSession = true`.
  - AC: "adicione 1 pão, 1 batata, 20 ovos" em lista vazia → 3 itens com quantidades 1, 1 e 20, speech = "Adicionei pão, batata e 20 ovos à lista.", `shouldEndSession` = true; com PÃO já existente (qty 1), "adicione pão, batata e ovos" → speech = "Adicionei batata e ovos à lista. Pão já estava na lista."; com PÃO e BATATA já existentes (qty 1), "adicione pão e batata" → speech = "Pão e batata já estavam na lista." e zero itens novos; com PÃO existente (qty 1) e LEITE existente (qty 2), "adicione arroz, pão e 5 leites" → ARROZ criado (qty 1), PÃO sem mutação, LEITE quantity vira 5, speech = "Adicionei arroz à lista. Pão já estava na lista. Atualizei leite para 5."
- RF-13 [Event-driven]: Quando `RemoverItemIntent` ou `MarcarCompradoIntent` receberem múltiplos itens (pós-split de RF-11), o sistema deve processar cada parte (match por produto normalizado, regra atual por parte), executar as mutações existentes, emitir um `ListItemMutated` por item afetado e confirmar na **ordem canônica** (Q-06): (i) frase de enumeração pt-BR dos mutados ("Removi X e Y da lista." / "Marquei X e Y como comprado."); (ii) frase agrupada dos inexistentes ("X não estava na lista." / "X e Y não estavam na lista."); (iii) no `MarcarCompradoIntent`, uma frase própria por item já marcado ("X já estava comprado."). `shouldEndSession = true`.
  - AC: "remova pão e leite" com ambos existentes → 2 soft-deletes, speech = "Removi pão e leite da lista.", `shouldEndSession` = true; "marque pão e leite" sem LEITE → PÃO marcado, speech = "Marquei pão como comprado. Leite não estava na lista.", `shouldEndSession` = true; "remova arroz e leite" com nenhum existente → zero mutações, speech = "Arroz e leite não estavam na lista.", `shouldEndSession` = true; "marque pão e leite" com LEITE pendente e PÃO já marcado (finish = true) → LEITE marcado, PÃO sem mutação, speech = "Marquei leite como comprado. Pão já estava comprado.", `shouldEndSession` = true.
- RF-14 [Unwanted]: Nenhum texto falado ou reprompt da superfície Alexa cita a invocação "minha lista l. g. f." — os textos que citam marca usam "Despensa certa"; os demais são neutros (sem citação de invocação). Isso vale para **todos** os métodos de `Speech` (welcome, help, stop, fallback, linkAccount, missingItem*, confirmações), reescritos nesta feature. O `invocationName` do `interaction-model.json` permanece "minha lista l. g. f." (fora de escopo).
  - AC: a saída de todos os métodos de `Speech` NÃO contém a substring "minha lista l. g. f." (verificado por teste, substituindo a asserção atual de `tests/Feature/Alexa/AlexaResponseTest.php:103-106`); `tests/Feature/Alexa/InteractionModelTest.php` permanece intocado e passando (invocationName do JSON inalterado).

### Contracts

- CT-01: Superfície HTTP inalterada: `POST /api/alexa` com pipeline atual (`VerifyAlexaRequest` + `throttle:alexa`, verificado em `routes/api.php:7-10`). Nenhum endpoint, rota ou middleware novo.
- CT-02: Formato de resposta permanece o envelope Alexa Skills Kit existente (`version` "1.0"; `response.outputSpeech` SSML escapado; `response.shouldEndSession`; `response.reprompt` quando presente — `app/Services/Alexa/AlexaResponse.php:11-36`). Nenhum campo novo no payload de resposta; evento `ListItemMutated` no canal privado `list.{userId}` emitido uma vez por item afetado (paridade com o comportamento single atual).

### Non-Functional Requirements

- RNF-01: Todos os textos falados e reprompts desta feature estão em pt-BR (convenção do repositório, AGENTS.md §2).
  - AC: inspeção dos literais em `Speech`/`AlexaResponse` — 100% pt-BR, sem strings em inglês.
- RNF-02: O envelope de resposta preserva o escaping SSML atual (`htmlspecialchars` em `AlexaResponse::ssml`), inclusive para os novos literais e para a resposta de erro de RF-04.
  - AC: resposta contendo item com aspas/&E/<> produz ssml escapado idêntico ao comportamento atual do envelope.

## FLEXIBLE (Implementation Suggestions)

- **Split**: novo serviço em `app/Services/Alexa/` (ex.: `ItemTextSplitter`) aplicado antes de `AdicionarItem`/`RemoverItem`/`MarcarComprado` — a camada Alexa já é dona da extração de texto livre (architecture.md, "Layer responsibilities"). Alternativa: split interno a cada handler.
- **`UpsertItem`**: parameterizar modo de operação (`mode: 'merge' | 'set'`, default `'merge'` — decidido em v1.1/Q-01) em vez de duplicar o serviço — preserva a delegação Livewire→UpsertItem (web intocado, merge) e Alexa→UpsertItem (passa `'set'`; o set substitui também a unidade).
- **`Speech`**: substituir `itemMerged` por `itemAlreadyOnList(string $item)` e `itemUpdated(string $item, int $quantity)`; manter `pluralizeUnit`; adicionar um builder de enumeração pt-BR ("X e Y" / "X, Y e Z") reutilizado por RF-12/RF-13 e opcionalmente por RF-09; reescrever `fallback`/`linkAccount`/`missingItem*` sem a invocação antiga (marca "Despensa certa" ou neutros — RF-14).
- **`parseQuantity`/extrator**: preservar o sinal "quantidade não dita" (`null`) até o handler (RF-06); o formato do mecanismo (nullable no retorno do extrator, parâmetro opcional, etc.) é livre.
- **Erro do controller**: o catch-all de `AlexaSkillController` devolve `AlexaResponse::make('Não consegui agora. Tenta de novo.', shouldEndSession: false)` em vez do JSON 500 — o log de erro (`Log::error` mascarado) permanece. Apenas o catch-all (Q-07); 400/401/403 ficam como estão.
- **Listar**: frase curta sugerida para RF-09 não-vazia: "Na sua lista: pão, batata e 20 ovos." (literal exato é livre; RF-09 pina só conteúdo e o literal da lista vazia).
- **Tests**: espelhar `tests/Feature/Alexa/` existente, usando `AlexaRequestFactory` (AGENTS.md §3); reescrever os testes existentes que guardam literais/comportamentos antigos (Q-11: AlexaResponseTest, AdicionarItemIntentTest, RemoverItemIntentTest, MarcarCompradoIntentTest, ListarItensIntentTest — ex.: shouldEndSession false→true, "Não encontrei"→"não estava na lista", concluídos no speech do listar, asserção de invocação em Speech); `InteractionModelTest` permanece intocado; `composer ci` deve passar.

## Acceptance Criteria Summary
| ID | Criterion | Testable? |
|----|-----------|-----------|
| RF-01 | Launch curto "Despensa certa." + reprompt "Pode falar o item.", sessão aberta | Sim |
| RF-02 | Help = 1 frase com exemplos, literal exato | Sim |
| RF-03 | Stop/Cancel = "Até logo." + shouldEndSession true | Sim |
| RF-04 | Erro inesperado = envelope Alexa válido, "Não consegui agora. Tenta de novo.", sem detalhe técnico | Sim |
| RF-05 | Adicionar 1 novo: literal com/sem quantidade, unidade pluralizada, sessão encerrada | Sim |
| RF-06 | Existente: igual/não falada → "já estava" sem mutação; diferente → set (quantidade+unidade) + "Atualizei X para N" | Sim |
| RF-07 | Remover 1: "Removi X da lista." / "X não estava na lista." | Sim |
| RF-08 | Marcar 1: "Marquei X como comprado." / "X não estava na lista." | Sim |
| RF-09 | Listar: só pendentes, ≤10 + resumo (conta só pendentes); vazia = "Sua lista está vazia."; shouldEndSession false | Sim |
| RF-10 | Mutação concluída → shouldEndSession true; slot vazio → reprompt, sem mutação | Sim |
| RF-11 | Split: vírgula + " e " sempre (limitação "alho e óleo" documentada); vazios descartados; duplicados: primeira ocorrência vence; slot só-separadores = ausente | Sim |
| RF-12 | Multi-add: ordem canônica (adicionados → agrupados já-estavam → um "Atualizei X para N." por item); broadcast por item | Sim |
| RF-13 | Multi remove/mark: mutados → inexistentes agrupados → já-marcado frase própria ("X já estava comprado.") | Sim |
| RF-14 | Nenhum texto de Speech cita "minha lista l. g. f."; marca "Despensa certa" ou neutros; invocationName do JSON intacto | Sim |
| RNF-01 | Strings 100% pt-BR | Sim |
| RNF-02 | Escaping SSML preservado nos novos literais | Sim |

## Distribution by Repo (if multi-repo)

Mono-repo (`lista-compras`) — não aplicável.