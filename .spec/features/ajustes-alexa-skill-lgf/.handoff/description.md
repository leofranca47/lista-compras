# Ajustes Alexa Lista de Compras LGF — descrição original

Ajustar a integração Alexa já criada neste projeto (Laravel + Livewire, lista.lgfsoft.com.br) com estes dados reais da skill já criada no console da Amazon:

- Skill ID: `amzn1.ask.skill.124189c4-25fa-4dce-86c4-fd4af587b86b`
- Nome da skill: Lista de Compras LGF
- Nome de invocação: `minha lista l. g. f.` (troque qualquer referência anterior a "minha lista de compras" em textos de ajuda/respostas da skill)
- Endpoint já configurado no console: `POST https://lista.lgfsoft.com.br/api/alexa`
- Idioma: pt-BR

Mudança importante no modelo de interação: a Amazon não aceita slot de texto livre junto com outros slots na mesma frase. Portanto a intent `AdicionarItemIntent` tem SOMENTE o slot `item` (AMAZON.SearchQuery). Não existem slots `quantidade` nem `unidade`. Quando o usuário falar "adiciona 2 pacotes de arroz", o slot item chega como "2 pacotes de arroz" e o backend deve extrair quantidade e unidade do texto (número por extenso ou dígito, unidade opcional como quilo/kg, pacote, caixa, litro, dúzia, garrafa, lata, saco, bandeja, unidade), gravando produto, quantidade e unidade separados. Se não houver quantidade, assume 1.

Intents que o endpoint deve tratar: AdicionarItemIntent (slot item), ListarItensIntent, RemoverItemIntent (slot item), MarcarCompradoIntent (slot item), além de LaunchRequest, AMAZON.HelpIntent, AMAZON.StopIntent, AMAZON.CancelIntent, AMAZON.FallbackIntent e SessionEndedRequest.

Requisitos:
1. Validar em toda requisição: assinatura da Amazon (headers Signature e SignatureCertChainUrl), timestamp recente e applicationId igual ao Skill ID acima (lido de `ALEXA_SKILL_ID` no .env, nunca hardcoded). Rejeitar divergência.
2. Account linking OAuth 2.0 Authorization Code Grant com Laravel Passport: escopos `lista:read` e `lista:write`, tela de consentimento em português com a marca do aplicativo, access token curto e refresh token longo.
3. Sem accessToken na requisição, responder pedindo o vínculo de conta (card LinkAccount). Com token, resolver o usuário, verificar escopo e operar somente nas listas dele.
4. Registrar origem `source = alexa` nos itens criados por voz.
5. Testes automatizados do endpoint: requisição válida adiciona item, sem token pede vínculo, applicationId errado é rejeitado, extração de quantidade/unidade do texto.

Não coloque nenhum segredo no código nem no repositório. Ao final, me mostre apenas: arquivos criados/alterados, variáveis novas do .env (sem valores secretos) e os comandos que devo rodar no servidor.

## Depois do deploy: gerar client_id e secret no servidor

1. Suba o código e rode as migrations do Passport no servidor: `php artisan migrate`, `php artisan passport:keys` (só na primeira vez; guarde as chaves fora do repositório).
2. No console da Amazon, abra a skill → Tools → Account linking, ative, escolha Authorization Code Grant e copie as redirect URLs que a Amazon mostra (são 3).
3. No servidor, crie o client OAuth da skill com essas redirect URLs (comando depende da versão do Passport do projeto; em geral `php artisan passport:client` — client confidencial, nome "Alexa Lista de Compras LGF", redirect URIs = as 3 URLs da Amazon). O comando imprime client_id e client_secret uma única vez; secret só no .env, nunca no chat/repositório.
4. No console da Amazon → Account linking: Authorization URI `https://lista.lgfsoft.com.br/oauth/authorize`, Access Token URI `https://lista.lgfsoft.com.br/oauth/token`, Client ID/Secret do passo 3, Authentication scheme HTTP Basic, escopos `lista:read` e `lista:write`. Salve.
5. Teste: no app Alexa, ative a skill "Lista de Compras LGF", vincule a conta fazendo login no aplicativo, e fale: "Alexa, abre minha lista ele-ge-efe e adiciona 2 pacotes de arroz". Confira se o item caiu na lista no site.