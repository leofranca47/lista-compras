# Confirmed normalized input (router checkpoint approved)

- Summary: Skill Alexa pt-BR para adicionar, consultar, remover e marcar itens da lista de compras por voz, com account linking OAuth2 (Passport) multiusuário e endpoint `POST /api/alexa` no Laravel.
- Slug: skill-alexa-lista-compras
- Tier: complete (11+ RFs, domain-heavy, single-repo)

## Confirmed acceptance criteria (source of truth for SPEC)

1. Usuário vincula a conta Alexa à própria conta do app via OAuth2 Authorization Code Grant (Passport, escopos `lista:read` `lista:write`), sem compartilhar senha com a Amazon.
2. `POST /api/alexa` rejeita requisição com assinatura/timestamp inválidos ou `applicationId` divergente; sem `accessToken` responde com card de vínculo de conta.
3. `AdicionarItemIntent` grava o item (com quantidade/unidade opcionais) na lista do usuário do token, com confirmação falada em pt-BR; item existente soma quantidade e avisa.
4. `ListarItensIntent` lê até ~10 itens e resume o restante.
5. `RemoverItemIntent` e `MarcarCompradoIntent` alteram o item correspondente com confirmação falada.
6. `LaunchRequest` saúda; `SessionEndedRequest` encerra sem erro; Help/Stop/Cancel/Fallback respondem adequadamente.
7. Item criado por voz registra origem (`source = alexa`), texto normalizado para deduplicação e texto original preservado.
8. Perfil tem página "Dispositivos conectados / Alexa" com revogação de token; access token expira em ~1h com refresh longo.
9. `/api/alexa` tem rate limit; logs mascaram `access_token`.

## Router-noted discrepancy (clarifier must address)

Descrição fala em "lista ativa/padrão do usuário", mas o domínio atual NÃO tem entidade Lista — itens são planos por usuário (`items.user_id`, sem `list_id`). O MVP presumivelmente opera sobre a coleção única de itens do usuário. Notar também: o domínio atual normaliza produto com `mb_strtoupper` (não minúsculas como a descrição sugere), e a deduplicação/merge de quantidade já existe em `List/Index::save()`.