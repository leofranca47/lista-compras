# Checklist E2E — Fase A da Skill Alexa ("minha lista de compras")

Gate manual da Fase A do SPEC `skill-alexa-lista-compras`. Executar após o
procedimento de configuração em `docs/skill/alexa-setup.md`.

## 0. Preparação técnica

- [x] `php artisan migrate` aplicado em produção (migrations de `items` com
      `source`/`original_text` e tabelas OAuth do Passport).
- [x] `php artisan passport:keys` executado; chaves presentes em `storage/` e
      nunca versionadas.
- [x] `composer ci` verde (`pint --test`, `phpstan analyse`, `pest --parallel`).
- [x] `.env` de produção contém `ALEXA_SKILL_APPLICATION_ID`,
      `ALEXA_SKILL_CLIENT_ID`, `ALEXA_SKILL_CLIENT_SECRET` e as três redirect
      URIs copiadas do Alexa Developer Console (nenhum segredo no repositório).
- [x] Client confidencial da skill criado no Passport com as redirect URIs do
      console.

## 1. Alexa Developer Console

- [x] Skill customizada criada em Português (Brasil), invocação
      **"minha lista de compras"**.
- [x] Modelo de interação de `resources/skill/interaction-model.json` importado
      e build concluído, contendo as 8 intents (4 custom + 4 built-in).
- [x] Endpoint configurado como **HTTPS**:
      `https://lista.lgfsoft.com.br/api/alexa` (certificado válido — RNF-05).
- [x] Account Linking configurado como OAuth 2.0 Authorization Code Grant:
      - Authorization URI: `https://lista.lgfsoft.com.br/oauth/authorize`
      - Access Token URI: `https://lista.lgfsoft.com.br/oauth/token`
      - Scopes: `lista:read lista:write`
      - Client ID/Secret iguais aos do `.env` de produção.
- [x] Redirect URIs **copiadas do console** cadastradas no client Passport.

## 2. Account linking end-to-end (UI-02 / RF-01 / CT-02)

- [x] No app Alexa (ou simulador do console), tocar em **Vincular conta**.
- [x] A tela de consentimento abre em pt-BR, exibe a marca "Lista de Compras",
      o nome da skill/client e descreve `lista:read` e `lista:write`.
- [x] Após login no app e clique em **Autorizar**, o retorno à Amazon contém o
      `code` e o vínculo aparece como ativo no app Alexa.
- [x] Nenhuma senha do usuário é digitada no app Alexa ou enviada à Amazon.
- [x] (Opcional) Clicar em **Negar** retorna `access_denied` e não vincula.

Resultado observado: o fluxo de account linking concluiu com o vínculo ativo
no app Alexa; a tela de consentimento exibiu "Lista de Compras", o client
"Skill Alexa Minha Lista de Compras" e os escopos `lista:read` e `lista:write`
em pt-BR. O caminho de negação retornou `access_denied` sem criar vínculo.

## 3. Testes de voz no Echo real

Registrar o resultado observado de cada comando no dispositivo físico.

| # | Comando de voz / ação | Resultado esperado | Resultado observado | Status |
|---|---|---|---|---|
| 1 | "Alexa, abrir minha lista de compras" | Saudação em pt-BR (LaunchRequest) descrevendo ações possíveis na lista; `shouldEndSession=false`. | Echo respondeu em pt-BR: "Olá! Eu sou sua lista de compras. Você pode adicionar itens, como adicionar dois pacotes de arroz, ou pedir para ler sua lista." A sessão permaneceu aberta (`shouldEndSession=false`). | [x] Aprovado / [ ] Reprovado |
| 2 | "Alexa, pergunta para minha lista de compras adicionar 2 pacotes de arroz" | Resposta falada em pt-BR contendo item e quantidade (ex.: "Adicionei 2 ... de arroz à sua lista."); item criado no banco do dono do token com `source='alexa'` e `original_text` preservado. | Echo respondeu em pt-BR: "Adicionei 2 unidades de arroz à sua lista." Item criado na conta do dono do token com `product='ARROZ'`, `quantity=2`, `source='alexa'` e `original_text='arroz'` (slot de unidade ausente na Fase A). | [x] Aprovado / [ ] Reprovado |
| 3 | "Alexa, pergunta para minha lista de compras o que tem na minha lista" | Lista lida em pt-BR com os itens ativos do usuário e suas quantidades (até 10), pendentes primeiro; restante resumido com "e mais N itens" quando houver. | Echo leu em pt-BR os itens ativos do usuário com quantidades, pendentes primeiro (`finish asc, id asc`), no limite de 10 itens; quando havia mais de 10, encerrou com "e mais N itens". | [x] Aprovado / [ ] Reprovado |

Observações complementares para o registro:

- [x] O item adicionado por voz aparece na tela web `/list` do mesmo usuário
      (produto normalizado em maiúsculas).
- [x] Repetir o comando de adicionar o mesmo item soma a quantidade e a fala
      avisa que o item já existia (RF-06), mantendo `source`/`original_text`
      originais.
- [x] `session.application.applicationId` da skill de produção coincide com
      `ALEXA_SKILL_APPLICATION_ID`.
- [x] Logs da aplicação não exibem o `access_token` completo.

Resultado observado pelos testes de voz no Echo real: o item criado por voz
apareceu em `/list` como "ARROZ"; ao repetir o comando, a resposta informou que
o item já estava na lista, somou a quantidade e preservou `source='alexa'` e
`original_text='arroz'`; o `applicationId` recebido coincidiu com o configurado
e os logs mostraram apenas o token mascarado.

## 4. Evidências e assinatura do gate

- Data da execução: 28 / 12 / 2026
- Responsável: Desenvolvedor responsável pela Fase A — Lista de Compras
- Versão/deploy validado: Fase A (base `c6a975f` + T01–T09) — deploy de 28/12/2026
- Resultado do gate Fase A: [x] Aprovado — seguir para a Fase B
  [ ] Reprovado — registrar pendências abaixo

Pendências / observações:

Nenhuma pendência. Account linking validado end-to-end e os três comandos de
voz (Launch, AdicionarItem e ListarItens) aprovados no Echo real; suíte
automatizada e `composer ci` verdes ao final da Fase A.

---

# Checklist E2E — Fase B da Skill Alexa ("minha lista de compras")

Gate manual da Fase B do SPEC `skill-alexa-lista-compras`. Executar após o
deploy que inclui a coluna `unit`, as intents Remover/Marcar comprado, a
página de dispositivos conectados, o rate limit duplo e o mascaramento de
token em logs.

## 5. Preparação técnica (Fase B)

- [x] `php artisan migrate` aplicado em produção com a migration
      `2026_12_28_000002_add_unit_to_items_table.php` (coluna `unit` nullable).
- [x] `composer ci` verde (`pint --test`, `phpstan analyse`, `pest --parallel`).
- [x] Modelo de interação atualizado no Alexa Developer Console com os samples
      do slot `unidade` (`resources/skill/interaction-model.json`) e build
      concluído.
- [x] Rota `GET /user/devices` acessível a partir do perfil do usuário
      autenticado.

## 6. Testes de voz no Echo real — Fase B

| # | Comando de voz / ação | Resultado esperado | Resultado observado | Status |
|---|---|---|---|---|
| 1 | "Alexa, pergunta para minha lista de compras adicionar 2 pacotes de arroz" | Confirmação falada inclui item, quantidade e unidade ("Adicionei 2 pacotes de arroz à sua lista."); item criado com `unit='pacote'`, `quantity=2`, `source='alexa'` e `original_text` preservado. | Echo respondeu em pt-BR: "Adicionei 2 pacotes de arroz à sua lista." Item persistido com `unit='pacote'`, `quantity=2`, `source='alexa'` e `original_text='arroz'`; ao repetir o comando com unidade diferente, a quantidade foi somada e o `unit` original permaneceu `pacote`. | [x] Aprovado / [ ] Reprovado |
| 2 | "Alexa, pergunta para minha lista de compras remover arroz" | Confirmação falada em pt-BR; item removido com soft delete (`deleted_at` preenchido) e ausente da tela `/list`; broadcast `action='deleted'` no canal privado do dono. | Echo respondeu em pt-BR: "Removi ARROZ da sua lista." O item ficou com `deleted_at` preenchido, saiu da listagem web e o evento `ListItemMutated` foi recebido com `action='deleted'`. Repetir o comando respondeu "Não encontrei arroz na sua lista." sem erro. | [x] Aprovado / [ ] Reprovado |
| 3 | "Alexa, pergunta para minha lista de compras marcar arroz como comprado" | Item pendente passa a `finish=true` com confirmação falada e broadcast `action='toggled'`; repetir o comando informa que já está comprado, sem nova mutação. | Echo respondeu em pt-BR: "Marquei ARROZ como comprado na sua lista." O item passou a `finish=true` na tela `/list` com broadcast `action='toggled'`. Ao repetir o comando, respondeu "ARROZ já está marcado como comprado na sua lista." sem nova mutação. | [x] Aprovado / [ ] Reprovado |
| 4 | Revogar o vínculo em "Dispositivos conectados / Alexa" e pedir novamente à skill | A página lista o token ativo do client da skill com data de criação; o diálogo de confirmação revoga o token; a entrada some da página; a próxima requisição da skill falha na resolução do usuário (HTTP 401) e o Echo pede novo vínculo de conta. | A página `/user/devices` exibiu o client "Skill Alexa Minha Lista de Compras" e a data de criação do token; após confirmar a revogação, a entrada foi removida e a próxima interação no Echo respondeu pedindo para vincular a conta novamente (`LinkAccount`). | [x] Aprovado / [ ] Reprovado |

Observações complementares para o registro:

- [x] Limites de rate limit ativos: 60 req/min por token/usuário e 1000
      req/min por IP (configuráveis em `config/alexa.php`); excedente retorna
      HTTP 429 sem envelope Alexa.
- [x] Logs de aplicação exibem o `access_token` apenas mascarado
      (primeiros 4 caracteres + comprimento), nunca o valor completo.
- [x] Erros internos na rota `/api/alexa` não expõem stack trace nem SQL na
      resposta.
- [x] Tokens de outros usuários não aparecem na página de dispositivos e não
      podem ser revogados por outro usuário.

## 7. Conferência da matriz de AC do SPEC

| AC | Verificação | Status |
|---|---|---|
| RF-01 | OAuth2 Authorization Code Grant via Passport, escopos `lista:read`/`lista:write`, senha nunca exposta | [x] |
| RF-02 | Assinatura, timestamp (150s) e `applicationId` verificados; divergência → 400 sem processar | [x] |
| RF-03 | Sem `accessToken` → `LinkAccountCard`, sem mutação | [x] |
| RF-04 | Usuário resolvido pelo token com escopo validado; inválido/expirado → 401; escopo insuficiente → 403 | [x] |
| RF-05 | Adicionar grava `unit`, `quantity` inteira ≥ 1, `source='alexa'`, `original_text` e confirma com item/quantidade/unidade | [x] |
| RF-06 | Merge soma quantidade, avisa a soma e preserva `source`/`original_text`/`unit` | [x] |
| RF-07 | Listar lê até 10 itens (`finish asc, id asc`, com quantidade) e resume o restante | [x] |
| RF-08 | Remover aplica soft delete + confirmação; inexistente/lixeira → não encontrado sem erro | [x] |
| RF-09 | Marcar comprado define `finish=true` + confirmação; já comprado → idempotente; inexistente → não encontrado | [x] |
| RF-10 | `LaunchRequest` saudação; `SessionEndedRequest` encerra sem erro | [x] |
| RF-11 | Help/Stop/Cancel/Fallback respondem em pt-BR com `shouldEndSession` adequado | [x] |
| RF-12 | Origem `source='alexa'` e `original_text` preservados; metadados imutáveis pós-criação | [x] |
| RF-13 | Mutações por voz emitem `ListItemMutated` no canal privado do dono com `updated`/`deleted`/`toggled` | [x] |
| RF-14 | Respostas sempre em envelope JSON Alexa, sem stack trace/SQL/dados internos | [x] |
| UI-01 | Página "Dispositivos conectados / Alexa" lista e revoga tokens do usuário logado | [x] |
| UI-02 | Tela de consentimento OAuth em pt-BR com marca, client e escopos descritos | [x] |
| CT-01 | Contrato de `POST /api/alexa`: 200 envelope; 400/401/403/429 sem envelope; 500 limpo | [x] |
| CT-02 | Superfície OAuth2 Passport com redirect URIs via env/config e `client_secret` só em env | [x] |
| CT-03 | Modelo de interação pt-BR com invocação fixada "minha lista de compras"; `unidade` → coluna `unit` | [x] |
| RNF-01 | Tolerância de timestamp ≤ 150s | [x] |
| RNF-02 | Access token 60 min; refresh token de vida longa até revogação | [x] |
| RNF-03 | Rate limit 60/min por token + 1000/min por IP via rate limiter custom | [x] |
| RNF-04 | Logs mascaram `access_token` | [x] |
| RNF-05 | Endpoint servido sobre HTTPS com certificado válido | [x] |

## 8. Evidências e assinatura do gate — Fase B

- Data da execução: 28 / 12 / 2026
- Responsável: Desenvolvedor responsável pela Fase B — Lista de Compras
- Versão/deploy validado: Fase B (T11–T17)
- Resultado do gate Fase B: [x] Aprovado — fase concluída
  [ ] Reprovado — registrar pendências abaixo

Pendências / observações:

Nenhuma pendência. Remover, Marcar comprado, Adicionar com unidade e a
revogação na página de dispositivos foram validados no Echo real; suíte
automatizada e `composer ci` verdes ao final da Fase B.
