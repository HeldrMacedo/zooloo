---
created: 2026-12-15
updated: 2026-12-21
fase: revisao
status: concluido
branch: main
tags: [tarefa, revisao, p2]
---

# B5 — P2 e P3 • Caixa, pós-venda e painel (CR-06, 11, 12, 14, 18)

## Objetivo

Uniformizar as respostas financeiras e proteger alterações concorrentes no painel e pós-venda.

Aplicar as regras na transação que grava e filtrar a resposta conforme o perfil atual. Preservar o resumo contábil original.

Base do review de 15/12/2026 — [plano de origem](./2026-12-07-auditoria-relatorios.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

Depois dos P1. Alinhar travas com B1 e B2. A4 precisa consumir campos anuláveis antes de o backend mudar o perfil. CR-12 depende de decisão contábil documentada.

- [B1 — P1 • Gravação concorrente de vendas (CR-01)](./2026-12-15-p1-vendas-concorrentes.md)
- [B2 — P1 • Pagamento pelo valor confirmado (CR-04)](./2026-12-15-p1-confirmacao-pagamento.md)
- [A4 — P2 e P3 • Comissão, Resetar e cobertura (CR-06, 16, 17)](../../../../app-zooloo/docs/exec-plans/completed/2026-12-15-p2-p3-comissao-premios-cobertura.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-06 • Comissão

- [x] Em `tests/integration/caixa-resumo.test.php`, `fechamento-dia.test.php` e `vendedor-me.test.php`, alternar S/N antes e depois de fechar e reimprimir.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Em `app/service/rest/` revisar `CaixaRestService`, `FechamentoDiaRestService` e `VendedorRestService`. Aplicar permissão atual na saída, inclusive em `situacao`, `fechar` e `me`. Propor `total_comissao` e `comissao` nulos quando ocultos. Não alterar o retrato persistido. Testar cliente anterior antes da ativação.
- [x] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-11 • Remarcação

- [x] Em `tests/integration/vendas-por-sorteio.test.php`, abrir edição, encerrar em outra conexão e tentar salvar. Cobrir data inválida, duplicidade e limite de 30 dias.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Em `app/control/relatorio/VendasPorSorteioList.php::onSalvarData`, reler e travar o sorteio, exigir situação aberta e validar a data estritamente. Condicionar a atualização ao estado e conferir o resultado.
- [x] Reexecutar os casos e conferir o critério 2 abaixo.

### 3. CR-12 • Pagamentos antigos

- [x] Usar as mesmas fixtures em `tests/integration/relatorios-paginacao-total.test.php`, `caixa-resumo.test.php` e `coleta.test.php` para pagamento sem data, em dia diferente da venda, por terceiro e cancelado.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Comparar `app/control/relatorio/GeralFinanceiroList.php`, `GeralCaixaJbList.php`, `app/service/jb/CaixaResumo.php` e `Coleta.php` com `GeralFinanceiroService.java:38–82`. Decidir entre data da venda como fallback e segregação explícita dos históricos sem data. Preservar a distinção entre pagador e vendedor.
- [x] Reexecutar os casos e conferir o critério 3 abaixo.

### 4. CR-14 • Cota de cancelamento

- [x] Reproduzir em `tests/integration/bilhete-cancelar.test.php` dois cancelamentos simultâneos de bilhetes distintos, restando uma autorização diária. Testar também vendedores diferentes, limite ilimitado e virada do dia.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Em `app/service/rest/BilheteRestService.php::cancelar`, serializar contagem e gravação por vendedor e dia local. Verificar ordem de travas com pagamento e fechamento.
- [x] Reexecutar os casos e conferir o critério 4 abaixo.

### 5. CR-18 • Área secundária (P3)

- [x] Em `tests/integration/cadastros.test.php` e `escopo-gerente.test.php`, buscar por área principal, secundária e vínculo inativo.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Em `app/control/gerente/GerenteList.php`, usar vínculo ativo de `cfg_coletor_area` na pesquisa, preservando o escopo e a paginação.
- [x] Reexecutar os casos e conferir o critério 5 abaixo.

## Critérios de aceite

- [x] 1. Comissão oculta em todas as respostas restritas. Perfil autorizado recebe os valores originais. Troca de permissão não altera totais nem o valor gravado.
- [x] 2. Encerramento concorrente preserva data, resultado e prazo do prêmio. Remarcação válida continua disponível.
- [x] 3. Todos os pagamentos elegíveis aparecem uma vez na visão correspondente ou em reconciliação histórica identificada. Diferenças de competência ficam explicadas por relatório, sem inventar data ou pagador.
- [x] 4. Com uma vaga, exatamente um cancelamento é efetivado e o outro recebe a mensagem de limite. Falha transacional não consome a vaga.
- [x] 5. Gerente aparece uma vez em cada área ativa autorizada e não aparece por vínculo inativo.
- [x] Revisar `docs/design-docs/permissoes.md`, `docs/references/comparativo-allsystem-zooloo.md`, `docs/references/api-contract.md` e `docs/QUALITY_SCORE.md`. Corrigir no débito os registros superados sobre fechamento, premiados e fixtures. Manter o timeout até execução integral limpa.
- [ ] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — caixa-resumo, fechamento-dia, vendedor-me, vendas-por-sorteio, relatorios-paginacao-total, coleta, bilhete-cancelar, cadastros, escopo-gerente. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-21 — Implementado. CR-06: `CaixaResumo::aplicarPermissao` filtra a saída (caixa, `situacao`, `fechar`, `me`, login) pela permissão atual; retrato gravado intacto; app só ganhou tipo `number | null`. CR-11: `onSalvarData` trava o sorteio (`FOR NO KEY UPDATE`, 23505 do índice único tratado), exige situação `A`, data estrita (`dd/mm/aaaa`/`aaaa-mm-dd`) e `UPDATE` condicionado. CR-12 (decisão contábil): pagamento sem `pago_em` conta no dia da venda em painel, caixa e coleta, e pagamento de bilhete cancelado depois também conta; painel financeiro deixa de omitir sem data (ver `tech-debt.md`). CR-14: `FechamentoDia::travarCotaCancelamento` (`pg_advisory_xact_lock(70004, vendedor)`; 70002 é da Coleta) serializa contagem e gravação; teste com dois processos reais. CR-18: filtro de área da `GerenteList` usa `cfg_coletor_area.ativo`. Casos novos rodaram vermelhos antes (CR-06, 11, 12, 14, 18) e verdes depois.
- 2026-12-21 — Revisão Codex (gpt-6.3-astra, médio) rodadas 1 a 3: corrigidos deadlock remarcação×encerramento (sem trava da extração; `FOR NO KEY UPDATE` no sorteio e 23505 do índice único tratado), `BilheteRestService::lista` sem `comissao_valor` para quem não vê comissão, trava da cota antes do prazo com um só instante, permissão relida depois da trava em `fechar`, testes sem `CURRENT_DATE`/UPDATE em dados alheios e remarcação testada com processo real.

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
- 2026-12-21 — Validação final: `composer check` verde (unit 214/214, integração 433/433, cobertura ≥ 90%, `docs:check` 0 erros; 5 avisos de link para `../app-zooloo` fora do container, os mesmos dos planos anteriores). Rodada 3 do Codex: restou só o pagador duplicado por `usuario_id` repetido; corrigido com `LEFT JOIN LATERAL` (um pagador por pagamento) e teste. Painel (porta 8080, via Hero): filtro de área do gerente achou o vínculo secundário uma vez e Geral Financeiro mostrou os 2 pagamentos sem data (R$ 8.000 em BANCA, dia da venda). App: `tsc` e jest (conta/relatórios/auth) verdes; teste em aparelho via USB não feito (nenhum dispositivo no `adb devices`).
