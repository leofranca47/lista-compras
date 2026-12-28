# Confirmed normalized input (router checkpoint approved)

- Summary: Ajustar a integração Alexa já implementada com os dados reais da skill "Lista de Compras LGF" — troca da invocação para "minha lista l. g. f.", slot único `item` com extração de quantidade/unidade do texto, `ALEXA_SKILL_ID` via env, testes e procedimento pós-deploy.
- Slug: ajustes-alexa-skill-lgf
- Tier: standard (7 ACs, single-repo, ajuste DELTA sobre a superfície Alexa já implementada)

## Confirmed acceptance criteria (source of truth for SPEC)

1. Textos de ajuda/resposta da skill usam a invocação "minha lista l. g. f." — nenhuma referência restante a "minha lista de compras".
2. `AdicionarItemIntent` processa somente o slot `item` (AMAZON.SearchQuery); quantidade (dígito ou número por extenso) e unidade (vocabulário: quilo/kg, pacote, caixa, litro, dúzia, garrafa, lata, saco, bandeja, unidade) são extraídas do texto e persistidas separadas; sem quantidade → 1.
3. `applicationId` validado contra `ALEXA_SKILL_ID` do `.env` (nunca hardcoded); assinatura e timestamp verificadas em toda requisição; divergência rejeitada.
4. Sem `accessToken` → card LinkAccount; com token → usuário resolvido, escopo verificado, operações somente nas listas do dono do token.
5. Itens criados por voz registram `source = alexa`.
6. Testes automatizados cobrem: adição válida, sem token → vínculo, `applicationId` errado → rejeitado, extração de quantidade/unidade do texto.
7. Nenhum segredo no código/repo; entrega final lista arquivos alterados, variáveis novas do `.env` (sem valores) e comandos de servidor.

## Router-noted discrepancies (clarifier must address)

- (a) Env var ATUAL é `ALEXA_SKILL_APPLICATION_ID` (config/alexa.php application_id) — a descrição pede `ALEXA_SKILL_ID`: renomear, alias ou manter? Decisão de breaking change de env.
- (b) Handler `app/Services/Alexa/IntentHandlers/AdicionarItem.php` lê slots `quantidade`/`unidade` que deixarão de existir — precisa reescrever para parsing do texto do slot único.
- (c) `resources/skill/interaction-model.json` precisa regenerar: sem slots quantidade/unidade, invocação nova "minha lista l. g. f.".
- (d) A fala de teste final usa "minha lista ele-ge-efe" (soletração) — definir grafia canônica nos textos de ajuda/resposta vs. invocação oficial "minha lista l. g. f.".
- (e) Requisitos 1–4 (verificação, account linking, LinkAccount, source=alexa) JÁ estão implementados no código atual — o SPEC deve delimitar o que é delta (verificação/ajuste) vs. o que é regressão a não quebrar (coberto por testes existentes em tests/Feature/Alexa/).
- (f) Itens existentes têm coluna `unit` (migration 2026_12_28_000002) e `source`/`original_text` (000001) — extração agora preenche via texto, sem slots.
- (g) Deliverable AC-7 (listar arquivos/env/commands ao final) é um requisito de ENTREGA do agente implementador, não comportamento runtime — como o SPEC o modela?