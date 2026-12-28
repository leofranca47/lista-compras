# Implementation Plan

## Request Summary
- **Objective**: Corrigir a verificação de assinatura Alexa no `RequestVerifier` (SAN `echo-api.amazon.com` com hífen; âncora de cadeia no trust store do sistema em vez de raiz autoassinada; algoritmo de assinatura por header), adicionar log de motivo na rejeição 400 do middleware `VerifyAlexaRequest`, resolver as keys do Passport em produção (env `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY`) e corrigir os dois erros Blade em `layouts/app.blade.php` para guests (fluxo offline PWA / login do account linking).
- **Scope**: in — `app/Services/Alexa/RequestVerifier.php`, novo `app/Services/Alexa/VerificationResult.php`, `app/Http/Middleware/VerifyAlexaRequest.php`, `config/alexa.php` (`required_san` + `trust_store`), fixtures `tests/Fixtures/Alexa/`, `tests/Support/AlexaRequestFactory.php`, reescrita de `tests/Feature/Alexa/RequestVerificationTest.php`, `.env.example` (nomes das env de keys Passport, vazias) + teste de regressão Passport, `resources/views/layouts/app.blade.php` + teste offline/login. out — envelope 400 (`{"message":"Requisição inválida."}`), interaction model, rate limiting, fluxo de account linking além do deploy das keys, rotação de chaves de produção (manual, pós-deploy).
- **Tier**: standard
- **Architecture references**: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md` — ver §Architecture Rules abaixo.

## Architecture Rules (source of truth)

Fontes nomeadas e as regras que governam este plano:

- **`AGENTS.md`** (§2, §3, "Never in this repository"):
  - Middleware HTTP (`app/Http`) é dono de *gating* e resposta JSON — **não** de regras de negócio; a camada `app/Services/Alexa` é dona de request verification (delegação `docs/agents/architecture.md` — tabela "Layer responsibilities"). O log de motivo (RF-07) fica no middleware; a decisão/motivo nasce no service.
  - Toda mudança de comportamento vem com teste Pest em `tests/Feature/` espelhando a estrutura existente (Alexa em `tests/Feature/Alexa/`, fixtures em `tests/Fixtures/Alexa/`, factory `tests/Support/AlexaRequestFactory.php`).
  - Gate `composer ci` (Pint test-mode + PHPStan Larastan 5 + Pest) deve passar — nunca mergear com gate vermelho.
  - Nunca expor conteúdo de `storage/oauth-*.key` ou valores de `.env` (RNF-01).
  - Strings pt-BR; mudanças mínimas e cirúrgicas; sem refactors paralelos.
- **`docs/agents/architecture.md`** (Layer responsibilities; External integration points): verificação da cadeia e assinatura pertence exclusivamente a `RequestVerifier` (`app/Services/Alexa/RequestVerifier.php`); o endpoint `POST /api/alexa` (`routes/api.php:7-10`) não muda de formato; cache 24h da cadeia por hash sha256 da URL é mantido (FLEXIBLE último item).
- **`docs/agents/domain_rules.md`** (§"Request verification chain"): os 6 passos atuais e suas guardas (URL allowlist `:63-97`, SAN `:210-226`, timestamp ±150s `config/alexa.php:27`, `applicationId` via `hash_equals` `:268-277`) — RF-03/RF-05/RF-06 são guardas de regressão destes passos; nenhum passo pode ser enfraquecido.

## AS IS — Componentes impactados

```mermaid
flowchart LR
  MW["app/Http/Middleware/VerifyAlexaRequest.php<br/>rejeita 400 sem log"] -->|delega| RV["app/Services/Alexa/RequestVerifier.php<br/>verify-bool-sem-motivo<br/>SAN echo.api.amazon.com pontos-219<br/>raiz autoassinada-181-188<br/>SHA256-depois-SHA1-242"]
  RV -->|le| CFG["config/alexa.php<br/>required_san echo.api.amazon.com-39"]
  TEST["tests/Feature/Alexa/RequestVerificationTest.php"] -->|usa| FAC["tests/Support/AlexaRequestFactory.php<br/>assina SHA256 no header Signature-97"]
  FAC -->|le| FIX["tests/Fixtures/Alexa/<br/>cert_chain.pem cadeia autoassinada<br/>private.pem"]
  PASS["config/passport.php-31-33<br/>env keys suportadas nunca usadas"] --> PROD["producao-500<br/>file-var-www-html-storage-oauth-private.key"]
  OFF["resources/views/vendor/laravelpwa/offline.blade.php-1<br/>extends layouts.app"] --> LAY["resources/views/layouts/app.blade.php<br/>auth-user-name-null-linha-20<br/>slot-indefinido-linha-64"]
```

Legenda PT-BR: nós verificados por leitura direta (linhas citadas). O middleware rejeita sem qualquer log de motivo; o verificador exige SAN com pontos e raiz autoassinada; a fixture atual é uma cadeia autoassinada que só passa na validação atual; a factory assina SHA256 no header `Signature` (incompatível com o comportamento correto por header); as env keys do Passport existem em config mas produção resolveu path absoluto de outro ambiente; a página offline da PWA estende o layout de app e explode para guests.

## TO BE — Componentes propostos

```mermaid
flowchart LR
  MWA["app/Http/Middleware/VerifyAlexaRequest.php (alterado)<br/>Log::warning com codigo de motivo"] -->|delega| RVA["app/Services/Alexa/RequestVerifier.php (alterado)<br/>SAN echo-api.amazon.com<br/>ancora no trust store do sistema<br/>SHA1 Signature SHA256 Signature-256"]
  RVA -->|retorna| VR["app/Services/Alexa/VerificationResult.php (novo)<br/>ok/fail + codigo de motivo"]
  RVA -->|le| CFGA["config/alexa.php (alterado)<br/>required_san echo-api.amazon.com<br/>trust_store novo"]
  RVA -->|ancora em| TRUST[("trust store do sistema<br/>openssl.cafile ou default")]
  TESTA["tests/Feature/Alexa/RequestVerificationTest.php (reescrito)<br/>matriz RF-08 + logs RF-07"] -->|usa| FACA["tests/Support/AlexaRequestFactory.php (alterado)<br/>sign SHA1/SHA256 por header<br/>override trust store"]
  FACA -->|le| FIXA["tests/Fixtures/Alexa/ (regerada)<br/>mini-PKI - leaf + intermediaria<br/>test-trust-store.pem (novo)<br/>cert_chain_wrong_san.pem (novo)"]
  PASSA[".env.example (alterado)<br/>PASSPORT_PRIVATE_KEY/PUBLIC_KEY vazios"] -.documenta.-> KEYTEST["tests/Feature/Oauth/PassportKeyResolutionTest.php (novo)<br/>authorize 200 com keys via config"]
  LAYA["resources/views/layouts/app.blade.php (alterado)<br/>null-safe user e slot"] <-- OFFA["resources/views/vendor/laravelpwa/offline.blade.php (inalterado)"]
  LAYTEST["tests/Feature/Auth/OfflineLayoutTest.php (novo)"] -->|GET /offline/ e /login como guest| LAYA
```

Legenda PT-BR: T01 produz `VR` (novo) e altera `RVA`/`CFGA`; T02 altera `MWA`; T03 regenera `FIXA` (novo `test-trust-store.pem` e `cert_chain_wrong_san.pem`); T04 altera `FACA`; T05 reescreve `TESTA`; T06 altera `.env.example` e cria `KEYTEST`; T07 altera `LAYA` e cria `LAYTEST`. `TRUST` não é código — é o bundle de CAs do SO/PHP usado em produção. A página offline (`OFFA`) permanece inalterada; a correção é no layout que ela estende.

## Tasks

### T01 — `VerificationResult` + correção do `RequestVerifier` (SAN, âncora trust store, algoritmo por header)
- **Files**: `app/Services/Alexa/VerificationResult.php` (novo), `app/Services/Alexa/RequestVerifier.php` (alterado), `config/alexa.php` (alterado)
- **Change**:
  1. Criar `VerificationResult` (readonly, ex.: `ok(): bool`, `reason(): ?string`, estáticos `ok()`/`fail(string $reason)`) com constantes de código de motivo: `cert_url_invalid`, `san_mismatch`, `chain_invalid`, `signature_invalid`, `timestamp_expired`, `application_id_mismatch` (+ códigos de borda permitidos pelo FLEXIBLE: `missing_headers`, `empty_body`, `invalid_payload`, `chain_fetch_failed`).
  2. `verify(Request $request): VerificationResult` — cada passo retorna `fail` com seu código em vez de `false`.
  3. **SAN**: default do verificador e `config/alexa.php` `certificate.required_san` mudam de `echo.api.amazon.com` para `echo-api.amazon.com` (com hífen). SAN divergente → `san_mismatch` (checar SAN do leaf antes da âncora, para o motivo ser preciso).
  4. **Cadeia**: manter validade de datas de cada cert e verificação par-a-par (cada cert assinado pelo seguinte do arquivo); **remover** a exigência de o último cert do arquivo ser autoassinado (`RequestVerifier.php:181-188`); ancorar a cadeia numa raiz confiável do trust store do sistema — `openssl_x509_checkpurpose(X509_PURPOSE_ANY, cafile: <trust store>)` com intermediárias não-confiáveis, ou verificação manual da âncora contra o bundle de CAs. Resolução do trust store: `config('alexa.certificate.trust_store')` (nova chave, env `ALEXA_CERT_TRUST_STORE`, default null) → senão `ini_get('openssl.cafile')` → senão bundle padrão do SO/PHP. **Documentar a abordagem em comentário no código** (por quê a âncora é o trust store e não autoassinatura — cadeia real da Amazon termina em Amazon Root CA 1 assinado pelo Starfield Services Root CA - G2, que não vem no arquivo). Falha de âncora (ou par-a-par/datas) → `chain_invalid`.
  5. **Assinatura**: sobre o corpo bruto com a chave pública do leaf — header `Signature` → SHA1withRSA; header `Signature-256` (quando presente) → SHA256withRSA; válida se ao menos um dos headers presentes verifica com seu algoritmo correspondente (substitui o loop cego SHA256→SHA1 de `:242-246`). Inválida em todos os headers presentes → `signature_invalid`.
  6. **Inalterados (guardas)**: allowlist de URL (`isAllowedCertChainUrl` `:63-97` → `cert_url_invalid`), timestamp ±150s (`config/alexa.php:27` → `timestamp_expired`), `applicationId` via `hash_equals` (`:268-277` → `application_id_mismatch`), fetch com timeout 5s + cache 24h por hash sha256 (`:99-128`).
- **Covers**: RF-01, RF-02, RF-03, RF-04, RF-05, RF-06
- **Tests**: via T05 (a suíte reescrita é o teste deste task — TDD: escrever os casos de T05 primeiro como RED contra esta implementação)
- **Risk**: High — núcleo de segurança do endpoint; enfraquecimento acidental (RF-03) abriria o endpoint a requisições forjadas
- **Dependencies**: none

### T02 — Log de motivo na rejeição 400 do middleware
- **Files**: `app/Http/Middleware/VerifyAlexaRequest.php` (alterado)
- **Change**: quando `verify()` retornar fail, gravar `Log::warning('Alexa request rejected', ['reason' => $result->reason()])` — apenas o código de motivo, **sem** corpo da requisição, access tokens ou segredos (RNF-01). Resposta permanece exatamente `response()->json(['message' => 'Requisição inválida.'], 400)` (fora de escopo mudar). Mantém o layering do `docs/agents/architecture.md`: o service decide e reporta o motivo; o middleware (HTTP) loga e responde.
- **Covers**: RF-07, RNF-01
- **Tests**: T05 (um assert de `Log::warning` por cada uma das seis causas)
- **Risk**: Low — arquivo pequeno, sem mudança de contrato
- **Dependencies**: T01 (consome `VerificationResult` — **nunca landar sozinho**: com `verify()` retornando objeto, o middleware atual `! $this->verifier->verify(...)` trataria qualquer resultado como válido)

### T03 — Regenerar fixtures: mini-PKI ancorada em trust store de teste
- **Files**: `tests/Fixtures/Alexa/cert_chain.pem` (regerado), `tests/Fixtures/Alexa/private.pem` (regerado), `tests/Fixtures/Alexa/test-trust-store.pem` (novo — âncora/CA raiz de teste), `tests/Fixtures/Alexa/cert_chain_wrong_san.pem` (novo — leaf com SAN divergente), `tests/Fixtures/Alexa/README.md` (novo — comandos openssl de regeneração)
- **Change**: substituir a cadeia autoassinada por uma mini-PKI de teste: CA raiz (commitada como `test-trust-store.pem`, validade longa ≥10 anos), intermediária assinada pela raiz, leaf com SAN `DNS:echo-api.amazon.com` assinado pela intermediária. `cert_chain.pem` (o "arquivo baixado") contém **leaf + intermediária, sem a raiz** — espelha a cadeia real da Amazon, cujo último cert não é autoassinado. `private.pem` = chave do leaf (para assinar requisições nos testes). `cert_chain_wrong_san.pem` = leaf com SAN divergente (ex.: `echo.api.amazon.com` com pontos) + mesma intermediária. `README.md` documenta os comandos de regeneração (determinístico, sem rede). Nenhum certificado de produção é versionado; são todos artefatos de teste com datas de validade longas.
- **Covers**: RF-02, RF-08 (substrato dos testes)
- **Tests**: cobertura funcional via T05; critério de aceite estrutural: os 4 PEMs existem, o leaf de `cert_chain.pem` carrega SAN `echo-api.amazon.com` e a cadeia ancora em `test-trust-store.pem`
- **Risk**: Medium — fixtures com validade curta flakam no futuro; mitigado com validade ≥10 anos e README de regeneração
- **Dependencies**: conceitualmente acoplado a T01 (a cadeia nova só passa a ser aceita com o verificador novo — por isso mesmo fase)

### T04 — `AlexaRequestFactory`: assinatura por algoritmo e override do trust store
- **Files**: `tests/Support/AlexaRequestFactory.php` (alterado)
- **Change**: `sign(string $body, ?string $privateKey = null, int $algorithm = OPENSSL_ALGO_SHA1)` — o header `Signature` exige SHA1withRSA (a factory atual assina SHA256 em `:97`, incompatível com RF-04); `headers()` passa a montar `Signature` (SHA1) e/ou `Signature-256` (SHA256) conforme parâmetro, para os dois caminhos de RF-04. Helper para apontar `config(['alexa.certificate.trust_store' => <test-trust-store.pem>])` nos testes (fixture de T03), garantindo determinismo offline (RNF-02). `fakeCertificateChain()` (`:125-130`) permanece o mecanismo de interceptação do download — sem rede.
- **Covers**: RF-04, RF-08, RNF-02
- **Tests**: cobertura via T05
- **Risk**: Low
- **Dependencies**: T03 (consome as fixtures novas)

### T05 — Reescrita de `RequestVerificationTest` — matriz RF-08 + logs RF-07 + no-secrets RNF-01
- **Files**: `tests/Feature/Alexa/RequestVerificationTest.php` (reescrito)
- **Change**: reescrever a suíte cobrindo a matriz exigida, com `Cache::flush()` + `AlexaRequestFactory::fakeCertificateChain()` + trust store apontado para a fixture (offline — RNF-02):
  1. Requisição assinada válida (cadeia ancorada em trust store de teste, SAN `echo-api.amazon.com`, SHA1 no `Signature`) chega ao controller (200).
  2. Requisição válida com `Signature-256` (SHA256) também passa (RF-04).
  3. SAN divergente (`cert_chain_wrong_san.pem`) → 400 + `Log::warning` com `san_mismatch`.
  4. Cadeia que não ancora em nenhuma raiz confiável (ex.: trust store apontando para CA não-relacionada) → 400 + `chain_invalid`.
  5. Assinatura inválida em todos os headers presentes → 400 + `signature_invalid`.
  6. Timestamp 151s no passado/futuro → 400 + `timestamp_expired`.
  7. `applicationId` divergente → 400 + `application_id_mismatch`.
  8. `SignatureCertChainUrl` fora do allowlist (`https://evil.example.com/echo.api/cert.pem`) → 400 + `cert_url_invalid` (regressão RF-03).
  9. RNF-01: em cada rejeição, assert de que o conteúdo logado **não** contém o corpo bruto, o `accessToken` nem valores de `ALEXA_SKILL_CLIENT_*` (inspeção do contexto logado via `Log::spy`/`Log::shouldReceive`).
  Manter o padrão atual de rota de teste `/_test/alexa-verification` com middleware + assert de não-mutação de `items`.
- **Covers**: RF-01, RF-02, RF-03, RF-04, RF-05, RF-06, RF-07, RF-08, RNF-01, RNF-02
- **Tests**: este **é** o teste — escrever primeiro (RED) contra T01–T04 (TDD-first: bugfix com comportamento observável)
- **Risk**: Medium — suíte de segurança; falso-positivo (teste que passa sem o fix) é o risco principal; mitigado por um caso de RED documentado por task ralph (gate 1 do TDD)
- **Dependencies**: T01, T02, T03, T04

### T06 — Keys do Passport: env no `.env.example` + teste de regressão do `/oauth/authorize`
- **Files**: `.env.example` (alterado), `tests/Feature/Oauth/PassportKeyResolutionTest.php` (novo)
- **Change**:
  1. `.env.example`: adicionar `PASSPORT_PRIVATE_KEY=` e `PASSPORT_PUBLIC_KEY=` (vazios — **apenas nomes**, nunca valores; comentário curto em pt-BR explicando o formato PEM multilinha e apontando para `php artisan passport:keys` como alternativa em storage). `config/passport.php:31-33` já lê essas envs — o mecanismo é do próprio Passport (`vendor/laravel/passport/src/PassportServiceProvider.php:281-289`: config set → chave por conteúdo; senão `storage_path` — confirmado em leitura do vendor). Não versionar nenhum caminho absoluto (AC do RF-09).
  2. Teste de regressão `PassportKeyResolutionTest` (espelhando `ConsentScreenTest`): gerar par de chaves de teste em runtime (`openssl_pkey_new` + export), setar `config(['passport.private_key' => ..., 'passport.public_key' => ...])`, criar client de authorization code (como `createConsentClient()`), e assert de que `GET /oauth/authorize` autenticado responde **200** sem `LogicException` de key path. Isso trava o caminho "keys por env/config" end-to-end.
  - Passos manuais de pós-deploy (fora do código, documentados aqui porque o SPEC exclui rotação): em produção, setar `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` (ou garantir `storage/oauth-*.key` real do ambiente) e `php artisan config:clear` — o path `file:///var/www/html/...` veio de resolução de base path de outro ambiente (config cache/imagens de container com base path divergente).
- **Covers**: RF-09
- **Tests**: `tests/Feature/Oauth/PassportKeyResolutionTest.php` — authorize 200 com keys via config; nenhum path absoluto versionado (grep de aceite: `grep -rn "/var/www" config/ app/` vazio)
- **Risk**: Medium — PEM em env é multilinha (quebras de linha/escapes frágeis); mitigado pelo teste com chaves reais em config
- **Dependencies**: none

### T07 — Blade guest-safe no `layouts/app` + teste offline/login
- **Files**: `resources/views/layouts/app.blade.php` (alterado), `tests/Feature/Auth/OfflineLayoutTest.php` (novo)
- **Change**:
  1. `resources/views/layouts/app.blade.php:20` — `@js(auth()->user()->name)` → null-safe (`@js(auth()->user()?->name)`); `:64` — `{{ $slot }}` → `{{ $slot ?? '' }}`. Causa raiz verificada: o layout é renderizado via `@extends` a partir de `resources/views/vendor/laravelpwa/offline.blade.php:1` (rota `GET /offline/` do package `silviolleite/laravelpwa` — `vendor/silviolleite/laravelpwa/Http/routes.php`), sem componente (logo, sem `$slot`) e para guest (logo, `user()` null). Mudança mínima e cirúrgica no layout; a página offline permanece inalterada.
  2. Teste `OfflineLayoutTest`: guest `GET /offline/` → 200 sem `Attempt to read property "name" on null` nem `Undefined variable $slot` (Laravel converte warnings em `ErrorException` → sem o fix a resposta é 500); guest `GET /login` → 200 (tela de login utilizável para o account linking, UI-01).
- **Covers**: UI-01
- **Tests**: `tests/Feature/Auth/OfflineLayoutTest.php` — guest 200 em `/offline/` e `/login`, sem exceção Blade
- **Risk**: Low — layout compartilhado com telas autenticadas (`x-app-layout` via `app/View/Components/AppLayout.php`); null-safe + `?? ''` não muda o comportamento autenticado; suíte existente (`composer ci`) cobre regressão
- **Dependencies**: none

## Execution Phases

| Phase | Tasks | Parallel-safe? |
|-------|-------|----------------|
| 1 — Correção da verificação Alexa (verificador, middleware, fixtures, factory, testes) | T01, T02, T03, T04, T05 | Não internamente — T01/T02 compartilham a interface `verify(): VerificationResult` (nunca separáveis: middleware tratando resultado-objeto como bool aceitaria tudo) e T03/T04/T05 são codependentes com T01 (a fixture nova só passa no verificador novo e o verificador novo só fica verde com a fixture/suíte novas). Fase única para o gate `composer ci` terminar verde. |
| 2 — Account linking: keys Passport + Blade login/offline | T06, T07 | Sim entre si (arquivos 100% disjuntos, sem interface compartilhada); sequencial após a Fase 1 apenas pelo gate de fase. |

Nota de desvio: o router sugeriu (exemplo) "Fase 2 = middleware log" — descartado por segurança: uma fase intermediária com `verify()` retornando objeto e middleware inalterado trataria qualquer resultado como válido (gate de segurança aberto entre fases). Middleware e verificador são inseparáveis.

## Risks

| Risk | Blast radius | Mitigation | Rollback |
|------|-------------|------------|----------|
| Enfraquecimento acidental da validação (RF-03/RF-05/RF-06) ao reescrever `isValidCertificateChain` | Endpoint `POST /api/alexa` aceita requisições forjadas (segurança) | Matriz T05 com casos negativos para cada guarda; keep list explícita dos passos inalterados em T01; review focado no diff do verificador | `git revert` do commit da Fase 1 — sem migração/schema envolvido |
| Trust store ausente/em produção (container sem `ca-certificates` ou `openssl.cafile` não apontado) → todas as requisições legítimas rejeitadas em prod (repetição do bug original em sentido oposto) | Skill Alexa 100% indisponível | Verificar presença do bundle no deploy (rollout abaixo); env override `ALEXA_CERT_TRUST_STORE` como escape; `chain_invalid` agora logado torna o diagnóstico imediato (antes era silencioso) | Revert da Fase 1 + flush do cache `alexa.certificate_chain.*` |
| Log de rejeição vazando dados sensíveis (corpo, token, segredo) | Vazamento em logs de produção (RNF-01) | Teste 9 de T05 inspeciona o contexto logado; middleware loga só `{reason}` | Revert da Fase 1 |
| Fixture de teste com validade curta → flakes futuros | Suíte Alexa falha esporadicamente anos à frente | Validade ≥10 anos na mini-PKI + `README.md` com regeneração | Regenerar fixtures via README |
| PEM multilinha em env (`PASSPORT_PRIVATE_KEY`) mal escapado → `/oauth/authorize` continua 500 | Account linking quebrado | Teste T06 com chaves reais via config; doc no `.env.example`; alternativa documentada `php artisan passport:keys` em storage real | Remover envs + `passport:keys` no storage do ambiente + `config:clear` |
| Mudança em `layouts/app.blade.php` quebrar telas autenticadas | Toda a UI web autenticada | Mudança null-safe mínima (semântica idêntica quando autenticado); suíte existente + teste novo | Revert do arquivo (mudança de 2 linhas) |
| `verify()` mudar de retorno quebra outros chamadores | Compilação/comportamento fora do middleware | Verificado: único chamador é `VerifyAlexaRequest.php:19` (grep em `app/`) | — |

## Contracts emitted

N/A — bugfix sem superfície nova (SPEC declara 0 contratos; envelope 400 e formatos existentes inalterados). Nenhum artifact emitido.

## Open Questions

- Nenhuma bloqueante. (A definição do trust store de produção é a única incógnita operacional — tratada como risco + passo de rollout, não como decisão de código: o código resolve via config/env/`openssl.cafile`/default.)

## Assumptions

- A imagem/ambiente de produção possui um bundle de CAs do sistema utilizável (`/etc/ssl/certs/ca-certificates.crt` ou equivalente) — `[UNVERIFIED]` (não há acesso ao ambiente de prod; o passo de rollout verifica).
- A causa-raiz do path Passport `file:///var/www/html/...` é resolução de base path de outro ambiente (config cache gerado em imagem Docker / env keys ausentes) — mecanismo confirmado em `vendor/laravel/passport/src/PassportServiceProvider.php:281-289` (config set → conteúdo; senão `storage_path`), mas a origem exata em produção é `[UNVERIFIED]`.
- `verify()` tem um único chamador (`VerifyAlexaRequest`) — verificado por grep em `app/`.
- Laravel converte os warnings Blade ("Attempt to read property… on null", "Undefined variable") em `ErrorException` (500) — comportamento padrão do `HandleExceptions`, `[UNVERIFIED]` no contexto deste repo (o teste T07 confirma).
- A rota `GET /offline/` serve `resources/views/vendor/laravelpwa/offline.blade.php` (view publicada sobrescreve `laravelpwa::offline`) — verificado em `vendor/silviolleite/laravelpwa/Http/routes.php` + `LaravelPWAController::offline`.
- Passport 13 registra as rotas `/oauth/*` automaticamente — verificado: nenhum `Passport::routes()` no app e `tests/Feature/Oauth/ConsentScreenTest.php` acessa `/oauth/authorize` com sucesso.