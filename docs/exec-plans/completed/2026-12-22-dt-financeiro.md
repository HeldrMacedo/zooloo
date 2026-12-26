---
created: 2026-12-22
updated: 2026-12-26
status: concluido
branch: codex/dt-financeiro
tags: [divida-tecnica, p1]
---

# Caixa, prêmios pagos e fechamento

## Objetivo

Obter decisão documentada antes de modificar políticas contábeis. Conciliar com CaixaResumo e Coleta.

**Arquivos e pontos de intervenção** — app/control/relatorio/GeralCaixaJbList.php, app/control/relatorio/GeralFinanceiroList.php, app/service/jb/PagamentoPremio.php, app/service/jb/ResultadoGravacao.php.

## Passos e critérios de aceite

### 1. B34 · B41

- [x] Comparar venda e pagamento em dias distintos, pagamento sem pago_em, sem pagador e cancelamento posterior. Alinhar GeralCaixaJbList à política aprovada de data, atribuição BANCA e saídas efetivas.
- [x] **Aceite** — Conciliar por dia e pagador os quatro relatórios e explicar toda diferença remanescente com amostras em centavos.

### 2. B13 · B56

- [x] Definir reabertura por perfil, motivo, auditoria, efeito em coleta e fechamento, correção de resultado pago e eventual exigência de sorteio encerrado. Manter bloqueios até aprovação. Se aprovado, modelar estorno rastreável antes de reapurar.
- [x] **Aceite** — Simular tentativa sem permissão, estorno repetido, dia fechado e falha intermediária. Conferir saldo, trilha e ausência de pagamento duplo.

### 3. B66

- [x] Confirmar necessidade de comprovante imutável. Se exigido, persistir retrato de vendedor e extração na transação de pagamento e definir alternativa para histórico.
- [x] **Aceite** — Renomear ambos após pagar e reenviar chave. Comparar valor, identidade e texto segundo a política aprovada.

## Decisões (Helder Macedo, 2026-12-26)

1. **B34/B41:** `GeralCaixaJbList` conta o prêmio pago pela data do pagamento, na linha de quem pagou (`BANCA` se não foi
   vendedor), com o filtro "Prêmio pago por" para ver pela data da venda.
2. **B41:** caixa e coleta abatem só o que o próprio vendedor pagou, não o que a banca pagou nem o histórico sem pagador.
3. **B13:** Master e Administrador reabrem o dia de hoje, com motivo e log do resumo anterior.
4. **B56:** prêmio só é pago com o sorteio encerrado, exceto instantâneo.
5. **B56:** sem estorno; resultado com prêmio pago continua bloqueado.
6. **B66:** comprovante não é imutável; valor e data são fixos, nomes seguem o cadastro.

Regra completa em [dominio.md](../../product-specs/dominio.md), seção "Caixa e prêmio pago".

O "estorno repetido" do aceite do passo 2 não se aplica (decisão 5). No lugar: reabertura repetida e pagamento repetido.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-26 — Decisões registradas. Testes novos em `tests/integration/dt-financeiro.test.php`, vistos falhar antes do código.
- 2026-12-26 — Regra única de pagador (`PagamentoPremio::SQL_PAGADOR`) nos quatro cálculos; migration
  `2026-12-26_mov_jb_sorteio_pagador_idx`. Amostra conciliada: vendedor A 27,05, vendedor B 30,02, BANCA 4,03.
- 2026-12-26 — Desvio pequeno: como o prêmio sai do caixa de quem paga, `pagar` confere também o dia fechado do pagador. O dia
  fechado do vendedor do bilhete continua recusando, inclusive no painel.
- 2026-12-26 — App: `aguarda_encerramento` na tela de pagamento e aviso de dia reaberto na reimpressão.
- 2026-12-26 — Teste real no painel (Playwright) e no REST com registros próprios no banco de dev, removidos no fim. Achado e
  corrigido: o combo "Prêmio pago por" voltava ao padrão depois da busca. Aparelho não testado (B94).
- 2026-12-26 — Codex, 2 rodadas. Corrigidos: log na mesma transação da reabertura, confirmação amarrada ao fechamento visto,
  aviso de item de sorteio aberto no painel, reimpressão no app e docs. Descartados: CSRF (geral do painel, B93); vínculo
  usuário-vendedor retroativo (o cadastro nunca religa usuário existente); colisão de `MAX(id)` no log (rara, desfaz tudo
  e basta repetir); dois fechamentos no mesmo segundo (exige fechar, reabrir e fechar em 1 s); item vencido selecionado no
  painel com outro a pagar (já era assim, e o total é mostrado).
