# Especificação — Skill Alexa para o Lista de Compras (lista.lgfsoft.com.br)

## Objetivo
Permitir que cada usuário do aplicativo adicione e consulte itens da própria lista de compras por voz, usando qualquer dispositivo Alexa vinculado à sua conta Amazon, sem compartilhar senha com a Amazon.

## Arquitetura recomendada

```text
Echo / app Alexa
      │  (voz -> intent + slots)
      ▼
Amazon Alexa (skill customizada pt-BR)
      │  POST JSON + access_token do usuário
      ▼
https://lista.lgfsoft.com.br/api/alexa   (endpoint HTTPS no Laravel)
      │
      ▼
Serviço de domínio existente (listas/itens) -> banco de dados
```

Não é necessário Lambda/AWS: a skill pode apontar direto para um endpoint HTTPS do próprio Laravel, desde que o certificado seja válido e as requisições da Amazon sejam verificadas (assinatura, timestamp e applicationId da skill).

## Vínculo de contas (account linking) — multiusuário

Sim, cada usuário vincula a própria conta. O fluxo é OAuth 2.0 Authorization Code Grant:

1. Usuário ativa a skill no app Alexa e toca em "Vincular conta".
2. O app Alexa abre a página de login do Lista de Compras (webview).
3. Usuário faz login com e-mail/senha do aplicativo e autoriza o escopo (ex.: `lista:write lista:read`).
4. O Laravel redireciona de volta para a Amazon com um `code` temporário.
5. A Amazon troca o code por `access_token` + `refresh_token` no endpoint de token.
6. A cada comando de voz, a Amazon envia o access_token junto; o Laravel identifica o usuário pelo token e grava na lista dele.

Implementação no Laravel: **Laravel Passport** como servidor OAuth2 (não Sanctum, que não implementa o fluxo authorization code completo para terceiros).

- Instalar/configurar Passport; guard `api` com driver `passport`.
- Criar um client confidencial para a skill, com as redirect URIs que o console da Amazon mostrar (são 3 URLs `https://pitangui.amazon.com/...`, `https://layla.amazon.com/...` etc. — copiar exatamente do console).
- Authorization URI: `https://lista.lgfsoft.com.br/oauth/authorize`
- Access Token URI: `https://lista.lgfsoft.com.br/oauth/token`
- Escopos: `lista:read`, `lista:write`. Tela de consentimento em português, com a marca do aplicativo.
- Tokens com expiração curta (ex.: access 1h) e refresh longo; a Amazon renova sozinha.
- Página no perfil do usuário: "Dispositivos conectados / Alexa" com botão de revogar o token.

## Endpoint da skill no Laravel

Rota: `POST /api/alexa` (sem CSRF, fora do Livewire; Livewire continua só na interface web).

Responsabilidades:
1. Verificar que a requisição veio da Amazon: assinatura (`Signature` + `SignatureCertChainUrl`), timestamp recente e `applicationId` igual ao da skill. Rejeitar qualquer divergência.
2. Extrair `context.System.user.accessToken`; se ausente, responder com card de vínculo de conta ("vincule sua conta no app Alexa para usar").
3. Resolver o usuário pelo token (Passport) e verificar escopo.
4. Tratar os tipos de requisição:
   - `LaunchRequest`: saudação + o que dá para fazer.
   - `IntentRequest`: despachar por intent (abaixo).
   - `SessionEndedRequest`: encerrar sem erro.
5. Responder no JSON da Alexa (`outputSpeech` em pt-BR, `shouldEndSession` conforme o caso).

## Modelo de interação (pt-BR)

Nome de invocação: escolher algo único e fácil de dizer, ex.: "minha lista de compras" ou o nome do produto. Evitar termos genéricos que a Alexa já usa para a lista nativa dela ("lista de compras" sozinho tende a cair na lista da Amazon).

Intents do MVP:
- `AdicionarItemIntent`: "adiciona {item}", "coloca {quantidade} {item} na lista", "adiciona {item} na lista de compras".
  - Slots: `item` (texto livre — slot customizado ou AMAZON.SearchQuery), `quantidade` (AMAZON.NUMBER, opcional), `unidade` (customizado: kg, pacote, caixa, litro, dúzia... opcional).
  - Confirmação falada: "Adicionei 2 pacotes de arroz à sua lista."
  - Se o item já existir na lista ativa: somar quantidade ou perguntar, conforme regra do app; no MVP, somar e avisar.
- `ListarItensIntent`: "o que tem na minha lista", "lê minha lista" — ler até ~10 itens e resumir o restante.
- `RemoverItemIntent`: "remove {item} da lista", "tira o {item}".
- `MarcarCompradoIntent` (se o app tiver esse estado): "marca {item} como comprado".
- Intents obrigatórias da Amazon: Help, Stop, Cancel, Fallback.

Regras de negócio:
- Item adicionado por voz entra na lista ativa/padrão do usuário (definir: última lista aberta ou lista marcada como padrão; se houver várias, MVP usa a padrão e a resposta fala o nome da lista).
- Normalizar texto do item (minúsculas, trim) para deduplicar; guardar o texto original para exibição.
- Registrar origem do item (`source = alexa`) para métricas e suporte.

## Console da Amazon (Alexa Developer Console)

1. Criar conta de desenvolvedor Amazon (gratuita).
2. Criar skill customizada, idioma Português (Brasil), modelo de interação com as intents acima.
3. Endpoint: HTTPS, URL do Laravel, certificado válido (Let's Encrypt serve).
4. Account Linking: Authorization Code Grant, URIs e client_id/secret do Passport, escopos.
5. Testar no simulador do console e em um Echo real com a conta de desenvolvedor.
6. Para outros usuários usarem: ou publicar a skill (certificação da Amazon: política de privacidade e termos públicos, testes de conta de demonstração, descrição da skill) ou convidar testadores beta pelo console (limite de contas, sem certificação completa).

## Segurança e conformidade

- Nunca pedir senha por voz; login só na página web do aplicativo.
- Política de privacidade e termos de uso em URLs públicas (exigidos na certificação).
- Revogação: usuário pode desvincular no app Alexa ou revogar o token no perfil do Lista de Compras.
- Logs sem token completo; mascarar access_token.
- Rate limit no endpoint `/api/alexa`.

## Fases sugeridas

- **Fatia 1 (MVP pessoal):** Passport + client da skill + endpoint com Adicionar/Listar + account linking + teste no próprio Echo.
- **Fatia 2:** Remover/Marcar comprado, quantidades/unidades, escolha de lista, página de dispositivos conectados com revogação.
- **Fatia 3:** Beta com outros usuários, depois certificação e publicação na loja de skills.

## Alternativa simples (sem skill própria) — não recomendada como produto
Usar rotinas/IFTTT/webhooks ou a lista nativa da Alexa com sincronização indireta não dá controle multiusuário nem grava direto no banco do aplicativo. Para o objetivo (cada usuário na própria lista), a skill customizada com account linking é o caminho correto.