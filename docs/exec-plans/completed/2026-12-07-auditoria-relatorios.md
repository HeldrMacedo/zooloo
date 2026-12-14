---
created: 2026-12-07
status: concluido
branch: fix/auditoria-relatorios
---

# Auditoria de paridade: relatórios

## Objetivo

Corrigir os relatórios apontados na
[auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md): total do rodapé da
consulta inteira (ALTA 4), fórmula do "Movimento Geral Caixa" igual ao legado (ALTA 6) e os itens
MÉDIA de Relatórios (filtro de tipo, total do Geral Caixa JB, filtro e ordenação de Vendas por
Modalidade, divergência documentada de Vendas por Sorteio).

## Decisões

1. **Total pela consulta, no SQL.** O rodapé passa a vir de um `SUM` sobre a consulta sem
   `LIMIT`, como o `DescarregoList` já faz (`DescarregoList.php:170,271-274`). O helper devolve os
   totais como string numérica do banco: nenhuma soma de dinheiro em PHP (ADR-001).
2. **`GeralFinanceiroList` segue o legado** (`GeralFinanceiroService.java:38-82`): vendas pela data
   da venda, prêmios pagos pela data do pagamento e agrupados por quem pagou, separando "pagos"
   (pagos pelo próprio vendedor) de "terceiros". No zooloo o pagamento fica em
   `mov_jb_sorteio.pago_em`, `pago_usuario_id` e `sorteado_valor_pago` (plano
   `2026-12-04-pagamento-premio`), não em `mov_jb_sort_palpite` como no legado.
3. **Vendas por Sorteio continua sem cancelados.** O legado inclui; o zooloo está certo para o
   negócio. Só documentar.

## Critérios de aceite

- [x] Os 11 relatórios da auditoria (Apuração, Bilhete, ConsultaVendas, GeralComissão,
      GeralFinanceiro, MapaApostas, MovimentoExtração, MovimentoVendas Extração/Modalidade/Vendedor e
      VendasPorSorteio) e o `PremiacaoList` mostram no rodapé o total de todas as páginas.
- [x] `GeralFinanceiroList` devolve as colunas do legado (vendedor/pagador, apurado, comissão,
      líquido, prêmios pagos, pagos por terceiros, diferença) com prêmio pago pela data do
      pagamento.
- [x] ConsultaVendas e GeralCaixaJb têm filtro de tipo (`filtro_banca`); GeralCaixaJb tem linha de
      total; Vendas por Modalidade tem filtro de vendedor e a ordenação do legado.
- [x] Teste de integração do total com mais de 10 linhas.
- [x] Docs atualizados; `tech-debt.md` sem o item "Relatórios do painel ainda contam prêmio pago
      pela data da venda" para o `GeralFinanceiroList`.
- [x] `composer check` verde e `composer test:integration` sem falhas novas.

## Tarefas

### 1. Helper de totais (ALTA 4)

**Arquivos:** `app/lib/util/RelatorioPaginacaoHelper.php`; `tests/relatorio-paginacao.test.php`
(unitário) e `tests/integration/relatorios-paginacao-total.test.php`.

- [x] Teste de integração (falha hoje com qualquer List): criar 12 vendas com
      `rpt_inserir_jb` (já existe no teste) para um sorteio de teste, abrir `ApuracaoList` com o
      filtro do sorteio e conferir que o rodapé mostra a soma das 12, não das 10 da página.
- [x] Implementar:

      ```php
      /**
       * Totais do rodapé sobre a consulta inteira (sem LIMIT). Devolve string numérica do banco
       * por coluna; a soma é do SQL (ADR-001).
       *
       * @param array<string, string> $colunas alias => expressão SQL sobre as colunas da consulta
       * @return array<string, string>
       */
      public static function fetchTotais(\PDO $conn, string $sql, array $params, array $colunas): array
      {
          $select = [];
          foreach ($colunas as $alias => $expr) {
              $select[] = "COALESCE(SUM({$expr}), 0) AS {$alias}";
          }
          $stmt = $conn->prepare('SELECT ' . implode(', ', $select) . " FROM ({$sql}) AS _totais");
          self::bindParams($stmt, $params);
          $stmt->execute();
          return array_map('strval', (array) $stmt->fetch(\PDO::FETCH_ASSOC));
      }
      ```

- [x] Aplicar em cada List: guardar `$this->totais = RelatorioPaginacaoHelper::fetchTotais(...)`
      no `onReload`, logo depois do `fetchPaginated`, e trocar cada `setTotalFunction($sum)` por
      `setTotalFunction(fn() => $this->totais['coluna'] ?? '0')`. Arquivos e linhas:
      `ApuracaoList.php:76`, `BilheteList.php:85-86`, `ConsultaVendasList.php:89-105`,
      `GeralComissaoList.php:102`, `GeralFinanceiroList.php:96` (na tarefa 2),
      `MapaApostasList.php:96`, `MovimentoExtracaoList.php:83`,
      `MovimentoVendasExtracaoList.php:81-84`, `MovimentoVendasModalidadeList.php:85-88`,
      `MovimentoVendasVendedorList.php:81-84`, `VendasPorSorteioList.php:68`,
      `PremiacaoList.php:96-97`.
- [x] ConsultaVendas: o total atual ignora cancelados (`$sumAtivos`); a expressão fica
      `CASE WHEN situacao <> 'CANCELADO' THEN total_sorteio ELSE 0 END` (idem comissão e previsto).
- [x] Atenção às colunas formatadas: o `transformer` do total recebe a string do banco; conferir que
      `fmt_brl` formata igual à célula.
- [x] Rodar o teste de integração para cada List (parametrizar o teste por classe e filtro).

### 2. `GeralFinanceiroList` com a fórmula do legado (ALTA 6)

**Arquivos:** `app/control/relatorio/GeralFinanceiroList.php:80-212`; teste novo em
`tests/integration/relatorios-paginacao-total.test.php` (ou arquivo próprio
`geral-financeiro.test.php`).

- [x] Ler `GeralFinanceiroService.java:38-82` e o componente Angular do legado para fixar as
      colunas e os rótulos exatos.
- [x] Teste (falha hoje): período de um dia; vendedor A vende 100,00 com comissão 10,00; um
      prêmio de 50,00 de A pago por A no dia; um prêmio de 30,00 de A pago pelo usuário do vendedor
      B no dia; um prêmio de 20,00 vendido antes do período e pago por A no período. Esperado:
      linha A com apurado 100, comissão 10, líquido 90, pagos 70 (50 + 20), terceiros 0; linha B
      com terceiros 30; diferença = líquido − (pagos + terceiros).
- [x] Reescrever a consulta como `UNION ALL` de duas partes agrupadas por nome:

      ```sql
      SELECT nome, SUM(apurado) AS apurado, SUM(comissao) AS comissao, SUM(liquido) AS liquido,
             SUM(pagos) AS pagos, SUM(terceiros) AS terceiros,
             SUM(liquido) - SUM(pagos) - SUM(terceiros) AS diferenca
      FROM (
          -- vendas pela data da venda
          SELECT cv.nome, js.total_sorteio AS apurado, js.comissao_sorteio AS comissao,
                 js.total_sorteio - js.comissao_sorteio AS liquido, 0 AS pagos, 0 AS terceiros
          FROM mov_jb jb
          JOIN mov_jb_sorteio js ON js.jb_id = jb.jb_id
          JOIN cad_vendedor cv ON cv.vendedor_id = jb.vendedor_id
          ... WHERE jb.cancelado = 'N' AND DATE(jb.data_hora) BETWEEN :ini AND :fim (+ área, tipo, escopo)
          UNION ALL
          -- prêmios pela data do pagamento, no nome de quem pagou
          SELECT COALESCE(pag.nome, 'BANCA'), 0, 0, 0,
                 CASE WHEN pag.vendedor_id = jb.vendedor_id THEN js.sorteado_valor_pago ELSE 0 END,
                 CASE WHEN pag.vendedor_id IS DISTINCT FROM jb.vendedor_id THEN js.sorteado_valor_pago ELSE 0 END
          FROM mov_jb_sorteio js
          JOIN mov_jb jb ON jb.jb_id = js.jb_id
          LEFT JOIN cad_vendedor pag ON pag.usuario_id = js.pago_usuario_id
          ... WHERE js.pago_em IS NOT NULL AND DATE(js.pago_em) BETWEEN :ini2 AND :fim2 (+ área, tipo, escopo)
      ) x
      GROUP BY nome ORDER BY nome
      ```

      Conferir no legado se "pagos" compara por nome (`cv.nome = cvp.nome`) ou por id; usar id se o
      resultado for o mesmo (nome repetido não pode juntar vendedores).
- [x] Trocar as colunas do datagrid e os totais (tarefa 1).
- [x] Conferir o rótulo do tipo 4 ("BILHETINHO" × Lotinha, item de `tech-debt.md`) e corrigir junto.

### 3. Filtros e totais que faltam (MÉDIA, Relatórios)

**Arquivos:** `ConsultaVendasList.php`, `GeralCaixaJbList.php`, `MovimentoVendasModalidadeList.php`.

- [x] ConsultaVendas e GeralCaixaJb: combo "Tipo" com os mesmos itens do `GeralFinanceiroList`
      (copiar o combo e a condição `filtro_banca = :filtro`; `vw_vendajb` já tem `filtro_banca`).
- [x] GeralCaixaJb: `setTotalFunction` nas colunas de valor usando o helper da tarefa 1.
- [x] Vendas por Modalidade: filtro de vendedor (`TDBCombo` com `EscopoAcesso::criteriaVendedor()`,
      igual ao ConsultaVendas `:43`) e a ordenação do legado (ler o componente do legado e copiar).
- [x] Teste de integração por filtro: com o filtro aplicado, as linhas de outro tipo ou vendedor
      somem.

### 4. Docs

- [x] `comparativo-allsystem-zooloo.md`: atualizar as linhas de cada relatório; registrar que Vendas
      por Sorteio exclui cancelados de propósito (decisão 3).
- [x] `tech-debt.md`: tirar o `GeralFinanceiroList` do item de prêmio pago pela data da venda
      (o `GeralCaixaJbList` continua, a menos que entre aqui).
- [x] Auditoria: riscar ALTA 4 e 6 e os itens MÉDIA de Relatórios.
- [x] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
- 2026-12-14: tarefas 1–4 feitas. `fetchTotais` no helper e em todos os relatórios (mais
  `GeralCaixaJbList`). `GeralFinanceiroList` com a fórmula do legado, agrupado por vendedor (id) e
  com colunas e rótulos do componente Angular; rótulo do tipo 4 virou "LOTINHA" e os itens do combo
  ficaram em `GeralFinanceiroList::TIPOS` (reusados por ConsultaVendas e GeralCaixaJb). Vendas por
  Modalidade: "ordenação do legado" = combos de área/modalidade em ordem alfabética (o relatório já
  ordena pelo nome do agrupamento). Revisão Codex (`gpt-6-astra`, médio): sem bug de código; dois
  achados de teste fraco (agrupados com uma linha; filtro negativo passaria com erro SQL),
  corrigidos — 12 de 13 relatórios falham no código antigo (Vendas por Modalidade fica com uma
  linha: só há uma modalidade de milhar no banco teste).
