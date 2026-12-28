# Phases: fix-verificacao-assinatura-alexa

Gerado por /plan a partir de PLAN.md — view executável para `./ralph.sh .spec/features/fix-verificacao-assinatura-alexa/PHASES.md`.

## Phase 1: Correção da verificação Alexa (verificador, middleware, fixtures, factory, testes)

Antes de implementar, leia:
1. `.spec/features/fix-verificacao-assinatura-alexa/SPEC.md` — requisitos RIGID que esta fase cobre (RF-01 a RF-08, RNF-01, RNF-02)
2. `.spec/features/fix-verificacao-assinatura-alexa/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T01 — VerificationResult + correção do RequestVerifier (SAN, âncora trust store, algoritmo por header)
      Arquivos: `app/Services/Alexa/VerificationResult.php` (novo), `app/Services/Alexa/RequestVerifier.php` (alterado), `config/alexa.php` (alterado)
      Mudança: criar `VerificationResult` (ok/fail + constantes de código de motivo: `san_mismatch`, `chain_invalid`, `cert_url_invalid`, `signature_invalid`, `timestamp_expired`, `application_id_mismatch` + bordas `missing_headers`/`empty_body`/`invalid_payload`/`chain_fetch_failed`); `verify(): VerificationResult` retornando fail com código por passo; SAN default e `config/alexa.php` `required_san` mudam para `echo-api.amazon.com` (com hífen); cadeia: manter datas de validade + verificação par-a-par, remover exigência de último cert autoassinado (`RequestVerifier.php:181-188`) e ancorar em raiz do trust store do sistema (`openssl_x509_checkpurpose` ou âncora manual contra bundle de CAs; resolução `config('alexa.certificate.trust_store')` novo → `openssl.cafile` → default do SO), documentando a abordagem em comentário no código; assinatura por header: `Signature` → SHA1withRSA, `Signature-256` → SHA256withRSA, válida se ao menos um header presente verifica com seu algoritmo (substitui loop SHA256→SHA1 de `:242-246`); inalterados: allowlist de URL (`:63-97`), timestamp ±150s, `applicationId` via `hash_equals`, fetch 5s + cache 24h
      Cobre: RF-01, RF-02, RF-03, RF-04, RF-05, RF-06
      Acceptance criteria: leaf com SAN `echo-api.amazon.com` passa da etapa de certificado e SAN divergente produz fail com `san_mismatch`; cadeia cujo último cert não é autoassinado mas ancora no trust store é aceita e cadeia sem âncora produz `chain_invalid`; `Signature` válida em SHA1 e/ou `Signature-256` válida em SHA256 sobre o corpo bruto passam; `grep -n "echo.api.amazon.com" app/Services/Alexa/RequestVerifier.php config/alexa.php` não retorna o SAN antigo como valor exigido
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — casos da matriz T05 (RED-first)
- [ ] T02 — Log de motivo na rejeição 400 do middleware
      Arquivos: `app/Http/Middleware/VerifyAlexaRequest.php` (alterado)
      Mudança: quando `verify()` retornar fail, gravar `Log::warning('Alexa request rejected', ['reason' => $result->reason()])` — apenas o código de motivo, sem corpo da requisição, access tokens ou segredos (RNF-01); resposta permanece exatamente `response()->json(['message' => 'Requisição inválida.'], 400)`
      Cobre: RF-07, RNF-01
      Acceptance criteria: cada uma das seis causas de rejeição grava `Log::warning` com o código correspondente e nenhum log contém corpo bruto, `accessToken` ou valores de `ALEXA_SKILL_CLIENT_*`; envelope 400 inalterado
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — assert de `Log::warning` por causa + inspeção de conteúdo sem segredo
- [ ] T03 — Regenerar fixtures: mini-PKI ancorada em trust store de teste
      Arquivos: `tests/Fixtures/Alexa/cert_chain.pem` (regerado), `tests/Fixtures/Alexa/private.pem` (regerado), `tests/Fixtures/Alexa/test-trust-store.pem` (novo), `tests/Fixtures/Alexa/cert_chain_wrong_san.pem` (novo), `tests/Fixtures/Alexa/README.md` (novo)
      Mudança: substituir cadeia autoassinada por mini-PKI de teste — CA raiz commitada como `test-trust-store.pem` (validade ≥10 anos), intermediária assinada pela raiz, leaf com SAN `DNS:echo-api.amazon.com`; `cert_chain.pem` (arquivo "baixado") contém leaf + intermediária SEM a raiz; `private.pem` = chave do leaf; `cert_chain_wrong_san.pem` = leaf com SAN divergente + mesma intermediária; `README.md` documenta comandos openssl de regeneração (sem rede)
      Cobre: RF-02, RF-08
      Acceptance criteria: os 4 PEMs existem em `tests/Fixtures/Alexa/`; o leaf de `cert_chain.pem` carrega SAN `echo-api.amazon.com`; `cert_chain.pem` não contém a raiz autoassinada; `openssl verify` da cadeia ancora em `test-trust-store.pem`
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — casos SAN ok/divergente e cadeia ancorada/não-ancorada
- [ ] T04 — AlexaRequestFactory: assinatura por algoritmo e override do trust store
      Arquivos: `tests/Support/AlexaRequestFactory.php` (alterado)
      Mudança: `sign()` passa a assinar SHA1withRSA por padrão (header `Signature` exige SHA1 — a factory atual assina SHA256 em `:97`) com parâmetro de algoritmo; `headers()` monta `Signature` (SHA1) e/ou `Signature-256` (SHA256) conforme parâmetro; helper para setar `config(['alexa.certificate.trust_store' => <test-trust-store.pem>])`; `fakeCertificateChain()` (`:125-130`) permanece interceptando o download (offline)
      Cobre: RF-04, RF-08, RNF-02
      Acceptance criteria: `AlexaRequestFactory::headers($payload)` produz assinatura SHA1 verificável no header `Signature` contra o leaf da fixture nova; existe caminho para enviar `Signature-256` SHA256; nenhum caso de teste dispara HTTP real
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — casos SHA1 e SHA256
- [ ] T05 — Reescrita de RequestVerificationTest — matriz RF-08 + logs RF-07 + no-secrets RNF-01
      Arquivos: `tests/Feature/Alexa/RequestVerificationTest.php` (reescrito)
      Mudança: suíte reescrita com `Cache::flush()` + `fakeCertificateChain()` + trust store apontado para a fixture (offline): (1) requisição válida SHA1 chega ao controller 200; (2) requisição válida com `Signature-256` SHA256 passa; (3) SAN divergente → 400 + log `san_mismatch`; (4) cadeia sem âncora no trust store → 400 + log `chain_invalid`; (5) assinatura inválida em todos os headers presentes → 400 + log `signature_invalid`; (6) timestamp 151s passado/futuro → 400 + log `timestamp_expired`; (7) applicationId divergente → 400 + log `application_id_mismatch`; (8) URL fora do allowlist (`https://evil.example.com/echo.api/cert.pem`) → 400 + log `cert_url_invalid`; (9) em cada rejeição, assert de que o conteúdo logado não contém corpo bruto, `accessToken` nem valores de `ALEXA_SKILL_CLIENT_*`; manter rota de teste `/_test/alexa-verification` + assert de não-mutação de items
      Cobre: RF-01, RF-02, RF-03, RF-04, RF-05, RF-06, RF-07, RF-08, RNF-01, RNF-02
      Acceptance criteria: `./vendor/bin/pest --parallel tests/Feature/Alexa/` verde com a rede desabilitada no processo de teste; `composer ci` verde
      Testes: `tests/Feature/Alexa/RequestVerificationTest.php` — é o próprio artefato

## Phase 2: Account linking — keys Passport + Blade login/offline

Antes de implementar, leia:
1. `.spec/features/fix-verificacao-assinatura-alexa/SPEC.md` — requisitos RIGID que esta fase cobre (RF-09, UI-01)
2. `.spec/features/fix-verificacao-assinatura-alexa/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T06 — Keys do Passport: env no .env.example + teste de regressão do /oauth/authorize
      Arquivos: `.env.example` (alterado), `tests/Feature/Oauth/PassportKeyResolutionTest.php` (novo)
      Mudança: adicionar `PASSPORT_PRIVATE_KEY=` e `PASSPORT_PUBLIC_KEY=` vazios ao `.env.example` (apenas nomes, nunca valores; comentário pt-BR sobre formato PEM multilinha e alternativa `php artisan passport:keys`); criar teste de regressão espelhando `ConsentScreenTest`: gerar par de chaves em runtime, setar `config(['passport.private_key' => ..., 'passport.public_key' => ...])`, criar client de authorization code e assert de que `GET /oauth/authorize` autenticado responde 200 sem `LogicException` de key path; não versionar nenhum caminho absoluto de key em `config/`/`app/`
      Cobre: RF-09
      Acceptance criteria: `grep -n "PASSPORT_PRIVATE_KEY\|PASSPORT_PUBLIC_KEY" .env.example` retorna as entradas vazias; `grep -rn "/var/www" config/ app/` não retorna nada; o teste do authorize 200 passa; passos manuais de pós-deploy documentados no PLAN.md (setar envs ou `passport:keys` + `config:clear`)
      Testes: `tests/Feature/Oauth/PassportKeyResolutionTest.php` — authorize 200 com keys via config
- [ ] T07 — Blade guest-safe no layouts/app + teste offline/login
      Arquivos: `resources/views/layouts/app.blade.php` (alterado), `tests/Feature/Auth/OfflineLayoutTest.php` (novo)
      Mudança: linha 20 `@js(auth()->user()->name)` → null-safe `@js(auth()->user()?->name)`; linha 64 `{{ $slot }}` → `{{ $slot ?? '' }}` (o layout é renderizado via `@extends` por `resources/views/vendor/laravelpwa/offline.blade.php:1` — sem `$slot`, para guest); criar teste: guest `GET /offline/` → 200 sem "Attempt to read property name on null" nem "Undefined variable $slot"; guest `GET /login` → 200
      Cobre: UI-01
      Acceptance criteria: guest `GET /offline/` e `GET /login` respondem 200 sem `ErrorException` Blade; comportamento autenticado inalterado (suíte existente verde)
      Testes: `tests/Feature/Auth/OfflineLayoutTest.php` — guest 200 em `/offline/` e `/login`