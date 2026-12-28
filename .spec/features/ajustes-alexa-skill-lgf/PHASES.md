# Phases: ajustes-alexa-skill-lgf

Gerado por /plan a partir de PLAN.md — view executável para `./ralph.sh .spec/features/ajustes-alexa-skill-lgf/PHASES.md`.

## Phase 1: Fundação do slot único (env/config + extrator + handler)

Antes de implementar, leia:
1. `.spec/features/ajustes-alexa-skill-lgf/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/ajustes-alexa-skill-lgf/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T01 — Rename da env do Skill ID e nome do client OAuth
      Arquivos: `config/alexa.php`, `.env.example`
      Mudança: `config/alexa.php:15` passa a ler `env('ALEXA_SKILL_ID')` (rename puro, sem fallback para `ALEXA_SKILL_APPLICATION_ID`); default do client (`:55`) vira `Alexa Lista de Compras LGF`; `.env.example` declara somente `ALEXA_SKILL_ID=` (vazio) e `ALEXA_SKILL_CLIENT_NAME="Alexa Lista de Compras LGF"`; atualizar comentários do config que citam a var antiga.
      Cobre: RF-04, RNF-01
      Acceptance criteria: `grep -rn "ALEXA_SKILL_APPLICATION_ID" config/ .env.example` retorna 0 ocorrências; `.env.example` contém `ALEXA_SKILL_ID=` sem valor; `tests/Feature/Alexa/RequestVerificationTest.php` passa sem edição (testes injetam via `config(['alexa.application_id' => ...])`); `composer ci` passa.
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — cenário de `applicationId` divergente continua rejeitado sem edição do teste.
- [ ] T02 — Serviço extrator de quantidade e unidade (QuantityUnitExtractor)
      Arquivos: `app/Services/Alexa/QuantityUnitExtractor.php` (novo), `tests/Feature/Services/QuantityUnitExtractorTest.php` (novo)
      Mudança: classe pura `extract(string $text): array{quantity: ?int, unit: ?string, product: string}` — normaliza (trim/lower/acentos), casa dígito ou extenso 1–100 com formas femininas, casa 1 das 10 unidades em singular/plural com/sem acento (kg/kgs/quilo/quilos → `kg`), conector `de` opcional; resíduo vazio → palavra restante vira produto (1, null); nada casa → produto = texto integral, quantity null; sem lógica de HTTP (regra de layering de `docs/agents/architecture.md`).
      Cobre: RF-02, RF-03
      Acceptance criteria: `tests/Feature/Services/QuantityUnitExtractorTest.php` cobre com casos nomeados: "2 pacotes de arroz" → (2, pacote, arroz); "dois quilos de arroz" → (2, kg, arroz); "três dúzias de ovo" → (3, dúzia, ovo); "duas garrafas de água" → (2, garrafa, água); "vinte e dois kgs de arroz" → (22, kg, arroz); "arroz" → (null, null, arroz); "um pacote" → (1, null, pacote); "meio quilo de arroz" → regra `< 1` → 1; `composer ci` passa.
      Testes: `tests/Feature/Services/QuantityUnitExtractorTest.php` — casos nomeados acima.
- [ ] T03 — Reescrita do handler AdicionarItem para slot único
      Arquivos: `app/Services/Alexa/IntentHandlers/AdicionarItem.php`, `tests/Feature/Alexa/AdicionarItemIntentTest.php`
      Mudança: remover leitura dos slots `quantidade`/`unidade` (`:37-38`); ler somente o slot `item`, delegar ao `QuantityUnitExtractor` (injetado no constructor) e aplicar `parseQuantity` existente como camada final; persistir via `UpsertItem` com product = resíduo, `source='alexa'`, `original_text` = texto integral do slot, `unit`; manter `ListItemMutated` e speeches `itemAdded`/`itemMerged`; guarda de slot ausente (`Speech::missingItem()`) preservada; reescrever `AdicionarItemIntentTest.php` para slot único cobrindo os 6 cenários do RF-08 (cenários 5–6 sem token/app id errado permanecem em `AlexaEndpointTest`/`RequestVerificationTest` sem edição).
      Cobre: RF-02, RF-03, RF-06, RF-08, CT-01
      Acceptance criteria: slot `item = "2 pacotes de arroz"` cria item `product="ARROZ"`, `quantity=2`, `unit="pacote"`, `source='alexa'`, `original_text="2 pacotes de arroz"`; slot `"arroz"` → quantity 1, unit null; `"um pacote"` → produto "pacote", 1, null; `grep -n "quantidade\|'unidade'" app/Services/Alexa/IntentHandlers/AdicionarItem.php` não encontra leitura de slots; merge/isolamento por dono preservados nos testes; `composer ci` passa.
      Testes: `tests/Feature/Alexa/AdicionarItemIntentTest.php` — reescrito para slot único com os cenários nomeados.

## Phase 2: Invocação, modelo de interação e docs

Antes de implementar, leia:
1. `.spec/features/ajustes-alexa-skill-lgf/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/ajustes-alexa-skill-lgf/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T04 — Reescrita dos textos de Speech com a invocação nova
      Arquivos: `app/Services/Alexa/Speech.php`, `tests/Feature/Alexa/AlexaResponseTest.php`
      Mudança: `welcome()`, `help()`, `fallback()`, `linkAccount()` (e `stop()` se citar a frase exata) passam a citar literalmente "minha lista l. g. f."; 0 ocorrências da frase exata "minha lista de compras" no arquivo; menções genéricas ("sua lista de compras") permanecem; `pluralizeUnit` intocado.
      Cobre: RF-01
      Acceptance criteria: `Speech.php` contém "minha lista l. g. f." e busca case-insensitive por "minha lista de compras" no arquivo retorna 0; `composer ci` passa.
      Testes: `tests/Feature/Alexa/AlexaResponseTest.php` — asserções dos novos textos de welcome/help/fallback/linkAccount.
- [ ] T05 — Regeneração do modelo de interação (slot único, invocação nova)
      Arquivos: `resources/skill/interaction-model.json`, `tests/Feature/Alexa/InteractionModelTest.php` (novo)
      Mudança: `invocationName = "minha lista l. g. f."`; `AdicionarItemIntent` com exatamente 1 slot `item` (AMAZON.SearchQuery); remover slots `quantidade`/`unidade` e o tipo `LISTA_UNIDADE`; reescrever todos os samples sem `{quantidade}`/`{unidade}` e sem a frase "minha lista de compras"; manter as 8 intents.
      Cobre: RF-07, RF-01, CT-02
      Acceptance criteria: JSON decodificado tem `invocationName` igual a "minha lista l. g. f.", `AdicionarItemIntent` com exatamente 1 slot `item`/AMAZON.SearchQuery, zero slots/tipos `quantidade`/`unidade`/`LISTA_UNIDADE`, zero samples com `{quantidade}`/`{unidade}`, 8 intents, 0 ocorrências de "minha lista de compras" no arquivo; teste estrutural passa; `composer ci` passa.
      Testes: `tests/Feature/Alexa/InteractionModelTest.php` — validação estrutural do artefato (CT-02).
- [ ] T06 — Atualização do ConnectedDevicesTest para o nome novo do client
      Arquivos: `tests/Feature/Livewire/User/ConnectedDevicesTest.php`
      Mudança: substituir as 4 referências a `'Skill Alexa Minha Lista de Compras'` (linhas 21, 79, 119, 121) por `'Alexa Lista de Compras LGF'`, no helper de criação do client e nos `assertSee`/`assertDontSee`; sem mudança de comportamento do componente.
      Cobre: RF-08, RF-04
      Acceptance criteria: `grep -n "Skill Alexa Minha Lista de Compras" tests/Feature/Livewire/User/ConnectedDevicesTest.php` retorna 0; os 4 casos do arquivo passam; `composer ci` passa.
      Testes: `tests/Feature/Livewire/User/ConnectedDevicesTest.php` — os 4 casos existentes com o nome novo.
- [ ] T07 — Runbook pós-deploy em docs/skill (upload do modelo + .env prévio)
      Arquivos: `docs/skill/alexa-setup.md`, `docs/skill/alexa-e2e-checklist.md`
      Mudança: substituir invocação antiga, `ALEXA_SKILL_APPLICATION_ID` e nome do client pelos novos em ambos os docs; documentar os 6 passos pós-deploy numerados: (1) migrations/keys Passport; (2) upload do interaction-model.json regenerado ao Alexa Developer Console; (3) client OAuth com 3 redirect URIs (nome "Alexa Lista de Compras LGF", confidencial); (4) account linking (URIs oauth/authorize e oauth/token, HTTP Basic, escopos lista:read/lista:write); (5) atualização prévia do `.env` do servidor com `ALEXA_SKILL_ID` antes de habilitar o deploy; (6) teste de fala final com a invocação nova; soletração "minha lista ele-ge-efe" apenas como instrução de teste por voz; `docs/agents/*.md` intocado.
      Cobre: RF-09, RF-01, RF-04
      Acceptance criteria: `grep -ri "minha lista de compras" docs/skill/` retorna 0; os 6 passos numerados presentes entre os dois docs com a invocação nova incluindo upload do modelo e `.env` prévio; `composer ci` passa.
      Testes: sem teste automatizado (docs) — AC verificável por varredura textual.

## Phase 3: Gate final e relatório

Antes de implementar, leia:
1. `.spec/features/ajustes-alexa-skill-lgf/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/ajustes-alexa-skill-lgf/PLAN.md` — decomposição completa, dependências e riscos
3. `.spec/features/ajustes-alexa-skill-lgf/openapi.yaml` — contrato CT-01 do endpoint POST /api/alexa (shape pós-mudança)

- [ ] T08 — Gate final: composer ci + varreduras RF-01/RNF-01 + relatório chat-only
      Arquivos: nenhum arquivo de aplicação (validação); relatório apenas no chat
      Mudança: executar `composer ci` e as varreduras de aceitação: (a) 0 ocorrências de "minha lista de compras" em `app/Services/Alexa/Speech.php`, `resources/skill/interaction-model.json` e `docs/skill/`; (b) 0 ocorrências de `ALEXA_SKILL_APPLICATION_ID` no repo; (c) 0 valores reais de `amzn1.ask.skill.` versionados (apenas o placeholder `amzn1.ask.skill.test` do AlexaRequestFactory); (d) rate limits (60/min token, 1000/min IP) e tolerância 150 s inalterados em `config/alexa.php`; entregar relatório final apenas no chat com arquivos alterados, nomes das env vars (`ALEXA_SKILL_ID`, `ALEXA_SKILL_CLIENT_NAME`) sem valores e comandos de servidor.
      Cobre: RF-01, RF-10, RNF-01, RNF-02
      Acceptance criteria: `composer ci` verde; varreduras (a)–(d) com resultado esperado; relatório final apresentado apenas no chat (nenhum artefato versionado com o relatório, nenhuma env var com valor no repo).
      Testes: saída do `composer ci` + varreduras (a)–(d) como critério de aceite.