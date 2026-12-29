# Alexa: respostas curtas, confirmação e vários itens — descrição original

Contexto: skill "Lista de Compras LGF" (invocation name "despensa certa"), endpoint `POST /api/alexa` no Laravel. O modelo de interação NÃO muda nesta tarefa — o slot `item` continua `AMAZON.SearchQuery` recebendo o texto livre inteiro. Todas as mudanças são no backend (controller/serviço que monta as respostas da Alexa).

## 1. Respostas curtas (sem explicação de funcionamento)

- `LaunchRequest`: responder apenas "Despensa certa. O que quer adicionar?" com reprompt curto "Pode falar o item." Nada de explicar como a skill funciona.
- `AMAZON.HelpIntent`: aí sim, explicação breve de 1 frase com exemplos: "Você pode dizer: adicione leite, ou adicione pão, batata e ovos. Também posso listar, remover e marcar como comprado."
- `AMAZON.StopIntent` / `AMAZON.CancelIntent`: "Até logo." e encerrar a sessão (`shouldEndSession: true`).
- Erro inesperado: "Não consegui agora. Tenta de novo." (sem stack, sem detalhe técnico).

## 2. Confirmação falada após cada ação

Toda ação concluída confirma em voz o que foi feito, com o nome do item:

- Adicionar 1 item: "Adicionei {quantidade} {item} à lista." (sem quantidade falada, omitir o número: "Adicionei leite à lista.")
- Item já existente na lista: "Leite já estava na lista." (não duplicar; se a quantidade falada for diferente, atualizar e dizer "Atualizei leite para {quantidade}.")
- Remover: "Removi {item} da lista." Se não existir: "{Item} não estava na lista."
- Marcar comprado: "Marquei {item} como comprado." Se não existir, idem acima.
- Listar: ler os itens pendentes de forma curta; lista vazia: "Sua lista está vazia."
- Após adicionar/remover/marcar, encerrar a sessão (`shouldEndSession: true`), sem perguntar "quer adicionar mais alguma coisa?" — o uso é rápido, na cozinha.

## 3. Vários itens num comando só

Exemplo: "adicione 1 pão, 1 batata, 20 ovos" — o slot `item` chega como o texto inteiro "1 pão, 1 batata, 20 ovos". O backend deve:

1. Separar o texto em partes por vírgula e pela conjunção " e " (ex.: "pão, batata e ovos" → 3 itens). Cuidado para não quebrar nomes compostos legítimos sem vírgula ("pão de queijo" continua um item só).
2. Para cada parte, aplicar o extrator de quantidade/unidade já existente (números 1–100 por extenso e algarismo, gênero "duas dúzias", unidades como pacote/caixa/litro/quilo/dúzia).
3. Salvar todos os itens do usuário autenticado (token OAuth), ignorando partes vazias e duplicados dentro do mesmo comando.
4. Confirmar todos numa frase só:
   - 2 itens: "Adicionei pão e batata à lista."
   - 3+: "Adicionei pão, batata e 20 ovos à lista."
   - Se algum já existia: "Adicionei pão e ovos. Batata já estava na lista."
5. O mesmo vale para remover e marcar comprado com vários itens ("remova pão e leite"), com confirmação equivalente.

## 4. Testes

- Launch responde curto, sem explicação.
- "adicione leite" → salva e confirma "Adicionei leite à lista."
- "adicione 1 pão, 1 batata, 20 ovos" → salva 3 itens com quantidades 1, 1 e 20, confirma os três numa frase.
- "adicione pão de queijo" → 1 item só, sem quebra indevida.
- Item repetido não duplica e a resposta avisa.
- Remover/marcar vários itens confirma cada um; inexistente é avisado.
- Sessão encerra após a ação (`shouldEndSession: true`).

## Fora de escopo

- Não alterar o modelo de interação JSON nem o invocation name.
- Não mexer em OAuth/Passport nem na verificação de assinatura.
- Textos de ajuda dentro do app web ficam para outra tarefa.