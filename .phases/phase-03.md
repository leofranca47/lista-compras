## Phase 3: Integração cliente (subscrição + reconciliação + resync)

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T06 — Subscrever o canal e reconciliar/resync no cliente
      Arquivos: `resources/views/livewire/list/index.blade.php` (ou `resources/js/app.js`)
      Mudança: subscrever `window.Echo.private('list.'+userId)`; ao receber `ListItemMutated`, reconciliar re-executando a consulta por usuário via servidor Livewire (idempotente, sem deltas); no listener de reconexão do socket, ressincronizar o estado completo; nenhum endpoint HTTP novo
      Cobre: RF-01, RF-02, RF-04, UI-01
      Acceptance criteria: mutação em um cliente reflete no outro sem recarga manual (web e PWA); após queda/retomada do socket a lista exibida == estado persistido em `items`
      Testes: `npm run build` + teste manual documentado entre duas abas e PWA instalado (fora do gate CI)

