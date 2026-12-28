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
