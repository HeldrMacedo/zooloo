---
created: 2026-12-15
updated: 2026-12-15
fase: revisao
status: em-andamento
branch: main
tags: [tarefa, revisao, p1]
---

# B2 — P1 • Pagamento pelo valor confirmado (CR-04)

## Objetivo

Impedir que uma confirmação antiga liquide outro conjunto de prêmios.

O servidor identifica os itens elegíveis e seus valores na consulta. Sob as travas atuais, valida a mesma situação antes de pagar. A chave de idempotência continua identificando a tentativa.

Base do review de 15/12/2026 — [plano de origem](../completed/2026-12-04-pagamento-premio.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

Independente de B1 e B3. Publicação em três etapas com A2. Primeiro servidor compatível, depois app atualizado e por último exigência do novo campo. A versão mínima de venda não bloqueia pagamentos. Definir tratamento de clientes antigos antes da exigência.

- [B1 — P1 • Gravação concorrente de vendas (CR-01)](2026-12-15-p1-vendas-concorrentes.md)
- [B3 — P1 • Configurações de cartela e faixas de prêmio (CR-05)](2026-12-15-p1-cartelas-premiacao.md)
- [A2 — P1 • Reconfirmação de prêmio alterado (CR-04)](../../../../app-zooloo/docs/exec-plans/active/2026-12-15-p1-confirmacao-pagamento-app.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-04 • Contrato proposto para consulta e pagamento

- [ ] Em `tests/integration/pagamento-premio.test.php`, consultar R$ 100, apurar mais R$ 50 no mesmo bilhete e confirmar a consulta original. Repetir trocando itens sem mudar a soma e alterando prazo ou resultado. Em `tests/rest-endpoints-contract.test.php` cobrir o corpo plano.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Em `app/service/jb/PagamentoPremio.php` e `app/service/rest/PremioRestService.php`, devolver `versao_pagamento` opaca em `situacao` pagável. Incluir vendedor, bilhete, IDs ordenados e valores exatos na versão. Receber o campo em `pagar` junto de `bilhete_id` e `chave_idempotencia`. Após reconhecer reenvio já concluído, verificar permissões, fechamento, prazo e versão sob trava. Se mudou, devolver 422 com motivo estável `Prêmio alterado, consulte novamente` antes do UPDATE.
- [ ] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-04 • Painel e transição

- [ ] Cobrir em `tests/integration/pagamento-premio.test.php` a confirmação do painel, app anterior sem campo e app novo, antes e depois da obrigatoriedade. Verificar também pagamento já realizado, expirado, dia fechado e correção simultânea.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Localizar a chamada de `PagamentoPremio::pagar` em `PremiacaoList.php` e vincular a confirmação do painel à versão consultada. Documentar a janela de compatibilidade, o risco residual do cliente antigo, adoção mínima e retorno ao modo compatível. Depois da homologação A2, exigir a versão para pagamento novo e orientar atualização quando ausente.
- [ ] Reexecutar os casos e conferir o critério 2 abaixo.

## Critérios de aceite

- [ ] 1. Consulta antiga não paga nenhum item. Nova consulta apresenta R$ 150 e exige confirmação. A mesma chave paga devolve o comprovante original mesmo se a situação mudou. Uma nova chave com versão antiga não liquida novos itens.
- [ ] 2. O painel e o app recusam confirmação vencida. Após a transição, nenhuma tentativa nova sem versão é liquidada. Reenvios antigos já pagos continuam recuperáveis. Só encerrar B2 após testar o modo obrigatório com A2.
- [ ] Atualizar `docs/references/api-contract.md` e o espelho no app com exemplos antes/depois, mensagem de conflito, fase de compatibilidade e política de reversão.
- [ ] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — pagamento-premio, resultado-lancamento, fechamento-dia. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
