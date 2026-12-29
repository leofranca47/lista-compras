# Clarifier answers (developer)

## Q-01 — Set vs merge no UpsertItem compartilhado (marcador b)
**mode com default merge.** Parâmetro `mode: 'merge'|'set'` no `UpsertItem::handle`, default `'merge'` — fluxo web intocado; Alexa passa `'set'. No set, a unidade também é substituída (ex.: ARROZ existente sem unidade + "2 kg arroz" → unit vira "kg").

## Q-02 — Invocation name nos textos (marcador a)
**Todos para Despensa certa.** TODOS os textos de Speech.php (welcome/help/fallback/linkAccount/missingItem*/itemAdded/itemMerged/etc.) são reescritos para a marca "Despensa certa" (ou neutros, sem invocação); AlexaResponseTest é reescrito por completo para os novos literais. Nenhum texto cita mais "minha lista l. g. f." (exceto onde tecnicamente incorreto — o interaction-model.json permanece intocado, fora do escopo).

## Q-03 — Quantidade default 1 sobre item existente (marcador e)
**Sem clobber.** Quantidade não falada (extracted quantity === null) + item existente → trata como "igual": sem mutação, "X já estava na lista." O sinal "não dito" vs "dito 1" deve ser preservado do extrator até o handler (parseQuantity hoje o descarta — ajustar).

## Q-04 — Composição multi-add misto
**Ordem canônica pinada.** Fala única na ordem: [frase dos adicionados] → [agrupados "X e Y já estavam na lista."] → [um "Atualizei X para N." por item atualizado].

## Q-05 — Duplicado no mesmo comando
**Primeira vence.** Dedupe order-preserving por produto normalizado; primeira ocorrência vence (quantidade/unidade da primeira).

## Q-06 — Multi remove/mark
**Agrupar + ordem.** Inexistentes agrupados numa frase ("Arroz e leite não estavam na lista."); já-marcado como frase própria estilo "X já estava comprado."; ordem: mutados → avisos.

## Q-07 — Fronteira do erro inesperado
**Só catch-all.** RF-04 cobre apenas o catch-all Throwable ("Não consegui agora. Tenta de novo."); 400/401/403 não-envelope ficam como follow-up fora do escopo.

## Q-08 — Heurística " e "
**Sempre separa.** " e " com espaços SEMPRE separa ("alho e óleo" vira 2 itens — limitação aceita e documentada no RF); slot só-separadores (", , e") → trata como slot ausente (reprompt RF-10, sem mutação).

## Q-09 — Item concluído no adicionar
**Manter atual.** UpsertItem casa por produto sem filtrar finish — concluído + "já estava" é limitação registrada no SPEC (listar omite concluídos, adicionar casa mesmo assim).

## Q-10 — Listar e sessão
**false.** shouldEndSession = false após listar (sessão aberta para o próximo comando).

## Q-11 — Testes quebrados e resumo do listar
**Confirmar.** Edição dos 6 arquivos de teste existentes (AlexaResponseTest, AdicionarItemIntentTest, RemoverItemIntentTest, MarcarCompradoIntentTest, ListarItensIntentTest, InteractionModelTest se aplicável) é IN-SCOPE — os ACs 1–9 sancionam os novos comportamentos. O resumo do listar ("e mais N itens") conta APENAS itens pendentes.