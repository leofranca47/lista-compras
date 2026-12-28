# Clarifier answers (developer, 2026-12-28)

## Q-01 — Slot `unidade` (marcador CT-03/RF-05)
**MVP médio: coluna `unit`.** Nova coluna `unit` string nullable em `items`; `quantity` permanece integer (rejeitar/arredondar se não-inteira ≥1); confirmação falada inclui a unidade ("Adicionei 2 pacotes de arroz à sua lista").

## Q-02 — Rate limit (marcador RNF-03)
**Combinado token+IP.** 60 req/min por token/usuário (fluxo de voz legítimo cabe) + 1000 req/min por IP como guarda anti-DoS; rate limiter custom (não `throttle:` padrão, pois IPs de egress da Amazon são compartilhados).

## Q-03 — Redirect URIs do console Amazon (marcador CT-02)
**Procedural via env/config.** SPEC exige que as 3 URIs (pitangui/layla/etc.) sejam configuradas via env/config na implementação, com step explícito "copiar do console" e teste manual documentado. `client_secret` nunca versionado (env).

## Q-04 — Merge de metadados de origem
**Preservar primeira origem.** `source`/`original_text` imutáveis pós-criação; merge por voz soma quantidade mas não altera a origem da linha.

## Q-05 — Erros de token/assinatura
**HTTP sem envelope Alexa.** Token inválido/expirado → 401 (Amazon re-prompt de vínculo); escopo insuficiente → 403; falha de verificação de assinatura/timestamp/applicationId → 400. Token ausente segue envelope Alexa 200 com LinkAccountCard (RF-03).

## Q-06 — Leitura da lista (ListarItensIntent)
**finish asc, id asc.** Pendentes primeiro, depois comprados por ordem de criação; lê todos os não-deletados com quantidade; até ~10 itens lidos, restante resumido.

## Q-07 — Normalização e exibição
**mb_strtoupper, web igual.** Regra de domínio prevalece (não minúsculas); UI web continua exibindo `product` canônico; `original_text` fica só para suporte/logs. Coleção plana por usuário confirmada (sem entidade Lista).

## Q-08 — Fases de entrega
**Duas fases com teste em Echo real entre elas.** Fase A = Fatia 1 (Passport + account linking + Adicionar/Listar + teste no próprio Echo). Fase B = Fatia 2 (Remover/Marcar comprado/unidades/página de dispositivos com revogação). Fatia 3 (beta/publicação) permanece fora do scope.

## Q-09 — Edge cases de estado
**Espelhar o web.** MarcarComprado em item já comprado → confirmação idempotente informando estado; item na lixeira conta como inexistente; re-adicionar pós-delete cria linha nova (paridade com comportamento web `whereProduct` ignorando trashed).

## Q-10 — Vocabulário de broadcast
**Reutilizar nomes atuais.** Adicionar/somar por voz → `'updated'`; remover → `'deleted'`; marcar comprado → `'toggled'`. Nenhum valor novo de `action` é introduzido.

## Q-11 — Nome de invocação
**Fixar no SPEC: "minha lista de compras"** (distinto da skill nativa da Alexa; registrado no SPEC para evitar decisão em tempo de implementação).