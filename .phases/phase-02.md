## Phase 2: Emissão do evento e cliente Echo

Antes de implementar, leia:
1. `.spec/features/reverb-realtime-lista-produtos/SPEC.md` — requisitos RIGID que esta fase cobre
2. `.spec/features/reverb-realtime-lista-produtos/PLAN.md` — decomposição completa, dependências e riscos

- [ ] T04 — Emitir o evento nas mutações de `Index` e `Trash`
      Arquivos: `app/Livewire/List/Index.php`, `app/Livewire/List/Trash.php`
      Mudança: emitir `ListItemMutated` após persistir `save` (criar/editar/merge), `toggle`, `delete` em `Index` e `clearAll`/`clearSelected` em `Trash`, sem alterar upsert upper-case, merge, soft delete, `whereUserId`, validação pt-BR
      Cobre: RF-01, RF-02
      Acceptance criteria: cada mutação persistida emite exatamente um evento com a ação correspondente; nenhuma regra de domínio alterada (suite `List\Index`/`List\Trash` passa inalterada)
      Testes: `tests/Feature/Livewire/List/` — regressão suite existente + emissão na fase 4
- [ ] T05 — Instalar e inicializar Echo no frontend
      Arquivos: `package.json`, `resources/js/bootstrap.js`
      Mudança: `npm install laravel-echo pusher-js`; em `bootstrap.js` configurar `Echo` com `broadcaster: 'reverb'` e `import.meta.env.VITE_REVERB_*`, mantendo o axios existente
      Cobre: RF-01, UI-01, RF-04 (transporte)
      Acceptance criteria: `window.Echo` configurado com broadcaster reverb lendo `VITE_REVERB_*`; `npm run build` passa
      Testes: `npm run build` — build sem erro

