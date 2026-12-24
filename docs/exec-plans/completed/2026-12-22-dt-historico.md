---
created: 2026-12-22
updated: 2026-12-23
status: concluido
branch: main
tags: [divida-tecnica, p1]
---

# Auditoria dos bilhetes anteriores a 24/10/2026

## Objetivo

Somente diagnóstico até confirmar dados reais e autorização de correção. Usar cópia isolada e reconciliação financeira.

**Arquivos e pontos de intervenção** — app/migrations/, scripts/, ApostaValorCalculator e triggers de mov_jb_sorteio.

## Desfecho

Encerrado sem correção. Decisão de Helder Macedo em 2026-12-23: os 4 bilhetes anteriores ao corte são
todos de teste. Nenhum dado, schema ou código foi alterado.

## Passos e critérios de aceite

### 1. B62

- [x] Listar os afetados por data e expansão, separar testes, pagos e abertos, e simular sem escrita
      `valor_palpites` e `previsao_premio` antes e depois. Feito por consulta no banco `applications`.
- **Dispensado:** ensaio de MC, MI, uma e várias colocações, com reconciliação, backup restaurável e
  segunda execução. Só era exigido antes de propor intervenção, e não haverá intervenção.

## Resultado e evidências

Antes de 24/10/2026 há 4 bilhetes com 7 itens; 3 itens estão afetados, todos nas colocações 1 a 5.
Não há MC, MI nem outro jogo expandido no período.

| Bilhete / item | Data | Jogo | `valor_palpites` | `previsao_premio` | Situação |
|---|---|---|---|---|---|
| 1 / 1 | 30/08/2026 | M | 1,00 (correto 0,20) | 4000 (correto 800) | marcado como pago, R$ 4.000 |
| 3 / 5 | 23/10/2026 | M | 1,00 (correto 0,20) | 4000 (correto 800) | aberto |
| 4 / 7 | 23/10/2026 | MBP | 2,00 (correto 0,40) | 400 (sem mudança) | aberto |

Se aparecer uma base real com esse problema:

- Em MBP (jogo 28), previsão e prêmio usam o total do bilhete, não `valor_palpites`.
- O `UPDATE` de `valor_palpites` apaga e recria `mov_jb_sort_palpite`, perdendo ganhadores e
  pagamentos registrados ali. Itens pagos não podem ser corrigidos assim.
- O cálculo novo foi commitado em 02/11/2026 (`05904a2`). O corte deve ser a data de implantação
  em cada ambiente, não 24/10. No banco local não há bilhetes entre 24/10 e 14/11.

## Verificação e encerramento

- [x] Decisão registrada com responsável e data.
- [x] `composer docs:check`. `composer check` completo não se aplica: só documentação mudou.
- [x] B62 removido da [dívida técnica](../tech-debt.md) e índice atualizado.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica.
- 2026-12-23 — Diagnóstico somente leitura concluído e B62 encerrado sem correção.
