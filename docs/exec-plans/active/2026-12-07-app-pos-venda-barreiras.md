---
created: 2026-12-07
status: em-andamento
branch: fix/app-pos-venda-barreiras
---

# Auditoria app-base: cancelamento, pagamento, reimpressão e consultas

## Objetivo

Fechar as lacunas de pós-venda da
auditoria de paridade app-zooloo × app-base
(`../app-zooloo/docs/references/auditoria-paridade-app-base-2026-12-07.md`):
- ALTA 3: cancelamento sem barreira de estado;
- ALTA 4: `pode_pagar` não aplicado;
- MÉDIA: reimpressão sem tempo e sem situação do sorteio, filtro "premiados" ignorado;
- BAIXA: motivo do cancelamento vazio, comissão enviada a quem não deve ver.

Plano do app que consome este: `../app-zooloo/docs/exec-plans/active/2026-12-07-permissoes-filtros-pos-venda.md`.

## Decisões

1. **O cancelamento é recusado quando** o bilhete:
   - tem item já pago (`mov_jb_sorteio.sorteado_pago = 'S'`);
   - tem sorteio encerrado (`mov_sorteio.situacao = 'F'`), porque cancelar depois do resultado
     seria escolher só os perdedores, a mesma razão do instantâneo (`BilheteRestService.php:447-451`);
   - é de um dia já fechado pelo vendedor (`FechamentoDia::diaFechado($conn, $vendedor_id, date('Y-m-d', data_hora))`).

   A linha do `mov_jb` é lida com `SELECT ... FOR UPDATE`, como no `pagar`
   (`PagamentoPremio.php:105-144`).
2. **O cancelamento usa a trava do fechamento**, `FechamentoDia::travarVenda` (advisory lock
   compartilhado): um fechamento em andamento espera o cancelamento, e vice-versa.
3. **Motivo obrigatório no backend**, de 3 a 200 caracteres. O app já exige
   (`app/bilhete/[id].tsx:155-170`); hoje o backend grava "Cancelado pelo vendedor" quando vem vazio
   (`:492`).
4. **`pode_pagar = 'N'` bloqueia `situacao` e `pagar`** com o motivo "Vendedor sem permissão para
   pagar prêmios"; o `situacao` devolve `pode_pagar: false` e esse `motivo`, para o app mostrar.
   `pode_pagar_outro` não muda nada: o vendedor só vê e paga os próprios bilhetes
   (`PagamentoPremio::bilhete` filtra por `vendedor_id`). Registrar isso no `dominio.md`.
5. **Reimpressão:**
   - `pode_reimprimir_tempo` limita o tempo desde a venda, com a mesma conta do
     `pode_cancelar_tempo`; `00:00:00` = sem limite.
   - `pode_reimprimir_sort_pago` = pode reimprimir bilhete premiado já pago.
   - `pode_reimprimir_sort_naopg` = pode reimprimir bilhete premiado ainda não pago.
   - Bilhete sem prêmio só depende de `pode_reimprimir`.
   - As variantes `_outro` não se aplicam (o vendedor só vê os próprios bilhetes).
   - **Primeiro passo da tarefa 4:** confirmar esse significado com o negócio. O allsystem só grava
     as flags (`vendedor-avancado-dialog.component.ts:62-95`); quem aplicava era o servidor do
     app-base. Se o negócio der outro significado, corrigir esta decisão antes de codar.
6. **Filtro "premiados"** = bilhete não cancelado com algum item `sorteado = 'S'`.
7. **Comissão:** com `exibe_comissao <> 'S'` o `CaixaRestService::resumo` devolve
   `total_comissao: null`. O app já esconde; isto só fecha o vazamento.

## Critérios de aceite

- [ ] `cancelar` recusa item pago, sorteio encerrado e dia fechado; trava a linha; exige motivo.
- [ ] `situacao` e `pagar` respeitam `pode_pagar`.
- [ ] A reimpressão (`detalhe` com `reimprimir=1`) respeita tempo e situação do prêmio (com a decisão 5 confirmada).
- [ ] `lista` com `situacao=premiados` filtra.
- [ ] `resumo` não manda comissão a quem não pode ver.
- [ ] `api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` atualizados (novas
      mensagens, `premiados`, `total_comissao` anulável).
- [ ] `composer check` verde.

## Tarefas

### 1. Barreiras do cancelamento (ALTA 3)

**Arquivos:** `app/service/rest/BilheteRestService.php:417-505` (`cancelar`). Extrair a decisão
para uma função pura `PosVenda::motivoNaoCancela(array $bilhete, array $itens, bool $diaFechado): ?string`
em `app/service/jb/PosVenda.php`, testável sem banco, e deixar no REST só a leitura e a gravação.
Testes: `tests/pos-venda.test.php` (unitário) e `tests/integration/bilhete-cancelar.test.php`.

- [ ] Unitário de `motivoNaoCancela`, na ordem: cancelado → "Bilhete já está cancelado"; item pago →
      "Bilhete com prêmio pago não pode ser cancelado"; sorteio encerrado → "Bilhete com sorteio
      encerrado não pode ser cancelado"; dia fechado → "Dia já fechado: o bilhete não pode ser
      cancelado"; nada disso → `null`.
- [ ] Integração (fixtures): cancelar bilhete com sorteio `'F'` falha; com item
      `sorteado_pago = 'S'` falha; depois de `FechamentoDiaRestService` fechar o dia falha; bilhete
      aberto do dia cancela; motivo vazio ou com 2 caracteres falha com "Informe o motivo do
      cancelamento".
- [ ] Implementar:
  - `FechamentoDia::travarVenda($conn, $vendedor_id)` logo depois de abrir a transação;
  - `SELECT ... FROM mov_jb WHERE jb_id = :id FOR UPDATE` no lugar de `new MovJb($jb_id)`;
  - a consulta dos itens (`sorteado_pago`, `ms.situacao`);
  - a função pura;
  - a validação do motivo.
- [ ] Rodar `tests/integration/fechamento-dia.test.php` e `pagamento-premio.test.php`.

### 2. `pode_pagar` (ALTA 4)

**Arquivos:** `app/service/jb/PagamentoPremio.php` (`situacao` em `:66-80` e `pagar`),
`app/service/rest/PremioRestService.php:15-60` (passar o vendedor ou a flag);
`tests/pagamento-premio.test.php`, `tests/integration/pagamento-premio.test.php`.

- [ ] Unitário: `motivo` (ou uma função nova `motivoComPermissao`) devolve "Vendedor sem
      permissão para pagar prêmios" antes de qualquer outro motivo quando a flag é `'N'`.
- [ ] Integração: vendedor com `pode_pagar = 'N'` → `situacao.pode_pagar === false` com esse
      motivo, e `pagar` lança a mesma mensagem sem gravar; com `'S'` segue como hoje.
- [ ] Implementar (ler `cad_vendedor.pode_pagar` na mesma consulta do vendedor; `NULL` = `'N'`,
      como o login em `ApplicationAuthenticationRestService.php:173`).

### 3. Motivo e comissão (BAIXA)

**Arquivos:** `BilheteRestService.php:492`; `app/service/rest/CaixaRestService.php:15` /
`app/service/jb/CaixaResumo.php:157-178`; `tests/integration/caixa-resumo.test.php`.

- [ ] Integração do caixa: vendedor com `exibe_comissao = 'N'` recebe `total_comissao === null`;
      com `'S'` recebe o valor.
- [ ] Implementar no REST (o `CaixaResumo` continua calculando; o fechamento do dia grava a
      comissão de qualquer forma).

### 4. Reimpressão com tempo e situação do prêmio (MÉDIA)

**Arquivos:** `BilheteRestService.php:1068-1083` (`processarReimpressao`, chamado em `detalhe:534-538`); a decisão vai para
`PosVenda::motivoNaoReimprime(array $vendedor, array $bilhete, array $itens, int $agora): ?string`;
`tests/pos-venda.test.php`, `tests/integration/bilhete-reimprimir.test.php`.

- [ ] Confirmar a decisão 5 com o negócio e registrar no log.
- [ ] Unitário: sem permissão; limite de quantidade (já existe, manter a mensagem); tempo
      `00:10:00` com bilhete de 11 min → "Tempo limite para reimpressão esgotado"; premiado pago com
      `sort_pago = 'N'` → "Sem permissão para reimprimir bilhete premiado pago"; premiado não pago com
      `sort_naopg = 'N'` → "Sem permissão para reimprimir bilhete premiado"; bilhete sem prêmio passa.
- [ ] Integração: um caso de tempo e um de premiado pago.
- [ ] Implementar e trocar o `if` atual pela função pura.

### 5. Filtro "premiados" (MÉDIA)

**Arquivos:** `BilheteRestService.php:712-728` (`lista`); `tests/integration/bilhete-lista.test.php`
(criar, se não houver teste da lista).

- [ ] Integração: 3 bilhetes (premiado, não premiado e premiado cancelado); `situacao=premiados`
      devolve só o primeiro, e a paginação/total contam só ele.
- [ ] Implementar: `AND jb.cancelado = 'N' AND EXISTS (SELECT 1 FROM mov_jb_sorteio s WHERE s.jb_id = jb.jb_id AND s.sorteado = 'S')`.
- [ ] Atualizar o comentário `todos|ativos|cancelados|premiados`.

### 6. Docs

- [ ] `api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md`: mensagens novas do
      `cancelar`, reimpressão (`detalhe` com `reimprimir=1`) e `pagar`; `pode_pagar`/`motivo` no `situacao`; `premiados`;
      `total_comissao` anulável.
- [ ] `dominio.md`: quando um bilhete pode ser cancelado ou reimpresso; o `_outro` não se aplica ao app.
- [ ] Auditoria do app: marcar ALTA 3, ALTA 4 e os itens de MÉDIA/BAIXA resolvidos;
      `../app-zooloo/docs/exec-plans/tech-debt.md`: tirar o item "Filtro Premiados" da parte do backend.
- [ ] `composer check`; mover para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria app-zooloo × app-base.
