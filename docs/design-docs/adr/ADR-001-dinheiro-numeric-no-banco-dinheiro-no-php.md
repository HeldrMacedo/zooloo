# ADR-001: Dinheiro fica `numeric` no banco e passa pela classe `Dinheiro` no PHP

- **Status:** aceita
- **Data:** 2026-12-04
- **Plano:** [2026-12-04-dinheiro](../../exec-plans/completed/2026-12-04-dinheiro.md)

## Contexto

Valores em reais estão no banco como `numeric(15,2)` (37 colunas) e são calculados pelas triggers
de prêmio, comissão, descarga e limite. Surgiu a proposta de trocar essas colunas por inteiros em
centavos (`bigint`) para evitar erro de arredondamento.

O `numeric` do PostgreSQL é decimal **exato**. Soma, multiplicação e `ROUND` nas triggers não
perdem precisão. O erro de arredondamento aparece no PHP: o PDO devolve `numeric` como string
exata, e o código converte para `float` (`(float)`, `floatval`, `round()`) antes de somar,
comparar ou validar. Exemplos de hoje:

- `BilheteRestService::validarLimiteVenda` compara soma de `float` com o limite. `0.1 + 0.2` dá
  `0.30000000000000004`, que excede um limite de `0.30`.
- `Coleta` valida casas decimais com `abs(round($v, 2) - $v) > 1e-9` e já mantém helpers próprios
  de centavos (`centavos`, `deCentavos`) só para ela.
- `CaixaResumo` e `PagamentoPremio` somam e subtraem `float` e corrigem com `round(..., 2)`.

O cálculo do valor do palpite trabalha com fração de centavo: o app pode mandar R$ 10,00 / 3
rateado entre extrações (`3.3333...`), e o total só é arredondado no fim
(`ApostaValorCalculator`). Centavos inteiros obrigariam a arredondar no meio da conta e mudariam
valores já conferidos contra o legado.

## Decisão

1. O banco continua `numeric(15,2)` (e `numeric(15,5)` onde já existe). Nenhuma migration de tipo.
2. No PHP, todo valor em reais que é somado, subtraído, multiplicado, dividido, comparado ou
   arredondado passa pela classe imutável `Dinheiro` (`app/lib/util/Dinheiro.php`):
   - guarda centavos em `int`;
   - lê string do PDO, `int` ou `float` sem perder precisão (`Dinheiro::de`);
   - valida entrada do usuário sem aceitar fração de centavo (`Dinheiro::exato`);
   - conta intermediária com fração de centavo usa bcmath com 10 casas e arredonda uma vez no fim
     (`Dinheiro::produto`, `divididoPor`);
   - arredonda half-up (longe do zero), igual ao `ROUND` do PostgreSQL e ao `round()` do PHP.
3. `float` só existe na borda, na hora de montar o JSON (`paraFloat()`). O contrato REST não muda:
   valores continuam números em reais.
4. Arquivos já migrados ficam numa lista vigiada por teste (`tests/dinheiro-sem-float.test.php`):
   neles, `(float)`, `floatval(` e `round(` são proibidos. Arquivo novo de regra com dinheiro entra
   na lista.

## Consequências

- Corrige a classe de erro onde ela acontece, sem tocar em schema, triggers, banco legado `jb` nem
  no app mobile.
- Uma regra só para dinheiro no PHP; `Coleta` perde os helpers próprios.
- Exige a extensão `bcmath` (já instalada no `Dockerfile`; passa a constar em `composer.json`).
- Mensagens de limite passam a mostrar valor formatado (`R$ 2,50`) em vez de `R$ 2.5`.
- A migração é gradual. Telas do painel (`app/control/`) e serviços só de leitura ficam fora da
  primeira leva e estão em `docs/exec-plans/tech-debt.md`.
- Multiplicadores, cotações e percentuais de comissão não são dinheiro e continuam `float`.

## Alternativas consideradas

- **Colunas em centavos (`bigint`).** Rejeitada: 37 colunas, triggers de negócio, paridade com o
  legado e contrato do app mudariam, com risco alto de regressão em prêmio e comissão. O `numeric`
  já é exato, e o problema continuaria no PHP se o código seguisse usando `float`.
- **Só bcmath com strings, sem classe.** Rejeitada: espalha `bcadd`/`bccomp` pelo código e não
  impede que alguém volte a usar `float`.
- **Biblioteca externa (ex.: moneyphp/money).** Rejeitada por ora: dependência a mais para uma
  moeda só e poucas operações.
