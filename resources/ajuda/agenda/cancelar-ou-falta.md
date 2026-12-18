Carregar no ícone à esquerda da marcação e escolher «Cancelar» ou «Faltou». Também dá para o fazer com a marcação aberta, no campo «Estado».

Usar «Cancelar» quando o cliente ou a loja desmarca, ou quando a marcação foi inserida por engano. Usar «Faltou» quando o cliente não aparece. Nos dois casos, a marcação sai da agenda e o horário fica livre.

## Cancelar uma marcação

![Janela de cancelamento, com os campos numerados](print:cancelar-marcacao "Os números correspondem aos passos.")

1. Escolher o motivo.
2. Em «Quem cancelou?», indicar «Cliente» ou «Loja». Não vem nada escolhido. Nos motivos que são correções da agenda, como «Marcação duplicada», esta pergunta não aparece.
3. Ler o quadro logo abaixo: fica verde quando não conta como falta e vermelho quando conta, com o valor que volta em créditos ou que o cliente perde.
4. Carregar em «Cancelar marcação».

Para o cliente receber um email, ligar «Avisar cliente do cancelamento» antes de confirmar. Só é enviado se a marcação ainda não tiver passado, e se o cliente tiver email na ficha e os avisos ligados. Para deixar uma observação interna, carregar em «Adicionar nota».

## Registar uma falta

1. Escolher «Faltou». Só é possível depois da hora de início da marcação.
2. Escolher o motivo.
3. Carregar em «Registar falta».

Uma falta conta sempre como falta, seja qual for o motivo. O cliente não é avisado.

## O que acontece ao pré-pagamento

Prazo para cancelar nesta loja: **{{loja:prazo-cancelamento}}**.

- **O motivo nunca conta como falta** (por exemplo, «Marcação inserida por engano»): o valor passa a créditos, válidos por {{loja:validade-creditos}}, mesmo fora do prazo e seja quem for que cancele.
- **O cliente cancela dentro do prazo:** o valor passa a créditos. Não conta como falta.
- **A loja cancela:** o valor também passa a créditos, mesmo fora do prazo.
- **O cliente cancela fora do prazo:** perde o pré-pagamento e conta como falta.
- **O cliente falta:** perde o pré-pagamento.

A administração muda o prazo em «Definições» › «Booking».

## O cliente avisou a tempo, mas só registei depois

Na janela de cancelamento, ligar a opção «A cliente avisou dentro do prazo». Só aparece quando o prazo já passou. O cancelamento deixa de contar como falta e o pré-pagamento passa a créditos.

## Gerir os motivos

A administração gere os motivos em [«Definições» › «Cancelamentos e faltas»](rota:definicoes.motivos), com um separador para cada tipo. São os mesmos em todas as lojas.

- **«Novo motivo»:** acrescenta um motivo ao fim da lista. As setas mudam a ordem em que aparecem na agenda.
- **«Conta como falta?»** (só nos cancelamentos): «Segue o prazo» conta como falta se o cliente cancelar fora do prazo; «Nunca conta» não conta como falta e devolve o pré-pagamento em créditos.
- **«Correção da agenda»:** para enganos, testes e duplicados. Nunca conta como falta, não pergunta quem cancelou e fica à parte nos números do dashboard.
- **Eliminar:** um motivo que já foi usado fica desativado em vez de ser apagado. As marcações antigas mantêm o texto que tinham.

«Outra razão» está sempre no fim da lista e pede que se escreva a razão.

## Marcar logo outra data

Ligar «Agendar nova marcação» antes de confirmar. Fica um atalho na agenda, com o cliente já escolhido, para marcar o novo dia.

## Enganei-me, posso voltar atrás?

Na agenda, não. A administração pode fazê-lo em «Relatórios» › «Marcações»: abrir a marcação e carregar em «Reativar». Só funciona se:

- a hora da marcação ainda não passou;
- o horário continua livre;
- o cancelamento não deu créditos ao cliente.

Uma falta só se regista depois da hora, por isso já não dá para reativar. Nesse e nos outros casos, criar uma marcação nova.
