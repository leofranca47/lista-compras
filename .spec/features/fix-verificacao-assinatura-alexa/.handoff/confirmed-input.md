# Confirmed normalized input (router checkpoint approved)

- Summary: Corrigir a verificação de assinatura Alexa no `RequestVerifier` (SAN `echo-api.amazon.com` com hífen, cadeia ancorada em trust store do sistema em vez de autoassinatura, log de motivo na rejeição 400) + corrigir keys do Passport em produção e erros Blade na tela de login.
- Slug: fix-verificacao-assinatura-alexa
- Tier: standard (~8 ACs, single-repo, bugfix com diagnóstico pronto, sem superfície de API nova)

## Confirmed acceptance criteria (source of truth for SPEC)

1. SAN esperado é `echo-api.amazon.com` (com hífen) em config e default do verificador; SAN divergente rejeitado.
2. Cadeia validada conforme doc oficial da Amazon: URL do certificado (HTTPS, `s3.amazonaws.com`, path `/echo.api/`, porta 443), parse PEM, datas de validade, leaf com SAN, cada cert assinado pelo seguinte, âncora em raiz do trust store do sistema (`openssl.cafile`/default) — sem exigir autoassinatura do último cert do arquivo, sem enfraquecer verificação.
3. Assinatura validada com a chave pública do leaf sobre o corpo bruto: SHA1withRSA no header `Signature` (e SHA256withRSA se `Signature-256`); timestamp dentro da tolerância de 150s; `applicationId` == `ALEXA_SKILL_ID`.
4. Rejeição 400 grava `Log::warning` com código de motivo (`san_mismatch`, `chain_invalid`, `signature_invalid`, `timestamp_expired`, `application_id_mismatch`, `cert_url_invalid`) — sem corpo da requisição, tokens ou segredos.
5. Testes cobrem: SAN correto aceito, SAN divergente rejeitado, cadeia ancorada em trust store aceita (fixture/mock do download), assinatura inválida rejeitada, timestamp expirado rejeitado, applicationId divergente rejeitado; testes existentes continuam passando.
6. Keys do Passport resolvem o caminho real em produção (via `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` ou `Passport::loadKeysFrom` relativo), sem caminho absoluto hardcoded de outro ambiente; `GET /oauth/authorize` sem 500.
7. Erros Blade em `layouts/app.blade.php` ("read property name on null", "Undefined variable $slot") investigados e corrigidos — tela de login funcional para account linking.
8. Entrega: sem segredos no repo; resumo final com arquivos alterados, como a cadeia passou a ser validada, testes rodados/resultado e passos manuais pós-deploy.

## Router-noted points for specifier/clarifier

- (a) Fixture atual `tests/Fixtures/Alexa/cert_chain.pem` certamente foi gerada como cadeia autoassinada — precisará de fixture nova (cadeia gerada para teste ancorada em trust store de teste) ou mock do download; testes NÃO devem depender de rede.
- (b) `config/alexa.php` tem `required_san` atual `echo.api.amazon.com` (com pontos) — muda para `echo-api.amazon.com`; default do verificador idem.
- (c) Problema Passport: `config/passport.php` publicado no repo — verificar como resolve o key path hoje (`storage/oauth-private.key` relativo via `Passport::loadKeysFrom`?) e por que em produção resolveu para `/var/www/html/...`.
- (d) Erros Blade: `resources/views/layouts/app.blade.php` vs componentes `app/View/Components/AppLayout.php` — investigar qual a tela de login (`x-app-layout`? `x-guest-layout`?) usa e por que `$slot`/`name` undefined.
- (e) Bugfix — sem superfície de API nova; contratos formais provavelmente N/A (comportamento do endpoint não muda de formato, só de correção).
- (f) "Testes existentes devem continuar passando" — RequestVerificationTest atual provavelmente testa cadeia autoassinada e precisará ser reescrito junto com o fixture.