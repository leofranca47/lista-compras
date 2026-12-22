# SPEC: reverb-realtime-lista-produtos

## Metadata
- Source: developer description via /plan
- Service: butterflyray (TallStackUI Starter Kit — Laravel 12 + Livewire 3 + PWA)
- Tier: standard
- Version: 1.0
- Architecture references: `AGENTS.md`, `docs/agents/architecture.md`, `docs/agents/domain_rules.md`

## Context

A lista de compras é implementada pelo componente Livewire `app/Livewire/List/Index.php` (upsert por nome de produto em caixa alta com merge de quantidade, `toggle` de `finish`, soft delete), com estado por usuário (`whereUserId` em toda query — `docs/agents/domain_rules.md`). Hoje **não existe nenhum canal em tempo real**: `BROADCAST_CONNECTION=log` (`.env.example:36`) apenas registra eventos no log; grep confirma ausência total de `broadcast`/`echo`/`reverb` no código PHP, e `composer.json`/`package.json` não incluem `laravel/reverb`, `laravel-echo` nem `pusher-js`. Consequentemente, duas telas/abas abertas da mesma lista ficam dessincronizadas até refresh manual — inclusive no PWA instalado (`public/serviceworker.js`, `config/laravelpwa.php`), que só adiciona cache offline.

Regras de arquitetura impostas pelas referências (nomeadas e citadas):
- `AGENTS.md` §2 + `docs/agents/architecture.md`: "All features are Livewire 3 components under `app/Livewire/`" — toda lógica de feature vive em componentes Livewire, não em camada HTTP JSON própria.
- `docs/agents/architecture.md` (layer table): `app/Livewire` é dono de todo comportamento de feature; `routes/` só faz mapping; `app/Models` é dono de `SoftDeletes`/fillable.
- `docs/agents/domain_rules.md`: items são estritamente por usuário (`whereUserId`, FK `items.user_id`); upsert por nome upper-cased com merge de quantidade; exclusão é soft com diálogos de confirmação; validação pt-BR.
- `AGENTS.md` §1: gate de CI = `pint --test` + `phpstan analyse` + `pest --parallel`; testes usam Pest + `RefreshDatabase` (`tests/Pest.php`).

Esta SPEC adiciona entrega em tempo real das mutações da lista entre telas/tabs do mesmo usuário (web e PWA), via Laravel Reverb self-hosted substituindo o broadcaster `log`, com recuperação de estado após reconexão e autorização de canal privado.

## AS IS — Estado atual

```mermaid
flowchart LR
  TabA["Aba A — Livewire List Index"] -->|"save() persiste upsert"| DB[("tabela items - SQLite")]
  DB --> Log["BROADCAST_CONNECTION=log<br/>evento apenas registrado em log"]
  TabB["Aba B — Livewire List Index"] -->|"colecao items em memoria"| Stale["lista dessincronizada"]
  TabA -.->|"nenhum push para outros clientes"| Stale
  PWA["PWA instalado - serviceworker.js"] -->|"apenas cache offline"| Stale
```

Legenda (PT-BR): Fluxo atual — a mutação persiste em `items` e o broadcaster `log` (verificado em `.env.example:36`) apenas registra o evento; nenhuma entrega em tempo real ocorre, então qualquer outra aba/tela (web ou PWA instalado) permanece com a coleção `$items` dessincronizada até refresh manual.

## TO BE — Estado proposto

```mermaid
flowchart LR
  TabA["Aba A — Livewire List Index"] -->|"save(), toggle(), delete()<br/>persistem em items"| DB[("tabela items - SQLite")]
  TabA -->|"emite evento de mutacao da lista"| NEW_Event["Evento de mutacao (novo)"]
  NEW_Event --> NEW_Reverb["Servidor Laravel Reverb<br/>BROADCAST_CONNECTION=reverb (novo)"]
  NEW_Reverb -->|"entrega via canal privado<br/>apos autorizacao"| NEW_EchoB["Cliente Echo — Aba B (novo)"]
  NEW_Reverb -->|"entrega via canal privado<br/>apos autorizacao"| NEW_EchoPWA["Cliente Echo — PWA instalado (novo)"]
  NEW_EchoB -->|"reconcilia colecao items"| DB
  NEW_EchoPWA -->|"reconcilia colecao items"| DB
  NEW_Reconn["Reconexao do WebSocket (novo)"] -->|"ressincroniza estado completo"| DB
```

Legenda (PT-BR): O novo servidor Reverb (RF-04) recebe o evento de mutação emitido pelo componente Livewire e o entrega — somente após autorização do canal privado (RF-03) — aos clientes Echo das outras telas/abas (RF-01, UI-01) e do PWA (RF-02), que reconciliam a coleção com a tabela `items`; após reconexão do socket, o cliente ressincroniza o estado completo (RF-04). Nenhum endpoint/da HTTP novo é criado — `Index` e `Trash` permanecem os donos do comportamento.

## Scope
- **In**: entrega em tempo real das mutações da lista (criar, editar/merge, toggle `finish`, excluir, limpar) entre telas/abas do mesmo usuário, em web e PWA instalado; troca do broadcaster `log` por Laravel Reverb self-hosted; recuperação de estado pós-reconexão; autorização de canal privado.
- **Out**: listas compartilhadas entre usuários distintos (items continuam estritamente por usuário); notificações push offline; mudanças nas regras de domínio existentes (upsert upper-case, merge, soft delete, validação pt-BR); novas telas ou endpoints CRUD; modo offline com fila de mutações pendentes.

## RIGID (Non-Negotiable)

### Functional Requirements

- RF-01 [Event-Driven]: Quando um usuário adicionar um produto à lista em um cliente, então qualquer outro cliente autenticado do mesmo usuário com a lista aberta (outra aba, tela ou PWA) deverá exibir o produto automaticamente, sem recarga manual da página.
  - AC: com duas abas autenticadas do mesmo usuário, submeter o formulário de novo produto na aba A faz o produto aparecer na coleção exibida da aba B sem nenhuma interação do usuário na aba B.

- RF-02 [Event-Driven]: Quando ocorrer qualquer outra mutação da lista (edição com merge de quantidade, alternância de `finish`, exclusão ou limpeza), então os demais clientes do mesmo usuário deverão refletir a mutação automaticamente, sem recarga manual.
  - AC: cada uma das ações `save` em modo edição, `toggle`, `delete`, `CLEAR::ALL` e `CLEAR::SELECTED` (`app/Livewire/List/Index.php`, `app/Livewire/List/Trash.php` — verificado) reflete em um segundo cliente aberto sem interação do usuário nesse cliente.

- RF-03 [Unwanted]: Se um usuário autenticado tentar subscrever eventos da lista pertencente a outro usuário, então a autorização do canal privado deverá recusar a subscrição e nenhum evento da lista deverá ser entregue a ele.
  - AC: uma requisição de autorização de canal para a lista do usuário A feita com a sessão do usuário B é recusada com código HTTP 403; requisição feita com a sessão do próprio usuário A é aceita.

- RF-04 [State-Driven]: Quando a conexão WebSocket de um cliente for restabelecida após queda (ex.: dispositivo saiu de sleep/background), então o cliente deverá ressincronizar o estado da lista com o persistido no servidor, sem intervenção do usuário.
  - AC: encerrando e restabelecendo a conexão WebSocket do cliente (simulado em teste) após mutações ocorridas em outro cliente durante a queda, a lista exibida passa a conter exatamente os itens persistidos na tabela `items` daquele usuário, sem recarga manual.

- RF-05 [State-Driven]: Quando um evento da lista for emitido, então o servidor de WebSocket deverá ser o Laravel Reverb self-hosted, substituindo o broadcaster `log` (`BROADCAST_CONNECTION=log`, verificado em `.env.example:36`) como valor de `BROADCAST_CONNECTION` (verificado em `.env.example:36`; valor `reverb` é novo — criado por esta feature).
  - AC: com a configuração aplicada, um evento da lista emitido pelo backend é entregue a clientes conectados via Reverb e não é mais registrado apenas no log como único efeito.

### UI Requirements

- UI-01 [Event-Driven]: Quando um evento de mutação da lista for entregue, então a atualização em tempo real deverá ser observável tanto na interface web (navegador/tabs) quanto no PWA instalado (display standalone, `config/laravelpwa.php` + `public/serviceworker.js` — verificado), sem recarga manual em nenhuma das duas superfícies.
  - AC: com o PWA instalado aberto e uma aba web do mesmo usuário, adicionar um produto na web exibe o produto no PWA automaticamente (e vice-versa), sem recarga manual em nenhuma das duas.

### Contracts

- CT-01 (canal, novo): Canal privado de broadcast escopado por dono da lista — candidata `private-list.{userId}` (novo — não existe no código atual; grep por `broadcast`/`channel` em `*.php` retornou zero ocorrências). Autorização: somente a sessão autenticada cujo id coincide com o dono dos items (`items.user_id`, `docs/agents/domain_rules.md`); qualquer outro usuário autenticado recebe recusa (403) — realiza RF-03.
- CT-02 (evento, novo): Evento de mutação da lista contendo, no mínimo, os campos necessários para o receptor reconciliar o item: `id`, `product`, `quantity`, `finish` e a ação ocorrida (criar/editar/toggle/excluir/limpar) — realiza RF-01 e RF-02.

### Non-Functional Requirements

- RNF-01: A introdução do broadcast em tempo real não deverá alterar as regras de domínio existentes — upsert por nome em caixa alta com merge de quantidade, `quantity >= 1`, soft delete e escopo `whereUserId` (`docs/agents/domain_rules.md`).
  - AC: os testes Pest existentes de `List\Index`/`List\Trash` (`tests/Feature/Livewire/`, `tests/Pest.php` com `RefreshDatabase`) continuam passando sem alteração de comportamento após a feature.
- RNF-02: O servidor WebSocket deverá ser self-hosted (Laravel Reverb na mesma infraestrutura do app), sem dependência de serviço push gerenciado de terceiros.
  - AC: a entrega dos eventos depende exclusivamente de processo/hostname próprio do app e das variáveis de ambiente do repositório — nenhuma credencial de push-as-a-service de terceiro é exigida.
- RNF-03: A emissão do evento em tempo real não deverá invalidar o gate de CI existente (`pint --test`, `phpstan analyse`, `pest --parallel` — `AGENTS.md` §1).
  - AC: `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse` e `./vendor/bin/pest --parallel` passam com o código novo incluído.

## FLEXIBLE (Implementation Suggestions)

- Pacotes: `laravel/reverb` (composer) e `laravel-echo` + `pusher-js` (npm) — ausentes hoje em `composer.json`/`package.json` (verificado).
- Trocar `.env.example` para `BROADCAST_CONNECTION=reverb` e adicionar variáveis `REVERB_*` (app id/key/secret/host/port) e os espelhamentos `VITE_REVERB_*` usados pelo Echo em `resources/js/bootstrap.js`.
- Publicar/configurar a autorização do canal `private-list.{userId}` onde o framework espera (closure de canal), reaproveitando o escopo por usuário; o endpoint de autenticação de canal é fornecido pelo próprio framework quando a conexão de broadcast deixa de ser `log`.
- Emitir o evento a partir dos métodos existentes de `App\Livewire\List\Index`/`Trash` (`save`, `toggle`, `delete`, `clearAll`, `clearSelected`) e, no receptor, reconciliar re-executando a consulta de `fillItensByUser` (mais simples e idempotente do que aplicar deltas por evento) — resolve também RF-04 com o mesmo mecanismo de ressincronização.
- Adicionar `php artisan reverb:start` ao script `composer dev` (concurrently) para o ambiente local.
- Testes: feature tests Pest para autorização de canal (CT-01/RF-03 via requisição de autenticação de canal com sessões de dois usuários) e para emissão do evento (CT-02, spy/fake de broadcast); a verificação ponta-a-ponta entre abas (RF-01/UI-01) pode exigir teste de browser — não há suite Dusk/Playwright no repo (verificado), considerar teste manual documentado ou adição futura, fora do gate CI.
- Manter a convenção "toda feature é componente Livewire" (`docs/agents/architecture.md`) — nenhuma camada nova de controladores HTTP JSON.

## Acceptance Criteria Summary

| ID | Criterion | Testable? |
|----|-----------|-----------|
| RF-01 | Produto adicionado na aba A aparece automaticamente na aba B, sem recarga manual | Sim (browser/2 clientes) |
| RF-02 | Editar/toggle/delete/clear refletem automaticamente no outro cliente | Sim (browser/2 clientes) |
| RF-03 | Subscrição de canal de lista alheia recusada com 403; nenhum evento entregue | Sim (Pest HTTP) |
| RF-04 | Após reconexção do socket, lista exibida == estado persistido, sem intervenção | Sim (Pest + scripted) |
| RF-05 | Reverb self-hosted é o servidor WS; broadcaster `log` substituído | Sim (config/ENV) |
| UI-01 | Tempo real funciona em web e no PWA instalado (standalone) | Sim (browser PWA) |
| CT-01 | Contrato do canal privado por dono + autorização | Sim (Pest HTTP) |
| CT-02 | Contrato de payload do evento de mutação | Sim (assert de payload) |
| RNF-01 | Regras de domínio existentes inalteradas | Sim (suite Pest vigente) |
| RNF-02 | Sem push-as-a-service de terceiro | Sim (audit de dependências) |
| RNF-03 | Gate CI (`pint`+`phpstan`+`pest`) passa | Sim (comando CI) |

## Distribution by Repo

Mono-repo único (`butterflyray`) — seção não aplicável.