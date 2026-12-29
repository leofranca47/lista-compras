# Phases: alexa-respostas-multi-itens

Gerado por /plan a partir de PLAN.md — view executável para `./ralph.sh .spec/features/alexa-respostas-multi-itens/PHASES.md`.

## Phase 1: Domínio compartilhado — UpsertItem mode set

Antes de implementar, leia:
1. `.spec/features/alexa-respostas-multi-itens/SPEC.md` — requisitos RIGID que esta fase cobre (RF-06, Q-01)
2. `.spec/features/alexa-respostas-multi-itens/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T01 — UpsertItem: parâmetro `mode: 'merge'|'set'` (default merge)
      Arquivos: `app/Services/Items/UpsertItem.php`, `tests/Feature/Services/Items/UpsertItemTest.php`
      Mudança: Adicionar `string $mode = 'merge'` no fim de `handle()` e `__invoke()`. `'merge'` = comportamento atual (soma, preserva source/original_text/unit). `'set'` = quantity `max(1, $quantity)` e unit substituída (`$unit`, null → null); source/original_text do primeiro write mantidos. Modo inválido → `InvalidArgumentException`. Web intocado (nunca passa `mode`).
      Cobre: RF-06, Q-01
      Acceptance criteria: `handle(..., mode: 'set')` sobre ARROZ qty 1 sem unidade com qty 2/unit 'kg' → quantity 2 e unit 'kg'; set com unit null → unit null; todos os casos existentes de merge/default de `UpsertItemTest` passam sem edição; `composer ci` passa ao fim da fase.
      Testes: `tests/Feature/Services/Items/UpsertItemTest.php` — casos novos de set (replace qty+unit, unit null, invalid mode) + casos existentes de merge verdes sem edição.

## Phase 2: Speech, AlexaResponse, catch-all e testes de envelope

Antes de implementar, leia:
1. `.spec/features/alexa-respostas-multi-itens/SPEC.md` — requisitos RIGID que esta fase cobre (RF-01 a RF-04, RF-14, RNF-01, RNF-02)
2. `.spec/features/alexa-respostas-multi-itens/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T02 — Speech: reescrita completa dos literais
      Arquivos: `app/Services/Alexa/Speech.php`
      Mudança: Reescrever todos os métodos sem citar "minha lista l. g. f." (RF-14): `welcome()` = "Despensa certa. O que quer adicionar?"; novo `welcomeReprompt()` = "Pode falar o item."; `help()` = literal exato de RF-02; `stop()` = "Até logo."; `fallback()` = "Não entendi. Você pode dizer: adicione leite, ou adicione pão, batata e ovos."; `linkAccount()` = "Você precisa vincular sua conta no aplicativo da Alexa para usar a Despensa certa."; `missingItem*` neutros (prefixo "Qual item"). `itemAdded(string, ?int, ?string)`: sem quantidade → "Adicionei leite à lista."; com → "Adicionei 2 pacotes de arroz à lista." (pluralizeUnit mantido). Remover `itemMerged`; adicionar `itemAlreadyOnList`, `itemUpdated(string, int)` ("Atualizei X para 5."), builders de enumeração pt-BR (`addedList`, `alreadyOnList` estava/estavam, `removedList`, `notFoundList`, `markedList`, `itemAlreadyPurchased` "X já estava comprado.") e `listItems` rework (vazio = "Sua lista está vazia.", "e mais N itens"). Nomes minúsculos, ucfirst só no início de frase.
      Cobre: RF-01, RF-02, RF-03, RF-14, RNF-01
      Acceptance criteria: nenhum método de `Speech` retorna texto contendo "minha lista l. g. f."; `welcome()`, `help()` e `stop()` retornam os literais de RF-01/02/03 byte a byte; `itemMerged` não existe mais na classe.
      Testes: cobertos por T05 (reescrita de `tests/Feature/Alexa/AlexaResponseTest.php`).
- [ ] T03 — AlexaResponse: welcome com reprompt, stop encerra
      Arquivos: `app/Services/Alexa/AlexaResponse.php`
      Mudança: `welcome()` inclui `reprompt: Speech::welcomeReprompt()` ("Pode falar o item.") mantendo `shouldEndSession: false`. `stop()` herda o novo literal (já devolve `shouldEndSession: true`). `make()`/`ssml()`/`sessionEnded()`/cards intocados — escaping `htmlspecialchars` e formato do envelope preservados (CT-02/RNF-02).
      Cobre: RF-01, RF-03, CT-02, RNF-02
      Acceptance criteria: `AlexaResponse::welcome()` tem `response.reprompt.outputSpeech.ssml` = `<speak>Pode falar o item.</speak>` e `shouldEndSession` false; `stop()` tem `shouldEndSession` true com texto "Até logo.".
      Testes: `tests/Feature/Alexa/AlexaResponseTest.php` — casos welcome/stop reescritos em T05.
- [ ] T04 — Controller: catch-all devolve envelope Alexa válido
      Arquivos: `app/Http/Controllers/AlexaSkillController.php`, `tests/Feature/Alexa/TokenMaskingTest.php`
      Mudança: No `catch (Throwable)`, manter `Log::error` mascarado e devolver `response()->json(AlexaResponse::make('Não consegui agora. Tenta de novo.', shouldEndSession: false))` (HTTP 200) em vez do 500 com `{"message": ...}`. Respostas 400/401/403 fora do catch-all intocadas (Q-07). Atualizar o caso de erro de `TokenMaskingTest` para o novo envelope (edição mínima).
      Cobre: RF-04, CT-02, RNF-02
      Acceptance criteria: exceção no dispatch → resposta HTTP 200 com `version` "1.0" e `response.outputSpeech.ssml` contendo "Não consegui agora. Tenta de novo.", `shouldEndSession` false, corpo sem `SQLSTATE`/`RuntimeException`/`trace`/`#0`/token, `Log::error` chamado uma vez com token mascarado.
      Testes: `tests/Feature/Alexa/TokenMaskingTest.php` — caso "returns a clean error without stack trace or SQL when an exception occurs in the API route" reescrito.
- [ ] T05 — Reescrita dos testes de envelope/literais
      Arquivos: `tests/Feature/Alexa/AlexaResponseTest.php`, `tests/Feature/Alexa/AlexaEndpointTest.php`
      Mudança: `AlexaResponseTest`: manter casos estruturais (envelope v1.0 SSML, reprompt/card, sessionEnded, sem chaves internas) e reescrever literais: welcome/reprompt exatos, help exato RF-02, stop "Até logo.", `itemAdded` com/sem quantidade, `itemAlreadyOnList`/`itemUpdated` no lugar de `itemMerged`, `listItems` com enumeração e "e mais N itens". Substituir a asserção de invocação (linhas 100–107) por varredura negativa RF-14 (nenhum método de `Speech` produz "minha lista l. g. f."). Caso RNF-02 com aspas/`&`/`<>` escapados. `AlexaEndpointTest`: Launch → contém "Despensa certa"; dataset help → "adicione"; stop/cancel/fallback datasets compatíveis.
      Cobre: RF-01, RF-02, RF-03, RF-04, RF-14, RNF-01, RNF-02
      Acceptance criteria: `tests/Feature/Alexa/AlexaResponseTest.php` e `tests/Feature/Alexa/AlexaEndpointTest.php` passam com os novos literais; nenhum teste restante exige "minha lista l. g. f." em Speech; `composer ci` passa ao fim da fase.
      Testes: `tests/Feature/Alexa/AlexaResponseTest.php`, `tests/Feature/Alexa/AlexaEndpointTest.php` — casos acima.

## Phase 3: Split e multi-adicionar

Antes de implementar, leia:
1. `.spec/features/alexa-respostas-multi-itens/SPEC.md` — requisitos RIGID que esta fase cobre (RF-05, RF-06, RF-10, RF-11, RF-12, CT-02)
2. `.spec/features/alexa-respostas-multi-itens/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T06 — ItemTextSplitter: split multi-item (novo serviço Alexa)
      Arquivos: `app/Services/Alexa/ItemTextSplitter.php` (novo), `tests/Feature/Alexa/ItemTextSplitterTest.php` (novo)
      Mudança: Novo serviço na camada Alexa: `split(string $text): array` — separar por vírgula; separar por " e " (com espaços) dentro de cada segmento, sempre; aparar e descartar vazios; dedupe order-preserving por produto normalizado (`mb_strtoupper(trim())`), primeira ocorrência vence. Slot só-separadores → `[]`.
      Cobre: RF-11
      Acceptance criteria: "1 pão, 1 batata, 20 ovos" → 3 partes; "pão, batata e ovos" → 3; "pão de queijo" → 1; "leite, leite" → 1; "pão,, batata" → 2; "alho e óleo" → 2; "2 pães e 3 pães" → 1 ("2 pães"); ", , e" → `[]`.
      Testes: `tests/Feature/Alexa/ItemTextSplitterTest.php` — os 8 ACs de RF-11.
- [ ] T07 — AdicionarItem: multi-item, set, sem clobber, ordem canônica
      Arquivos: `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `tests/Feature/Alexa/AdicionarItemIntentTest.php`
      Mudança: Injetar `ItemTextSplitter`; split do slot; `[]` → reprompt `missingItem` com `shouldEndSession: false`, zero mutações. Por parte: extrator com sinal `quantity === null` preservado (remover/retrabalhar `parseQuantity`); pré-busca de existentes por produto normalizado sem filtro `finish` (Q-09). Inexistente → `UpsertItem mode: 'set'` (cria) → adicionado; existente + qty igual ou não falada → sem mutação (sem clobber) → já estava; existente + qty diferente → `mode: 'set'` (substitui qty E unit) → atualizado. `ListItemMutated` 'updated' por item criado/atualizado (sem evento para já-estava). Speech ordem canônica: `addedList` → `alreadyOnList` → `itemUpdated` por item. `shouldEndSession: true`.
      Cobre: RF-05, RF-06, RF-10, RF-11, RF-12, CT-02
      Acceptance criteria: "adicione leite" em vazia → qty 1, "Adicionei leite à lista.", `shouldEndSession` true; "2 pacotes de arroz" → "Adicionei 2 pacotes de arroz à lista."; leite qty1 + "adicione leite" → sem mutação, "Leite já estava na lista."; leite qty2 + "5 leites" → quantity 5, "Atualizei leite para 5."; "1 pão, 1 batata, 20 ovos" em vazia → 3 itens (1, 1, 20), "Adicionei pão, batata e 20 ovos à lista."; arroz novo + pão já estava + leite atualizado → "Adicionei arroz à lista. Pão já estava na lista. Atualizei leite para 5." com 2 broadcasts; ", , e" → reprompt, `shouldEndSession` false, zero mutações; `composer ci` passa ao fim da fase.
      Testes: `tests/Feature/Alexa/AdicionarItemIntentTest.php` — reescrita completa com os ACs de RF-05/RF-06/RF-12 + slot vazio/só-separadores + contagem de broadcasts + isolamento entre usuários.

## Phase 4: Multi remover/marcar, listar pendentes e gate final

Antes de implementar, leia:
1. `.spec/features/alexa-respostas-multi-itens/SPEC.md` — requisitos RIGID que esta fase cobre (RF-07, RF-08, RF-09, RF-10, RF-13, RF-14, CT-01, CT-02)
2. `.spec/features/alexa-respostas-multi-itens/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T08 — RemoverItem: multi-item com agrupamento de inexistentes
      Arquivos: `app/Services/Alexa/IntentHandlers/RemoverItem.php`, `tests/Feature/Alexa/RemoverItemIntentTest.php`
      Mudança: Split do slot; `[]` → reprompt `missingItemToRemove`, `shouldEndSession: false`, sem mutação. Por parte: match por produto normalizado (regra atual); encontrado → soft-delete + `ListItemMutated` 'deleted' por item. Speech ordem canônica: `removedList` (enumeração) → `notFoundList` (agrupada, estava/estavam). `shouldEndSession: true`.
      Cobre: RF-07, RF-10, RF-13
      Acceptance criteria: "remova leite" com LEITE → soft-delete, "Removi leite da lista.", `shouldEndSession` true; sem LEITE → "Leite não estava na lista.", zero mutações; "remova pão e leite" ambos → 2 deletes, "Removi pão e leite da lista."; "remova arroz e leite" nenhum → "Arroz e leite não estavam na lista.", zero mutações.
      Testes: `tests/Feature/Alexa/RemoverItemIntentTest.php` — reescrita com os ACs de RF-07/RF-13 + slot vazio.
- [ ] T09 — MarcarComprado: multi-item com já-marcado em frase própria
      Arquivos: `app/Services/Alexa/IntentHandlers/MarcarComprado.php`, `tests/Feature/Alexa/MarcarCompradoIntentTest.php`
      Mudança: Split do slot; `[]` → reprompt `missingItemToMark`, `shouldEndSession: false`, sem mutação. Por parte: match normalizado. Pendente → `finish = true` + `ListItemMutated` 'toggled' por item; inexistente → grupo `notFoundList`; já marcado → `itemAlreadyPurchased` ("X já estava comprado.") por item. Speech ordem canônica: `markedList` → `notFoundList` → `itemAlreadyPurchased` por item. `shouldEndSession: true`.
      Cobre: RF-08, RF-10, RF-13
      Acceptance criteria: "marque leite" pendente → finish true, "Marquei leite como comprado.", `shouldEndSession` true; sem LEITE → "Leite não estava na lista."; "marque pão e leite" sem LEITE → "Marquei pão como comprado. Leite não estava na lista."; LEITE pendente + PÃO já marcado → "Marquei leite como comprado. Pão já estava comprado." sem mutação em PÃO.
      Testes: `tests/Feature/Alexa/MarcarCompradoIntentTest.php` — reescrita com os ACs de RF-08/RF-13 + slot vazio.
- [ ] T10 — ListarItens: apenas pendentes, resumo conta só pendentes
      Arquivos: `app/Services/Alexa/IntentHandlers/ListarItens.php`, `tests/Feature/Alexa/ListarItensIntentTest.php`
      Mudança: Query `where('finish', false)`, `orderBy('id', 'asc')`; total = pendentes; `take(10)`; `remaining = pendentes − 10`. Speech via `listItems` reescrito (enumeração pt-BR com quantidades); vazio → "Sua lista está vazia."; `shouldEndSession: false`.
      Cobre: RF-09, RF-10
      Acceptance criteria: LEITE pendente + PÃO concluído → speech contém "Leite" e não contém "Pão"; sem pendentes → "Sua lista está vazia."; 12 pendentes → nomeia 10 + "e mais 2 itens"; 10 pendentes + 5 concluídos → nomeia 10 sem "e mais"; `shouldEndSession: false` em todos os casos.
      Testes: `tests/Feature/Alexa/ListarItensIntentTest.php` — reescrita com os ACs de RF-09.
- [ ] T11 — Gate final: composer ci + varreduras RF-14/Q-01
      Arquivos: (nenhum — validação)
      Mudança: Executar `composer ci` (Pint test-mode + PHPStan + Pest). Confirmar `tests/Feature/Alexa/InteractionModelTest.php` intocado e passando; `grep -c 'minha lista l. g. f.' app/Services/Alexa/Speech.php` = 0; `tests/Feature/Services/Items/UpsertItemTest.php` e testes Livewire verdes sem edição dos casos de merge (web intocado); nenhum arquivo de `docs/agents/` ou `resources/skill/` modificado.
      Cobre: RF-14, CT-01, CT-02, RNF-01, RNF-02
      Acceptance criteria: `composer ci` sai com código 0; `InteractionModelTest` passa sem diff em `resources/skill/interaction-model.json`; varredura RF-14 sem ocorrências em `Speech.php`.
      Testes: saída verde de `composer ci`.