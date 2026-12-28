# Fixtures de verificação Alexa

Mini-PKI de teste, gerada localmente com OpenSSL (sem acesso à rede), usada
pelos testes de `tests/Feature/Alexa/`. Nenhum certificado de produção é
versionado aqui.

Arquivos:

- `test-trust-store.pem` — CA raiz de teste (trust store usado nos testes via
  `config(['alexa.certificate.trust_store' => ...])`).
- `intermediate.pem` — CA intermediária assinada pela raiz.
- `leaf.pem` — certificado leaf com SAN `DNS:echo-api.amazon.com`, assinado
  pela intermediária.
- `cert_chain.pem` — arquivo "baixado" pela aplicação: leaf + intermediária,
  **sem** a raiz (espelha a cadeia real da Amazon, cujo último cert do arquivo
  não é autoassinado).
- `cert_chain_wrong_san.pem` — leaf com SAN divergente
  (`DNS:echo.api.amazon.com`) + a mesma intermediária.
- `private.pem` — chave privada do leaf de `cert_chain.pem`.

Os arquivos `intermediate.pem` e `leaf.pem` ficam apenas no diretório
temporário de geração; os quatro arquivos acima (`test-trust-store.pem`,
`cert_chain.pem`, `cert_chain_wrong_san.pem`, `private.pem`) são os
versionados.

## Regeneração

Execute os comandos abaixo (por exemplo, dentro do container Sail). Os
certificados têm validade de 7000–7300 dias (~19–20 anos) para evitar flakes
no futuro.

```sh
set -eu
rm -rf /tmp/alexa-pki && mkdir -p /tmp/alexa-pki && cd /tmp/alexa-pki

# CA raiz de teste (validade ~20 anos)
openssl genrsa -out root.key 2048
openssl req -x509 -new -key root.key -sha256 -days 7300 \
  -subj "/CN=Alexa Test Root CA" \
  -addext "basicConstraints=critical,CA:TRUE,pathlen:1" \
  -addext "keyUsage=critical,keyCertSign,cRLSign" \
  -out root.pem

# CA intermediária assinada pela raiz
openssl genrsa -out intermediate.key 2048
openssl req -new -key intermediate.key -subj "/CN=Alexa Test Intermediate CA" -out intermediate.csr
printf "%s\n" \
  "basicConstraints=critical,CA:TRUE,pathlen:0" \
  "keyUsage=critical,keyCertSign,cRLSign" \
  "subjectKeyIdentifier=hash" \
  "authorityKeyIdentifier=keyid,issuer" > intermediate.ext
openssl x509 -req -in intermediate.csr -CA root.pem -CAkey root.key -CAcreateserial \
  -days 7000 -sha256 -extfile intermediate.ext -out intermediate.pem

# Leaf com SAN correto (COM hífen)
openssl genrsa -out leaf.key 2048
openssl req -new -key leaf.key -subj "/CN=echo-api.amazon.com" -out leaf.csr
printf "%s\n" \
  "basicConstraints=critical,CA:FALSE" \
  "keyUsage=critical,digitalSignature" \
  "extendedKeyUsage=serverAuth" \
  "subjectAltName=DNS:echo-api.amazon.com" \
  "subjectKeyIdentifier=hash" \
  "authorityKeyIdentifier=keyid,issuer" > leaf.ext
openssl x509 -req -in leaf.csr -CA intermediate.pem -CAkey intermediate.key -CAcreateserial \
  -days 7000 -sha256 -extfile leaf.ext -out leaf.pem

# Leaf com SAN divergente (com pontos)
openssl genrsa -out wrong_leaf.key 2048
openssl req -new -key wrong_leaf.key -subj "/CN=echo.api.amazon.com" -out wrong_leaf.csr
printf "%s\n" \
  "basicConstraints=critical,CA:FALSE" \
  "keyUsage=critical,digitalSignature" \
  "extendedKeyUsage=serverAuth" \
  "subjectAltName=DNS:echo.api.amazon.com" \
  "subjectKeyIdentifier=hash" \
  "authorityKeyIdentifier=keyid,issuer" > wrong_leaf.ext
openssl x509 -req -in wrong_leaf.csr -CA intermediate.pem -CAkey intermediate.key -CAcreateserial \
  -days 7000 -sha256 -extfile wrong_leaf.ext -out wrong_leaf.pem

# Cadeias baixadas (leaf + intermediária, sem a raiz)
cat leaf.pem intermediate.pem > cert_chain.pem
cat wrong_leaf.pem intermediate.pem > cert_chain_wrong_san.pem

# Copiar para as fixtures versionadas
cp cert_chain.pem tests/Fixtures/Alexa/cert_chain.pem
cp cert_chain_wrong_san.pem tests/Fixtures/Alexa/cert_chain_wrong_san.pem
cp leaf.key tests/Fixtures/Alexa/private.pem
cp root.pem tests/Fixtures/Alexa/test-trust-store.pem

# Conferência
openssl verify -CAfile root.pem -untrusted intermediate.pem leaf.pem
openssl x509 -in leaf.pem -noout -ext subjectAltName
```

Para verificar a fixture sem rede:

```sh
openssl verify -CAfile tests/Fixtures/Alexa/test-trust-store.pem \
  -untrusted intermediate.pem leaf.pem
```
