# Configuração da Skill Alexa — "minha lista l. g. f."

Procedimento de implantação da skill customizada pt-BR do **Lista de Compras**
(Laravel 12 + Laravel Passport). Cobre o contrato CT-02 (superfície OAuth2 e
redirect URIs copiadas do console Amazon) e o CT-03 (modelo de interação).

## 1. Pré-requisitos

- Endpoint público HTTPS com certificado válido: `https://lista.lgfsoft.com.br/api/alexa`
  (RNF-05).
- Chaves do Passport geradas (`storage/oauth-private.key` e `storage/oauth-public.key`):
  ```sh
  php artisan passport:keys
  ```
- Migrations aplicadas (incluindo as tabelas OAuth do Passport):
  ```sh
  php artisan migrate
  ```
- Skill criada no [Alexa Developer Console](https://developer.amazon.com/alexa/console/ask)
  com idioma **Português (Brasil)** e invocação **"minha lista l. g. f."**.

## 2. Copiar as redirect URIs do Alexa Developer Console

No console da skill, abra **Build → Account Linking** e selecione
**OAuth 2.0 / Authorization Code Grant**. O console exibe as redirect URIs da
Amazon (normalmente uma para cada domínio: `pitangui.amazon.com`,
`layla.amazon.com` e `amazon.com`). Passo obrigatório: **copiar do console** e
colar exatamente as três URLs exibidas para o seu ambiente — elas não são fixas
no repositório.

Preencha o `.env` local/produção (nunca commite o `.env`):

```dotenv
ALEXA_SKILL_ID=<id-da-skill>
ALEXA_SKILL_CLIENT_NAME="Alexa Lista de Compras LGF"
ALEXA_SKILL_CLIENT_ID=<client_id-gerado-pelo-passport>
ALEXA_SKILL_CLIENT_SECRET=<client_secret-gerado-pelo-passport>
ALEXA_SKILL_REDIRECT_URI_PITANGUI=https://pitangui.amazon.com/...
ALEXA_SKILL_REDIRECT_URI_LAYLA=https://layla.amazon.com/...
ALEXA_SKILL_REDIRECT_URI_NA=https://amazon.com/...
```

> **Segurança:** `ALEXA_SKILL_CLIENT_SECRET` e `ALEXA_SKILL_ID` vivem
> apenas em variáveis de ambiente. O `client_secret` nunca é versionado no
> repositório (CT-02). O `.env.example` lista apenas as chaves vazias.

## 3. Registrar o client confidencial da skill no Passport

Crie um client de Authorization Code Grant com as redirect URIs copiadas do
console (separadas por vírgula):

```sh
php artisan passport:client \
  --name="Alexa Lista de Compras LGF" \
  --redirect_uri="<URI_PITANGUI>,<URI_LAYLA>,<URI_NA>"
```

O comando imprime o **Client ID** e o **Client Secret**. Coloque esses valores
em `ALEXA_SKILL_CLIENT_ID` e `ALEXA_SKILL_CLIENT_SECRET` no `.env`. O Passport
armazena o secret com hash; o valor em texto puro só aparece nessa saída.

Escopos registrados em `AppServiceProvider::boot()` via `Passport::tokensCan()`:

| Escopo | Descrição exibida ao usuário |
|---|---|
| `lista:read` | Ler sua lista de compras |
| `lista:write` | Adicionar, remover e marcar itens da sua lista |

Access token expira em 60 minutos; refresh token tem vida longa (10 anos) e é
renovado automaticamente pela Amazon até a revogação pelo usuário.

## 4. Configurar a skill no Alexa Developer Console

1. **Modelo de interação:** importe/cole o JSON de
   `resources/skill/interaction-model.json` (invocação
   **"minha lista l. g. f."**; slot único `item` do tipo `AMAZON.SearchQuery`
   em `AdicionarItemIntent`; intents `AdicionarItemIntent`,
   `ListarItensIntent`, `RemoverItemIntent`, `MarcarCompradoIntent`,
   `AMAZON.HelpIntent`, `AMAZON.StopIntent`, `AMAZON.CancelIntent`,
   `AMAZON.FallbackIntent`).
2. **Endpoint:** escolha **HTTPS** e informe
   `https://lista.lgfsoft.com.br/api/alexa`.
   Certifique-se de que o certificado TLS do domínio está válido (RNF-05).
3. **Account Linking:** escolha **OAuth 2.0 / Authorization Code Grant** e
   preencha:
   - Authorization URI: `https://lista.lgfsoft.com.br/oauth/authorize`
   - Access Token URI: `https://lista.lgfsoft.com.br/oauth/token`
   - Client ID: valor de `ALEXA_SKILL_CLIENT_ID`
   - Client Secret: valor de `ALEXA_SKILL_CLIENT_SECRET`
   - Client Authentication Scheme: **HTTP Basic** (ou credenciais no corpo;
     o endpoint `/oauth/token` aceita ambos)
   - Scopes: `lista:read lista:write` (separados por espaço)
   - Redirect URIs: as três URLs **copiadas do console** e registradas no
     client Passport do passo 3.
4. Salve e construa o modelo (**Build → Build model**).

## 5. Runbook pós-deploy (ordem obrigatória)

Executar os 6 passos numerados abaixo a cada deploy da integração Alexa:

1. **Migrations e chaves do Passport no servidor:** rode `php artisan migrate`
   e, se as chaves ainda não existirem, `php artisan passport:keys`.
2. **Upload do modelo de interação regenerado:** importe
   `resources/skill/interaction-model.json` (invocação
   **"minha lista l. g. f."** e slot único `item`) no Alexa Developer Console
   e conclua o **Build model**. Passo manual obrigatório — sem ele a skill em
   produção mantém os slots antigos.
3. **Client OAuth com as 3 redirect URIs:** crie/confirme o client
   confidencial de Authorization Code Grant com nome
   **"Alexa Lista de Compras LGF"** e as três redirect URIs copiadas do
   console (`php artisan passport:client --name="Alexa Lista de Compras LGF"
   --redirect_uri="<URI_PITANGUI>,<URI_LAYLA>,<URI_NA>"`); configure
   `ALEXA_SKILL_CLIENT_ID` e `ALEXA_SKILL_CLIENT_SECRET`.
4. **Account linking no console:** configure Authorization URI
   `https://lista.lgfsoft.com.br/oauth/authorize` e Access Token URI
   `https://lista.lgfsoft.com.br/oauth/token`, autenticação **HTTP Basic** e
   escopos `lista:read` e `lista:write`.
5. **Atualizar o `.env` do servidor antes de habilitar o deploy:** defina
   `ALEXA_SKILL_ID=<id-da-skill>` (e
   `ALEXA_SKILL_CLIENT_NAME="Alexa Lista de Compras LGF"`) no `.env` de
   produção **antes** de habilitar o deploy da nova versão. Sem esse valor
   toda requisição Alexa é rejeitada pela verificação de `applicationId`.
6. **Teste de fala final:** no Echo real, diga
   "abre minha lista l. g. f. e adiciona 2 pacotes de arroz" e confirme a
   saudação e a adição do item. Se o reconhecimento da invocação falhar,
   teste soletrando "minha lista ele-ge-efe" — instrução válida apenas como
   teste por voz.

## 6. Validação

- No simulador do console, clique em **Link Account**: deve abrir a tela de
  consentimento em pt-BR (`/oauth/authorize`), identificando a skill (client
  "Alexa Lista de Compras LGF") e os dois escopos; ao autorizar, a conta fica
  vinculada.
- Em seguida execute o roteiro manual de `docs/skill/alexa-e2e-checklist.md`
  no Echo real (gate da Fase A).

## Observações operacionais

- `POST /api/alexa` rejeita (HTTP 400, sem envelope Alexa) requisições com
  assinatura inválida, timestamp fora de 150 s ou `applicationId` divergente.
- Sem `accessToken`, a skill responde com `LinkAccount` card.
- Token inválido/expirado → HTTP 401; escopo insuficiente → HTTP 403.
- Logs de aplicação devem mascarar o `access_token` (RNF-04).
