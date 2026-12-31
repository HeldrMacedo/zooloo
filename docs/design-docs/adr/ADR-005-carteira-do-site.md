# ADR-005: carteira do site em centavos, com saque e estorno à mão

- **Status:** aceita
- **Data:** 2026-12-30
- **Responsável:** dono do produto (aprovação na execução do plano)
- **Plano:** plano 05 do `site-zooloo` (`2026-12-29-05-carteira.md`)

## Contexto

O site passa a guardar saldo em reais. O depósito entra pelo Checkout InfinitePay. A API dela só cria link e consulta
pagamento: não envia Pix, não estorna, não assina o aviso e não diz quem pagou.

## Decisão

- Valores em centavos inteiros (`bigint`) no schema `site`, diferente do `numeric` de `public`
  ([ADR-001](ADR-001-dinheiro-numeric-no-banco-dinheiro-no-php.md)): a API da InfinitePay e o contrato do site já usam centavos.
- `carteira` guarda disponível e reservado; `carteira_lancamento` só recebe inserção, e o papel do site não tem `UPDATE` nem `DELETE`
  nela. Soma dos lançamentos = disponível + reservado. Correção é outro lançamento, ligado ao original.
- Ordem das travas: conta, operação, carteira por último.
- Todo pagamento avisado é gravado antes da consulta: sem `transaction_nsu` e `slug` não há como perguntar de novo.
- Pix e cartão creditam o valor do pedido. Pagamento repetido, com valor divergente, por meio desconhecido ou de conta excluída ou
  bloqueada não credita e entra na fila de estorno. Pago depois de vencido credita.
- Saque: a pessoa pede com a senha, o valor fica reservado e um operador assume, paga pelo banco e registra o comprovante. Assumir
  existe para dois operadores não pagarem o mesmo pedido: depois disso, só quem assumiu, ou o Master, devolve à fila ou recusa.
- Saque de quem tem estorno em aberto sem saldo que o cubra não pode ser assumido, e esse estorno só é baixado depois de resolvido o
  saque pendente.
- Estorno baixado sem saldo suficiente deixa dívida. Tudo o que entra depois no disponível (depósito, prêmio, saque devolvido, reserva
  liberada) a paga primeiro, na mesma transação, em lançamentos `estorno` ligados ao depósito. Por isso `estorna_id` não é único; a
  chave única por pessoa impede devolver duas vezes o mesmo lançamento.
- Correção de resultado que diminui um prêmio já reservado ou gasto também deixa dívida (`aposta_premio.falta_centavos`). Enquanto ela
  existir, o saque não pode ser assumido: o operador recusa, o valor volta ao disponível e a paga.
- Transação informada como estornada fica em `transacao_estornada` e nunca vira saldo, mesmo que o aviso do pagamento só chegue depois.
- Conta da InfinitePay própria do site (`SITE_INFINITEPAY_*`), separada da banca.

## Consequências

- Aceitas pelo responsável: depósito e aposta sem verificação de CPF; depósito feito por terceiro não é detectado; o cartão de
  crédito credita, embora a Fazenda o vede em aposta de quota fixa.
- Link já aberto é creditado quando pago, mesmo com a conta em pausa ou acima do limite do dia: o dinheiro já chegou e é da
  pessoa. A chave de API da InfinitePay fecha essa janela, porque o link passa a vencer.
- Pix devolvido depois que a pessoa excluiu a conta volta para uma carteira sem acesso. A conferência aponta "Conta excluída com
  saldo", e a devolução é tratada no atendimento.
- Pagamento sem aviso e sem volta da pessoa não é percebido sozinho: entra pela lista de recebidos do aplicativo.
- Estorno ou contestação feitos só no aplicativo da InfinitePay não chegam aqui. A conferência diária precisa do arquivo de
  transações estornadas (`scripts/conferir-carteira.php`).
- O prazo do saque depende de gente. Para prazo em minutos é preciso contratar um provedor com envio de Pix por API.

## Alternativas consideradas

- **Saldo calculado pela soma dos lançamentos:** dispensa a tabela `carteira`, mas a trava e a conta ficam mais caras a cada aposta.
- **Tela do operador só no plano 09:** deixaria o saque sem quem o pagasse até lá.
