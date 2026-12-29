# Confirmed normalized input (router checkpoint approved)

- Summary: Alexa: respostas curtas (launch/help/stop/erro), confirmação falada por ação com encerramento de sessão, e múltiplos itens por comando (split por vírgula e " e ") com confirmação numa frase só — tudo no backend.
- Slug: alexa-respostas-multi-itens
- Tier: standard (9 ACs, single-repo, mudanças em Speech/IntentHandlers/controller, sem superfície de API nova)

## Confirmed acceptance criteria (source of truth for SPEC)

1. `LaunchRequest` responde "Despensa certa. O que quer adicionar?" com reprompt "Pode falar o item." — sem explicação de funcionamento.
2. `AMAZON.HelpIntent` responde a explicação de 1 frase com exemplos ("Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado."); Stop/Cancel respondem "Até logo." com `shouldEndSession: true`; erro inesperado responde "Não consegui agora. Tenta de novo." sem stack/detalhe técnico.
3. Adicionar confirma com o nome do item ("Adicionei {quantidade} {item} à lista."; sem quantidade → omite o número); item já existente não duplica: quantidade igual → "X já estava na lista.", diferente → atualiza e diz "Atualizei X para {quantidade}."
4. Remover confirma "Removi X da lista." / inexistente "X não estava na lista."; Marcar comprado confirma "Marquei X como comprado." / inexistente idem.
5. Listar lê pendentes de forma curta; lista vazia: "Sua lista está vazia."
6. Após adicionar/remover/marcar, `shouldEndSession: true` — sem perguntar se quer adicionar mais.
7. Múltiplos itens: split por vírgula e " e " sem quebrar nomes compostos ("pão de queijo" = 1 item); extrator quantidade/unidade aplicado por parte; duplicados no mesmo comando ignorados; confirmação numa frase (2 itens "X e Y", 3+ "X, Y e Z", existentes avisados).
8. Remover/Marcar com vários itens confirmam cada um, inexistente é avisado.
9. Testes automatizados cobrem: launch curto, adicionar 1, adicionar 3 com quantidades (1, 1, 20), "pão de queijo" sem quebra, repetido não duplica, remover/marcar vários, sessão encerra.

## Out of scope (declarado)

Modelo de interação JSON, invocation name, OAuth/Passport, verificação de assinatura, textos de ajuda do app web.

## Router-noted discrepancies (specifier/clarifier must address)

- (a) **Invocation name**: descrição diz "despensa certa"; repo tem "minha lista l. g. f." (resources/skill/interaction-model.json, guardado por InteractionModelTest). Modelo fora de escopo — mas Speech.php cita a invocação em welcome/help/fallback/linkAccount. Os textos novos da descrição ("Despensa certa.") substituem os atuais nos pontos especificados; fallback/linkAccount/outros sem literal definido — decidir: todos citam "Despensa certa" ou só os especificados? (InteractionModelTest não deve quebrar: ele guarda o invocationName do JSON, que não muda.)
- (b) **Merge semântico muda**: AC-3 introduce "quantidade igual → 'X já estava na lista.', diferente → atualizar e 'Atualizei X para {quantidade}'" — hoje UpsertItem sempre SOMA quantidade (merge). A regra nova diverge do comportamento web (que continua somando?) — decidir se vale só para voz, e como UpsertItem compartilhado lida com isso (operação "set" vs "merge").
- (c) **Split de itens**: heurística " e " vs nomes compostos com "e" interno (ex.: "queijo e tomate" como um item? "pão de queijo" não tem " e " com espaços, ok) — definir regra precisa (vírgula sempre separa; " e " separa exceto quando parte de nome composto? heurística: separar por vírgula primeiro; " e " só no último segmento? "pão, batata e ovos" padrão pt-BR de enumeração).
- (d) **Confirmação multi-item**: formato exato para mistura de adicionados + existentes + inexistentes (remover/marcar); e se TODOS já existiam (só "X e Y já estavam na lista."?).
- (e) **Item existente com quantidade DIFERENTE**: "atualizar" = substituir quantidade (set), não somar — verificar interação com AC do extrator (quantidade default 1: falar "leite" quando existe com quantidade 5 → atualiza para 1? ou "sem quantidade falada" não atualiza?).
- (f) Speech.php atual: welcome/help/fallback/linkAccount citam "minha lista l. g. f."; itemAdded/itemMerged pluralizam unidade — o itemMerged novo ("já estava"/"atualizei") substitui o merge-speech atual.
- (g) IntentHandlers atuais: AdicionarItem (handler single-slot com extrator), RemoverItem, MarcarComprado (guards missing slot/not found/already purchased). Multi-item os estende ou adiciona camada de split antes do handler.