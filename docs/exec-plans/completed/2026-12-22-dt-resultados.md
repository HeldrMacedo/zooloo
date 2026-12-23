---
created: 2026-12-22
updated: 2026-12-23
status: concluido
branch: main (sem commit)
tags: [divida-tecnica, p0]
---

# Integridade do sorteio e data operacional

## Objetivo

Para alterar funções SQL usar dt-schema. Separar correções de tela da migration.

**Arquivos e pontos de intervenção** — app/control/relatorio/VendasPorSorteioList.php, app/control/resultado/ResultadoForm.php, app/control/resultado/ResultadoList.php, app/migrations/.

## Passos e critérios de aceite

### 1. B57 · B59

- [x] Em onSalvarData condicionar gravação a situacao A dentro da transação e conferir linhas afetadas. Corrigir controlFieldsAccess para btn_salvar, btn_limpar e btn_encerrar.
- [x] **Aceite** — Com sorteio fechado, ação direta e fechamento concorrente preservam data e prazo. Botões somem e o aberto autorizado continua editável.

### 2. B28

- [x] Usar dia de America/Sao_Paulo em ResultadoList e nas fixtures dependentes da data. Localizar demais CURRENT_DATE relevantes em caixa, coleta, fechamento e dezenas.
- [x] **Aceite** — Com banco UTC testar 20h59, 21h01, 23h59 e 00h01 de Brasília e virada do mês. Só meia-noite local muda o dia.

### 3. B58

- [x] Identificar as três funções de apuração e zerar ganhou_premio_total junto das colocações ao reapurar. Comparar migração com funções exportadas.
- [x] **Aceite** — Em sorteio sem pagamento mudar ganhador para perdedor, conferir zero e repetir apuração. Preservar bloqueio quando já pago.

## Divergências do plano

- **B57 já estava corrigido** pela CR-11 (2026-12-21): `onSalvarData` trava o sorteio, exige `situacao = 'A'` e
  confere a linha alterada, com testes de ação direta e de encerramento concorrente. Nada mudou no código; o
  item só não tinha saído da dívida.
- **B59 no servidor:** os botões saem ocultos do PHP, sem JavaScript. O seletor por nome esconderia também o
  "Limpar" da busca da `ResultadoList`, que fica na mesma página. "Encerrar" só aparece com números salvos.
- **B28, demais usos:** caixa, coleta e fechamento gravam e consultam pela data do PHP (Brasília). Os `DEFAULT
  CURRENT_DATE` de `mov_caixa.data` e `mov_caixa_lancamentos.data` ficam: todo `INSERT` informa a data. As
  falhas noturnas vinham das fixtures, que gravavam `mov_jb.data_hora` com o `now()` em UTC.
- **`dezenas: recusa Milhar`**, citado em B28, não falhou na simulação da noite, nem com o código antigo.
- **B58 não corrige linhas antigas** (2 em `applications`): ninguém lê a coluna e a próxima apuração acerta.
- `func_trg_mv_sorteio_ANTIGO` e `func_trg_mv_sorteio_bilhetinho` não têm trigger e ficaram como estavam.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-23 — Testes novos falharam no código antigo e passaram no novo: botões, combo às 20h59, 21h01, 23h59 e
  00h01 na virada de janeiro para fevereiro, e prêmio zerado e reapurado nas quatro bancas.
- 2026-12-23 — Noite simulada com a suíte de integração inteira e o banco já no dia seguinte
  (`PGTZ=Pacific/Kiritimati php tests/integration/run.php`): antes, 8 falhas em caixa, coleta e fechamento;
  depois, 496 de 496.
- 2026-12-23 — Migration aplicada duas vezes em `teste` e `applications`. `schema.sql` mudou só nas três linhas.
- 2026-12-23 — Painel (MCP hero, registros de teste já apagados): aberto sem e com números, salvar, trocar
  ganhador por perdedor (prêmio de 4000 para 0), encerrar, ação direta recusada em resultado e data, corrigir,
  recusa com prêmio pago e remarcação do sorteio aberto.
- 2026-12-23 — Revisão Codex (gpt-6.3-astra, médio), rodada 1: um achado baixo, corrigido (o teste aceitava prêmio
  nulo como zero). Rodada 2: um achado baixo, corrigido (migration fora da lista de ausentes do seed).
- 2026-12-23 — `composer check` verde: lint, PHPStan, 227 unitários, 496 de integração, cobertura e docs.
