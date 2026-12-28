# SPEC: fix-verificacao-assinatura-alexa

## Metadata
- Source: developer description via /plan
- Service: lista-compras (monolito Laravel 12 + Livewire 3, superfície Alexa em `app/Services/Alexa`)
- Tier: standard
- Version: 1.0
- Architecture references: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md`

## Context

Bugfix com diagnóstico de produção pronto. A invocação real da skill (simulador do console da Amazon) chega a `POST /api/alexa` mas o middleware `VerifyAlexaRequest` responde 400 `{"message":"Requisição inválida."}` antes do controller, sem exceção e sem log do motivo — o diagnóstico de produção já confirmou as duas causas no `RequestVerifier`:

1. **SAN errado**: o leaf real da Amazon traz `DNS:echo-api.amazon.com` (com hífen), mas o verificador exige `echo.api.amazon.com` (com pontos) — verificado em `app/Services/Alexa/RequestVerifier.php:219` (default) e `config/alexa.php:39` (`required_san`).
2. **Cadeia mal validada**: `isValidCertificateChain()` exige que o último certificado do arquivo baixado seja autoassinado (`app/Services/Alexa/RequestVerifier.php:181-188`). Na cadeia real o último cert é o "Amazon Root CA 1" assinado pelo "Starfield Services Root CA - G2", que não vem no arquivo — a âncora correta é o trust store de CAs do sistema operacional/PHP (`openssl.cafile` ou padrão).

Dois defeitos paralelos bloqueiam o account linking, confirmados nos logs de produção:

3. **Passport keys**: `GET /oauth/authorize` retorna 500 (`LogicException: Key path file:///var/www/html/storage/oauth-private.key does not exist`). `config/passport.php:31-33` já suporta `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` via env, mas nada no app chama `Passport::loadKeysFrom` (grep sem ocorrências em `app/`, `config/`, `bootstrap/`); a resolução cai no path default, que em produção aponta para uma raiz de outro ambiente.
4. **Erros Blade na tela de login**: `resources/views/layouts/app.blade.php:20` chama `auth()->user()->name` (null para guest → "Attempt to read property name on null") e `:64` usa `{{ $slot }}` (indefinido quando o layout é renderizado via `@extends`, não como componente). O gatilho é `resources/views/vendor/laravelpwa/offline.blade.php:1`, que estende `layouts.app` e é servido pelo service worker da PWA a usuários não autenticados — exatamente o fluxo de login do account linking.

Sem superfície de API nova: o formato do envelope 400 e os contratos existentes do endpoint não mudam; muda a correção do comportamento interno. Conforme `AGENTS.md`/`docs/agents/architecture.md`: HTTP middleware faz o gating e **delega** a verificação para `app/Services/Alexa` (camada Alexa services é dona de request verification); toda mudança de comportamento vem com teste Pest em `tests/Feature/` espelhando a estrutura existente (Alexa em `tests/Feature/Alexa/`, fixtures em `tests/Fixtures/Alexa/`, factory `tests/Support/AlexaRequestFactory.php`); o gate `composer ci` (Pint + PHPStan + Pest) deve passar; nunca expor conteúdo de `storage/oauth-*.key` ou `.env`.

## AS IS — Estado atual

```mermaid
flowchart TB
  Echo["Simulador Alexa"] -->|"POST /api/alexa"| MW["VerifyAlexaRequest"]

  subgraph Verificacao["RequestVerifier.verify - com os 2 defeitos"]
    MW --> C1["1. valida URL do certificado<br/>(https, s3.amazonaws.com, /echo.api/, porta 443)"]
    C1 --> C2["2. baixa cadeia PEM<br/>(cache 24h por hash da URL)"]
    C2 --> C3["3. SAN do leaf deve ser echo.api.amazon.com<br/>(com pontos - ERRADO)"]
    C3 --> C4["4. ultimo cert do arquivo deve ser autoassinado<br/>(ERRADO - raiz real nao vem no arquivo)"]
    C4 --> C5["5. assinatura no corpo bruto<br/>(tenta SHA256 depois SHA1)"]
    C5 --> C6["6. timestamp dentro de +/-150s"]
    C6 --> C7["7. applicationId igual a ALEXA_SKILL_ID"]
  end

  C3 -.|"falha silenciosa"| R400["400 Requisicao invalida<br/>(sem log do motivo)"]
  C4 -.|"falha silenciosa"| R400

  subgraph Login["Account linking - com os 2 defeitos paralelos"]
    Guest["Usuario nao autenticado"] -->|"GET /oauth/authorize"| AUTH["authorize do Passport"]
    AUTH -->|"key path /var/www/html"| E500["500 LogicException<br/>oauth-private.key inacessivel"]
    Guest -->|"offline PWA"| OFF["vendor/laravelpwa/offline.blade.php"]
    OFF -->|"@extends"| LAY["layouts/app.blade.php"]
    LAY --> BERR["auth user null na linha 20<br/>e slot indefinido na linha 64"]
  end
```

Fluxo atual do slice: a cadeia de verificação rejeita a requisição legítima da Amazon nos passos 3 (SAN com pontos) e 4 (raiz autoassinada) e responde 400 sem qualquer log de motivo. Em paralelo, o account linking quebra no `GET /oauth/authorize` (key path de outro ambiente) e o fallback offline da PWA explode `layouts/app.blade.php` para guests.

## TO BE — Estado proposto

```mermaid
flowchart TB
  Echo["Simulador Alexa"] -->|"POST /api/alexa"| MWA["VerifyAlexaRequest (alterado)"]

  subgraph Verificacao2["RequestVerifier.verify (alterado)"]
    MWA --> C1A["1. valida URL do certificado<br/>(inalterado)"]
    C1A --> C2A["2. baixa cadeia PEM<br/>(inalterado, cache 24h)"]
    C2A --> C3N["3. SAN do leaf deve ser echo-api.amazon.com (alterado)"]
    C3N --> C4N["4. cada cert assinado pelo seguinte e<br/>cadeia ancora no trust store do sistema (alterado)"]
    C4N --> TRUST[("bundle de CAs do sistema<br/>openssl.cafile ou padrao (novo)")]
    C4N --> C5N["5. assinatura no corpo bruto<br/>SHA1withRSA no header Signature<br/>e SHA256withRSA se Signature-256 (alterado)"]
    C5N --> C6A["6. timestamp dentro de +/-150s (inalterado)"]
    C6A --> C7A["7. applicationId igual a ALEXA_SKILL_ID (inalterado)"]
  end

  C3N -.|"falha + Log::warning san_mismatch"| R400N["400 Requisicao invalida"]
  C4N -.|"falha + Log::warning chain_invalid"| R400N
  C1A -.|"URL invalida + Log::warning cert_url_invalid"| R400N

  subgraph Login2["Account linking (corrigido)"]
    GuestA["Usuario nao autenticado"] -->|"GET /oauth/authorize"| AUTHA["authorize do Passport (alterado)"]
    AUTHA -->|"PASSPORT_PRIVATE_KEY /<br/>PASSPORT_PUBLIC_KEY via env"| KEYS[("chaves na raiz real do projeto (novo)")]
    GuestA -->|"offline PWA"| OFFA["offline PWA (alterado)"]
    OFFA --> LAYA["layouts/app.blade.php (alterado)"]
    LAYA --> OK["renderiza sem erros para guests"]
  end
```

Legenda PT-BR: os nós alterados `C3N` e `C4N` realizam RF-01 e RF-02 (SAN com hífen e âncora no trust store do sistema, abolindo a exigência de raiz autoassinada); o nó `MWA` mais os logs de motivo nas arestas de rejeição realizam RF-07; `C5N` realiza RF-04 (algoritmo por header); `KEYS` realiza RF-09 (keys do Passport via env, sem path absoluto de outro ambiente); `LAYA`/`OK` realizam UI-01 (layouts/app renderiza sem erros para usuários não autenticados). RF-03, RF-05 e RF-06 são guardas de regressão dos passos inalterados (URL, timestamp, applicationId).

## Scope
- **In**: correção do `RequestVerifier` (SAN, âncora de cadeia em trust store, algoritmo de assinatura por header), log de motivo na rejeição 400 do middleware `VerifyAlexaRequest`, resolução das keys do Passport em produção, correção dos erros Blade na tela de login/fluxo offline PWA, nova fixture de cadeia ancorada em trust store de teste (ou mock do download), reescrita de `tests/Feature/Alexa/RequestVerificationTest.php` junto.
- **Out**: mudanças no formato de resposta do endpoint `POST /api/alexa` (envelope 400 permanece `{"message":"Requisição inválida."}`), novos endpoints/contratos de API, alterações no interaction model ou intents, mudanças em rate limiting, alterações no fluxo de account linking além do deploy das keys, rotação/geração de chaves de produção (passo manual pós-deploy, documentado).

## RIGID (Non-Negotiable)

### Functional Requirements

- RF-01 [State-Driven]: Quando o verificador validar o certificado leaf da cadeia baixada, o sistema deverá exigir SAN `DNS:echo-api.amazon.com` (com hífen), tanto em `config/alexa.php` (`required_san`, verificado em `config/alexa.php:39`) quanto no default do verificador (verificado em `app/Services/Alexa/RequestVerifier.php:219`), e rejeitar com 400 qualquer leaf com SAN divergente.
  - AC: Requisição assinada com leaf contendo SAN `echo-api.amazon.com` passa da etapa de certificado; leaf com qualquer outro SAN recebe 400 e `Log::warning` contendo `san_mismatch`.

- RF-02 [State-Driven]: Quando o verificador validar a cadeia de certificados, o sistema deverá (a) verificar datas de validade de cada certificado, (b) verificar que cada certificado é assinado pelo seguinte do arquivo e (c) ancorar a cadeia numa raiz confiável do trust store do sistema operacional/PHP (`openssl.cafile` ou caminho padrão) — e não deverá exigir que o último certificado do arquivo baixado seja autoassinado (comportamento atual em `app/Services/Alexa/RequestVerifier.php:181-188`).
  - AC: Cadeia cujo último certificado do arquivo não é autoassinado mas ancora em raiz do trust store é aceita; cadeia que não ancora em nenhuma raiz confiável do trust store recebe 400 e `Log::warning` contendo `chain_invalid`.

- RF-03 [Unwanted]: Para impedir regressão de segurança, o sistema não deverá enfraquecer a validação da URL do certificado: esquema HTTPS, host `s3.amazonaws.com` ou `*.s3.amazonaws.com`, path com prefixo `/echo.api/`, porta 443 quando especificada, sem `..` nem userinfo (comportamento atual de `isAllowedCertChainUrl`, verificado em `app/Services/Alexa/RequestVerifier.php:63-97`).
  - AC: `SignatureCertChainUrl` fora dessas regras (ex.: `https://evil.example.com/echo.api/cert.pem`) recebe 400 e `Log::warning` contendo `cert_url_invalid`.

- RF-04 [State-Driven]: Quando o verificador validar a assinatura da requisição, o sistema deverá verificar a assinatura sobre o corpo bruto com a chave pública do leaf, usando SHA1withRSA para o header `Signature` e SHA256withRSA para o header `Signature-256` quando presente; a requisição é válida se ao menos um dos headers presentes verifica com seu algoritmo correspondente.
  - AC: Requisição com `Signature` válida (SHA1withRSA sobre o corpo bruto) passa; requisição com assinatura inválida em todos os headers presentes recebe 400 e `Log::warning` contendo `signature_invalid`.

- RF-05 [State-Driven]: Quando o verificador validar o timestamp, o sistema deverá exigir `request.timestamp` dentro da tolerância de ±150 segundos (verificado em `config/alexa.php:27`).
  - AC: Timestamp com 151 segundos no passado ou no futuro recebe 400 e `Log::warning` contendo `timestamp_expired`.

- RF-06 [State-Driven]: Quando o verificador validar a identidade da skill, o sistema deverá exigir `session.application.applicationId` igual a `config('alexa.application_id')` (env `ALEXA_SKILL_ID`), comparado com `hash_equals`.
  - AC: `applicationId` divergente recebe 400 e `Log::warning` contendo `application_id_mismatch`.

- RF-07 [Unwanted]: Quando o middleware `VerifyAlexaRequest` responder 400, o sistema não deverá omitir o motivo: deverá gravar `Log::warning` com um código de motivo (`san_mismatch`, `chain_invalid`, `signature_invalid`, `timestamp_expired`, `application_id_mismatch`, `cert_url_invalid`) e sem registrar corpo da requisição, access tokens ou segredos (comportamento atual sem log, verificado em `app/Http/Middleware/VerifyAlexaRequest.php:20`).
  - AC: Para cada uma das seis causas de rejeição existe um teste que falha se o `Log::warning` correspondente não é gravado; nenhum log de rejeição contém o corpo bruto, o `accessToken` ou valores de `ALEXA_SKILL_CLIENT_*`.

- RF-08 [Event-Driven]: Quando a suíte de testes for executada, os casos deverão cobrir a matriz — SAN correto aceito, SAN divergente rejeitado, cadeia ancorada em trust store aceita (via fixture com cadeia gerada para teste ou mock do download), assinatura inválida rejeitada, timestamp expirado rejeitado, applicationId divergente rejeitado — sem acesso à rede, e os testes existentes deverão continuar passando.
  - AC: `./vendor/bin/pest --parallel` termina verde com a rede desabilitada no processo de teste (downloads de certificado interceptados por fake/fixture), incluindo os casos atuais de `tests/Feature/Alexa/RequestVerificationTest.php` reescritos para a nova âncora de confiança.

- RF-09 [State-Driven]: Quando a aplicação resolver as chaves do Passport em produção, o caminho deverá vir de `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` (env, já lidas em `config/passport.php:31-33`) ou de `Passport::loadKeysFrom` relativo à raiz real do projeto — e não deverá conter caminho absoluto de outro ambiente (ex.: `/var/www/html`).
  - AC: Nenhum caminho absoluto de key está versionado em `config/`/`app/`; num ambiente com as env vars configuradas, `GET /oauth/authorize` autenticado responde 200 e o log não contém `LogicException` de key path.

### UI Requirements

- UI-01 [Unwanted]: Quando um usuário não autenticado acessar a tela de login ou a página offline da PWA (que renderiza `resources/views/layouts/app.blade.php` via `@extends` a partir de `resources/views/vendor/laravelpwa/offline.blade.php:1`), o sistema não deverá emitir "Attempt to read property name on null" (line 20, `auth()->user()->name`) nem "Undefined variable $slot" (line 64).
  - AC: `GET /login` e o render da página offline como guest retornam 200 sem nenhuma das duas mensagens de erro no log; a tela de login permanece utilizável para o fluxo de account linking.

### Non-Functional Requirements

- RNF-01: Nenhum log gravado por este bugfix contém segredo (corpo da requisição, access token, client secret, conteúdo de `storage/oauth-*.key` ou valores de `.env`) — verificado por teste que inspeciona o conteúdo logado.
- RNF-02: A suíte de Alexa é determinística e executa offline (fixtures em `tests/Fixtures/Alexa/` + download mockado), sem requisições HTTP reais.

## FLEXIBLE (Implementation Suggestions)

- Âncora de confiança: `openssl_x509_checkpurpose(X509_PURPOSE_ANY, cafile: <trust store>)` ou verificação manual da âncora contra o bundle de CAs do sistema; permitir injetar/override do caminho do trust store em teste (ex.: config `alexa.certificate.trust_store` default para o `openssl.cafile`/padrão do sistema), mantendo em produção o bundle do SO/PHP.
- Fixture de teste: gerar uma mini-PKI de teste (leaf com SAN `echo-api.amazon.com` + intermediária + âncora publicada num trust store de teste commitado como fixture), reescrevendo `tests/Fixtures/Alexa/cert_chain.pem` e `private.pem`; o download do certificado já é faked em `tests/Support/AlexaRequestFactory.php:125-130` — reutilizar esse mecanismo.
- Estrutura de log de motivo: um enum/set de códigos no `RequestVerifier` com retorno do motivo (ex.: resultado tipado `verify(): VerificationResult` em vez de `bool`), deixando o middleware com a responsabilidade de logar (mantém o layering HTTP → services do `docs/agents/architecture.md`). Códigos adicionais para casos de borda (header ausente, corpo vazio, JSON inválido) podem complementar os seis do RF-07 — ex.: `missing_headers`, `empty_body`.
- Passport: preferir as env vars `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` no `.env` de produção (não versionadas, respeitando a regra do AGENTS.md de nunca expor keys), documentando no resumo final o passo manual pós-deploy.
- Blade: `@inject`/null-safe no layout (`auth()->user()?->name` com fallback, `$slot ?? ''` ou conversão da página offline para um layout próprio sem dependência de `$slot`), ou fazer a página offline estender `layouts.guest` — o detalhe é interno; o que importa é UI-01.
- Manter o cache 24h da cadeia por URL (hash sha256) como está (`app/Services/Alexa/RequestVerifier.php:99-128`).

## Acceptance Criteria Summary

| ID | Criterion | Testable? |
|----|-----------|-----------|
| RF-01 | SAN `echo-api.amazon.com` exigido; divergente → 400 + `san_mismatch` | Sim |
| RF-02 | Cadeia ancora em trust store do sistema, não em autoassinatura do arquivo; falha → 400 + `chain_invalid` | Sim |
| RF-03 | URL do certificado fora do allowlist → 400 + `cert_url_invalid` (sem regressão) | Sim |
| RF-04 | SHA1withRSA (`Signature`) / SHA256withRSA (`Signature-256`) sobre corpo bruto; inválida → 400 + `signature_invalid` | Sim |
| RF-05 | Timestamp ±150s; expirado → 400 + `timestamp_expired` | Sim |
| RF-06 | `applicationId` == `ALEXA_SKILL_ID` via `hash_equals`; divergente → 400 + `application_id_mismatch` | Sim |
| RF-07 | Todo 400 grava `Log::warning` com código de motivo, sem dados sensíveis | Sim |
| RF-08 | Matriz de 6 casos coberta offline; suíte existente reescrita e verde | Sim |
| RF-09 | Keys Passport via env/relativo; `/oauth/authorize` sem 500; sem path absoluto versionado | Sim |
| UI-01 | Login/offline PWA renderizam sem os dois erros Blade para guests | Sim |
| RNF-01 | Logs sem corpo/token/segredo (verificado por teste) | Sim |
| RNF-02 | Suíte Alexa determinística, sem rede | Sim |

## Distribution by Repo (if multi-repo)

Mono-repo (`lista-compras`) — não aplicável.