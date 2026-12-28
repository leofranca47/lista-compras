# Execução de planos com ralph.sh (convenção deste projeto)

## Onde o ralph vive

O ralph **não** está no repo — ele é global, em:

```
~/.config/opencode/scripts/ralph.sh
```

(é `scripts`, plural; ao lado dele ficam `ralph-watch.sh` — o painel — e `test-ralph.sh`.)

Nunca use `./ralph.sh` neste projeto: não existe cópia local.

## Como executar um plano deste projeto

**Sempre** executar com engine `opencode`, com a dashboard ao vivo e com seleção de modelo:

```
~/.config/opencode/scripts/ralph.sh --engine opencode --dashboard --model select <caminho>/PHASES.md
```

- `--engine opencode` — cada fase/ciclo roda via `opencode run ... --auto` em sessão nova.
- `--dashboard` — painel do `ralph-watch.sh` embutido no terminal; logs em `.phases/logs/ralph.log`; estado sempre publicado em `.phases/state/` (já coberto pelo `/.phases/` do `.gitignore`).
- `--model select` — picker interativo no início do run: lista os modelos de `opencode models` numerados e pede a escolha (requer terminal interativo/TTY).

## Regra para qualquer agente

Ao entregar o handoff de execução de um plano (pipeline `/plan` ou equivalente), **retornar sempre o comando completo já montado** com `--engine opencode --dashboard --model select` e o caminho do `PHASES.md` da feature — nunca `./ralph.sh` e nunca só o caminho do arquivo.

### Comando completo atual (feature `skill-alexa-lista-compras`)

```
~/.config/opencode/scripts/ralph.sh --engine opencode --dashboard --model select .spec/features/skill-alexa-lista-compras/PHASES.md
```

### Padrão genérico

```
~/.config/opencode/scripts/ralph.sh --engine opencode --dashboard --model select .spec/features/<slug>/PHASES.md
```

## Seleção de modelo

| Forma | Efeito |
|---|---|
| `--model select` | Picker interativo: lista os modelos de `opencode models` numerados e pede a escolha (default deste projeto; requer TTY) |
| `--model <nome>` | Fixa o modelo de implementação explicitamente (ex.: `--model vercel/zai/glm-5.3`) |
| `--verify-model <nome>` | Modelo do verificador independente (gate 3); no engine opencode não há default barato — só aplica se pedido |
| `RALPH_MODEL` / `RALPH_VERIFY_MODEL` | Env vars; `--model`/`--verify-model` têm prioridade |

Sem `--model` e sem `RALPH_MODEL`, o run usa o modelo default do opencode.

## Variações úteis

- `--from N` / `--to N` — começar na fase N ou parar depois da fase N.
- `--keep-going` — continuar após uma fase falhar.
- `--max-cycles N` — ciclos de correção por fase (default 3).
- Acompanhar de outro terminal: `~/.config/opencode/scripts/ralph-watch.sh .`