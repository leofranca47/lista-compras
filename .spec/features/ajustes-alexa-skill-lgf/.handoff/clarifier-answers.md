# Clarifier answers (developer)

## Q-01 — Rename vs alias (marcador RF-04)
**Rename puro + runbook.** `.env.example` declara só `ALEXA_SKILL_ID=`; `config/alexa.php` passa a ler `env('ALEXA_SKILL_ID')`; RF-09 (runbook) ganha passo obrigatório "atualizar `.env` no servidor antes de habilitar" (superfície de quebra: só `.env` de produção; testes injetam via `config(['alexa.application_id' => ...])` e não quebram).

## Q-02 — Alcance do ban de "minha lista de compras"
**Escopo mínimo coerente.** AC do RF-01 restrito a: textos falados (`Speech.php`) + `invocationName`/samples do `interaction-model.json` + `docs/skill/`. RF-07 ganha explicitamente a reescrita dos samples do modelo de interação. RF-08 ganha a atualização dos testes existentes fora de `tests/Feature/Alexa/` que referenciam o nome antigo do client OAuth (ConnectedDevicesTest) para o nome novo ("Alexa Lista de Compras LGF"). Ban permanece na frase exata "minha lista de compras".

## Q-03 — Grafia canônica na fala
**Literal + ban exato.** Textos citam literalmente "minha lista l. g. f."; ban fica na frase exata "minha lista de compras"; "minha lista ele-ge-efe" aparece apenas em `docs/skill/` como instrução de teste por voz. Menções genéricas ("sua lista de compras") permanecem permitidas.

## Q-04 — Escala dos números por extenso
**1–100 + gênero.** RIGID fixa: unidades 1–20 + compostos até 100 ("um"…"vinte e nove", "trinta"…"cem"), dígitos numéricos; concordância de gênero feminino quando seguido de unidade feminina ("duas dúzias", "duas garrafas"); "meio/meia" e frações fora do escopo (caem na regra existente `< 1` → 1, documentado no SPEC).

## Q-05 — Formas aceitas de unidade
**Singular + plural, kg abreviado.** Cada uma das 10 unidades aceita singular + plural, com e sem acento, matching case/accent-insensitive ("pacotes" → "pacote", "duzia"/"dúzias" → "dúzia"). Abreviação apenas para kg: "kg"/"kgs" → `kg`. Sem tabela de sinônimos versionada no SPEC.

## Q-06 — Slot com só unidade/sem produto
**Palavra vira produto.** Se após remover quantidade+unidade o resíduo fica vazio ("adiciona um pacote"), a palavra restante é tratada como produto (quantity=1, unit=null) e segue o fluxo normal. Sem AC/reprompt extra.

## Q-07 — Testes existentes + upload do modelo
**Ambos no SPEC.** RF-08 acrescenta: testes existentes fora de `tests/Feature/Alexa/` que referenciam o nome antigo do client OAuth são atualizados (ConnectedDevicesTest). RF-09 acrescenta passo manual: upload do `resources/skill/interaction-model.json` regenerado ao Alexa Developer Console (sem isso a skill em produção mantém os slots antigos).

## Q-08 — Meio do relatório final (RF-10)
**Chat-only.** Relatório final (arquivos criados/alterados, variáveis novas do `.env` sem valores secretos, comandos de servidor) vive apenas no chat final do agente implementador — matching com a descrição original ("me mostre apenas"). Sem artefato versionado (evita atrito com a varredura do RF-01/RNF-01).