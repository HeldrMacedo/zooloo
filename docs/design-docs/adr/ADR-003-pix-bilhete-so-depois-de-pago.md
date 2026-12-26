# ADR-003: No Pix, o bilhete só nasce depois do pagamento

**Status:** aceita (Helder Macedo, 2026-12-26)

## Contexto

O apostador pode pagar a venda em dinheiro ou no Pix, pelo Checkout Integrado da InfinitePay. A cobrança vale 5
minutos. O link só expira e só aceita um pagamento quando há chave de API; com o handle apenas, não. A InfinitePay não assina o webhook, não cancela link, não estorna pela API e não deixa desligar o
cartão. Também não há como procurar um pagamento só pelo nosso `order_nsu`: o `payment_check` exige o
`transaction_nsu` e o `slug`, que só chegam no webhook ou na volta do checkout.

O plano original gravava o bilhete como "aguardando pagamento", para reservar limites. Mas não existe limite
acumulado por sorteio ou palpite, só limite por aposta e por bilhete: não há o que reservar.

## Decisão

- A venda no Pix grava uma **cobrança** em `mov_pix_cobranca`, com o pedido completo. `mov_jb` só recebe o
  bilhete depois de um `payment_check` com `paid: true` e `capture_method: "pix"`.
- As regras da venda são conferidas ao criar a cobrança e **de novo** ao emitir, com as mesmas travas do dinheiro.
  Recusa na emissão (hora-limite, dia fechado, valor mudado) vira "Pago — estornar".
- Confirmação depois dos 5 minutos ainda emite o bilhete se o sorteio estiver aberto. Depois da hora-limite,
  cancela e vai para estorno.
- `order_nsu` é um identificador aleatório nosso. A chave de idempotência do app garante uma cobrança por venda.
- Webhook e volta do checkout servem só para saber o que perguntar à InfinitePay. Nada do conteúdo é aceito.
- O segundo pagamento confirmado do mesmo link (pela ordem dos avisos) não mexe no bilhete: vira outra linha em "Pago — estornar".
- O estorno é manual, no app da InfinitePay. A tela Cobranças Pix lista o que falta e registra quem marcou.
- O dia não fecha com Pix em aberto.
- Pix conta como venda e gera comissão, mas não entra no valor a recolher do vendedor: caiu na conta da banca.

## Consequências

- Relatórios, triggers, apuração e comissão continuam lendo só bilhete válido, sem filtro novo.
- O instantâneo só sorteia depois de pago.
- Cobrança não paga não precisa de job: "expirada" é calculada pela data. Ela fica na tabela como histórico.
- Pagamento pode ser recebido sem gerar bilhete. O operador precisa acompanhar a lista de estornos.
- Se o webhook não chegar e o vendedor fechar o checkout antes da volta, o sistema não descobre o pagamento.
  Nesse caso a conferência é no app da InfinitePay.

## Alternativas consideradas

- **Bilhete "aguardando pagamento" em `mov_jb`:** todo relatório, trigger e consulta teria de ignorar esse
  estado, e um esquecimento pagaria prêmio de aposta não paga. Não traz ganho, porque nada é reservado.
- **Cancelar tudo que confirmar depois de 5 minutos:** geraria estorno manual em venda ainda válida.
