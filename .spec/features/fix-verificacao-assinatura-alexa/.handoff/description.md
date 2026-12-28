# Corrigir verificação de assinatura Alexa — descrição original

Corrija a verificação de requisições Alexa neste projeto. Diagnóstico já feito em produção (não precisa reinvestigar do zero):

## Sintoma

Invocação real pelo simulador do console da Amazon chegou ao `POST /api/alexa`, mas o middleware `VerifyAlexaRequest` respondeu 400 `{"message":"Requisição inválida."}` antes do controller, sem exceção e sem log do motivo. Cabeçalhos Signature/SignatureCertChainUrl estavam presentes e o download da cadeia de certificados funcionou (cache gravado, 3 certificados).

## Causas confirmadas no `RequestVerifier`

1. **SAN errado**: o certificado leaf real da Amazon tem subjectAltName `DNS:echo-api.amazon.com` (com hífen), mas `config/alexa.php`/default do verificador exige `echo.api.amazon.com` (com pontos). A documentação oficial da Amazon confirma: o SAN esperado é `echo-api.amazon.com`.
2. **Cadeia mal validada**: `isValidCertificateChain()` exige que o último certificado da cadeia seja autoassinado. Na cadeia real, o último é "Amazon Root CA 1" assinado por "Starfield Services Root Certificate Authority - G2", que não vem no arquivo baixado. Exigir raiz autoassinada no arquivo é incorreto.

## Correção esperada

1. SAN esperado: `echo-api.amazon.com` (config e default).
2. Validação de cadeia conforme a documentação oficial da Amazon para skills hospedadas em HTTPS:
   - URL do certificado: HTTPS, host `s3.amazonaws.com`, caminho começando com `/echo.api/`, porta 443 se especificada.
   - Baixar e parsear a cadeia PEM; verificar datas de validade de cada certificado.
   - Leaf contém SAN `echo-api.amazon.com`.
   - Cada certificado é assinado pelo seguinte da cadeia (`openssl_x509_verify`).
   - A cadeia ancora numa raiz confiável do sistema: use o bundle de CAs do sistema operacional/PHP (`openssl.cafile` ou caminho padrão) para validar a âncora, em vez de exigir autoassinatura do último certificado do arquivo. Se a abordagem for validar a cadeia completa com `openssl_x509_checkpurpose` ou equivalente usando o trust store do sistema, documente no código.
   - Não enfraqueça a verificação: nada de aceitar qualquer certificado, pular assinatura ou aceitar SAN divergente.
3. Assinatura da requisição: validar com a chave pública do leaf sobre o corpo bruto, algoritmo conforme documentação da Amazon (SHA1withRSA no header `Signature`; se implementar também `Signature-256`, SHA256withRSA). Timestamp dentro da tolerância de 150 segundos. `applicationId` igual a `ALEXA_SKILL_ID`.
4. **Log do motivo de rejeição**: quando o middleware responder 400, grave `Log::warning` com um código de motivo (ex.: `san_mismatch`, `chain_invalid`, `signature_invalid`, `timestamp_expired`, `application_id_mismatch`, `cert_url_invalid`) — sem logar corpo da requisição, tokens nem segredos. Isso teria economizado este diagnóstico.
5. Testes automatizados cobrindo: SAN correto aceito, SAN divergente rejeitado, cadeia ancorada em raiz do trust store aceita (use fixture com cadeia gerada para teste ou mock do download), assinatura inválida rejeitada, timestamp expirado rejeitado, applicationId divergente rejeitado. Os testes existentes devem continuar passando.

## Problema paralelo encontrado nos logs (corrigir também)

- `GET /oauth/authorize` retornou 500: `LogicException "Key path file:///var/www/html/storage/oauth-private.key does not exist or is not readable"`. As chaves existem no projeto (criadas no deploy, legíveis pelo usuário do servidor web), mas o caminho resolvido aponta para `/var/www/html/...`, que não é a raiz real do projeto em produção. Verifique a configuração do Passport (`config/passport.php`, variáveis `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` ou `Passport::loadKeysFrom`) e corrija para o caminho real, sem depender de caminho absoluto hardcoded de outro ambiente. Account linking depende disso.
- Erros de Blade em `layouts/app.blade.php` nas telas de login ("Attempt to read property name on null" e "Undefined variable $slot"): investigue e corrija, pois a tela de login é usada no account linking.

## Entrega

- Não coloque segredos no código nem no repositório.
- Ao final, resuma: arquivos alterados, como a cadeia passou a ser validada, testes rodados e resultado, e qualquer passo manual necessário no servidor após o deploy.