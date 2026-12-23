---
created: 2026-12-22
updated: 2026-12-23
status: concluido
branch: main (sem commit)
tags: [divida-tecnica, p0]
---

# Venda, resultado e autorização de pagamento

## Objetivo

Usar duas conexões e barreiras do harness cc_vender_em_paralelo. Coordenar ordem de travas com dt-pendencia e dt-cartelas.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/service/jb/ResultadoGravacao.php, app/service/jb/PagamentoPremio.php, tests/integration/bilhete-idempotencia.test.php.

## Passos e critérios de aceite

### 1. B70

- [x] No registrar, travar sorteios distintos em ordem de sorteio_id com FOR SHARE antes da validação definitiva e manter até commit. Conferir ordem frente a FOR NO KEY UPDATE do resultado.
- [x] **Aceite** — Forçar as duas ordens e uma venda com IDs invertidos. Venda anterior participa da apuração. Encerramento anterior recusa a venda sem item órfão.

### 2. B67

- [x] Em PagamentoPremio::pagar reconhecer reenvio primeiro. Para novo pagamento mobile reler e proteger pode_pagar dentro da transação após esperar pelo bilhete. Preservar a regra do painel.
- [x] **Aceite** — Revogar em outra conexão durante a espera. Novo pagamento não movimenta caixa. Reenvio legítimo devolve o pagamento original e painel mantém permissão própria.

### 3. B71

- [x] Definir quando desativação e redução de limite passam a valer. Se valerem após espera por TRAVA_BANCA, reler vendedor sob FOR SHARE após as travas e revalidar vínculo e limite.
- [x] **Aceite** — Pausar venda durante edição de cartela e mudar o cadastro em paralelo. Conferir decisão documentada, ausência de deadlock e próxima venda.

## Decisões (dono do produto, 2026-12-23)

- **B71, vale na hora:** desativação e redução de limite atingem a venda que ainda espera. Depois da espera,
  quem salva o cadastro aguarda a venda terminar.
- **B70, recusar:** sorteio com números lançados não vende nem aparece no app, mesmo ainda aberto. Limpar o
  resultado libera de novo. Regra única em `SorteioDisponibilidade`.

## Divergências do plano

- **Ordem das travas da venda:** fechamento (70001), vendas do vendedor (70003), cartelas (`TRAVA_BANCA`),
  sorteios por `sorteio_id`, vendedor. O reenvio e o descarte são reconhecidos antes das três últimas.
- **`Extracao::onBeforeStore`** trava os sorteios abertos em ordem de id: a edição da extração os atualiza e
  poderia cruzar com a venda de vários sorteios.
- **`ResultadoGravacao::travarItens`** trava os itens em ordem também no primeiro lançamento: sem isso havia
  deadlock real com o pagamento (reproduzido no teste).
- **`SorteioDisponibilidade`** usa `statement_timestamp()`: `NOW()` é o início da transação e aceitava a venda
  que esperou até depois da hora limite.
- **`PagamentoPremio::pagar`** recebe `$exigir_permissao` no lugar de `$pode_pagar`; dois testes existentes
  trocaram o argumento por causa do novo significado, sem mudar o que conferem.
- **`fx_com_relogio`** (relógio falso dos testes) passou a parar também `statement_timestamp()`. A suíte completa
  acusou a falta: o teste da hora limite só controlava `now()`. Nenhuma asserção mudou.
- **Painel testado no navegador embutido:** o MCP hero bloqueia ações nesse endereço.
- Sem migration e sem mudança de formato REST.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-23 — B70, B67 e B71 implementados com teste antes do código: 11 testes em
  `tests/integration/concorrencia-travas.test.php` (processos reais e barreiras) e um em
  `sorteio-disponibilidade.test.php`.
- 2026-12-23 — REST no banco de dev, com vendedor e extração de teste (removidos no fim): venda com ids
  invertidos vendeu; sorteio encerrado durante a espera deu 422 sem item; limite reduzido e vendedor
  desativado durante a espera recusaram e, restaurados, venderam; `pode_pagar` revogado durante a espera deu
  422 sem pagar; o reenvio devolveu o comprovante original.
- 2026-12-23 — Painel: lançar resultado, pagar prêmio de vendedor sem `pode_pagar`, recusar a limpeza de
  resultado com prêmio pago e mudar a hora da extração (propagada aos sorteios abertos).
- 2026-12-23 — Codex, 3 rodadas: 8 apontamentos corrigidos e 2 descartados com justificativa aceita na última
  (venda de sorteio ainda não confirmado no banco, que exige adivinhar o id; e contagem de sessões do teste,
  protegida pela trava da suíte).
- 2026-12-23 — **NÃO TESTADO** no aparelho: o terminal dele pertence a outro vendedor e usá-lo exigiria
  alterar um cadastro existente. Pendência B83 na dívida técnica.
- 2026-12-23 — `composer check` final: exit 0, 721 testes passaram, nenhuma falha.
