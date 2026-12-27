---
created: 2026-12-22
updated: 2026-12-26
status: concluido
branch: codex/dt-desempenho
tags: [divida-tecnica, p2]
---

# Contenção de vendas e geração de IDs

## Objetivo

Medir após dt-concorrencia em banco isolado. Mudanças condicionadas à evidência de gargalo ou novo escritor.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/model/entities/MovJbSortPalpite.php, tests/integration/bilhete-idempotencia.test.php.

## Passos e critérios de aceite

### 1. B19 · B68

- [x] Medir espera e duração por vendedor e trava global do instantâneo com dois terminais, vendedores distintos e 100 tentativas. Comparar contador diário e unicidade com retry após auditar números antigos.
- [x] **Aceite** — Registrar p95, erros e números repetidos. Recusar otimização que quebre limite agregado diário, numeração ou idempotência.

### 2. B69

- [x] Rastrear escritas do model. Enquanto for leitura, registrar condição de revisão. Antes de habilitar escrita alinhar IDPOLICY com a sequência da trigger.
- [x] **Aceite** — Intercalar inserções por model e trigger no teste, sem colisão nem cálculo por máximo.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Resultado

### Medição (B19, B68)

Banco `teste` (PostgreSQL 15), 2026-12-26. Um processo PHP por terminal chamando `BilheteRestService::registrar` em
sequência, sem pausa entre vendas, com largada conjunta: 100 vendas por cenário e três rodadas. Tempos em ms, faixa das
três rodadas. "Espera" é o tempo parado na trava. Nenhum erro nem número repetido, salvo onde indicado.

| Cenário | p95 da venda | p95 da espera |
|---|---|---|
| Bicho, 1 terminal | 64–128 | 0,2 |
| Bicho, mesmo vendedor, 2 terminais (atual) | 67–80 | 11–17 |
| Bicho, vendedores distintos | 60–71 | 0,2 |
| Bicho, mesmo vendedor, contador por dia | 57–72 | 6–11 |
| Bicho, mesmo vendedor, índice único com retry | 85–101 | 50 a 81 vendas refeitas em cada 100 |
| Bicho, mesmo vendedor, sem trava (controle) | 64–71 | 49 números repetidos em 100 |
| Instantâneo, 1 terminal | 102–115 | 0,2 |
| Instantâneo, mesmo vendedor, 2 terminais | 184–273 | 65–109 (trava do vendedor) |
| Instantâneo, vendedores distintos, mesmo jogo | 103–187 | 8–46 (trava global) |
| Instantâneo, vendedores distintos, jogos diferentes | 101–109 | 10–18 (trava global) |
| O mesmo, com trava por jogo | 101–112 | 0,3 |

**Pior caso do instantâneo:** 99 dezenas do 1º ao 5º com o prêmio acima do teto gastam os 100 sorteios. Foram 10 vendas
recusadas, com mediana de 8,5 s cada. Uma venda comum de outro vendedor, em outro jogo, esperou até 8,6 s.

**Volume real:** no `jb`, 41.339 bilhetes: pico de 4 vendas por minuto na banca, 3 por vendedor e 184 por dia. Dois terminais
do mesmo vendedor fizeram de 8 a 35 vendas por segundo na medição.

**Números antigos:** nenhum repetido por vendedor e dia no `jb` nem no `applications` (40 bilhetes). Produção não foi consultada.

**Limites da medição:** chamada direta ao serviço (sem HTTP nem rede), banco quase vazio (até 1.550 instantâneos no dia) e máquina
de desenvolvimento.

### Decisões (2026-12-26)

Responsável: Helder Macedo, que confirmou em 2026-12-26 a proposta feita na execução do plano.

- **B68, manter a trava por vendedor.** O contador reduz a espera em poucos milissegundos e o índice com retry refaz mais da metade
  das vendas. A trava também ordena a releitura da chave, o descarte (`resolverPendencia`) e a cobrança Pix; tirá-la só da
  numeração não a dispensaria.
- **B19, manter a trava global.** A trava por jogo preservaria a soma diária, que é por jogo, mas não reduziu o p95 da venda e
  exigiria ordenar as travas: dois bilhetes com os mesmos dois jogos em ordem inversa poderiam travar um ao outro.
- **Rever** se o p95 da espera passar de 500 ms ou a banca passar de 5 vendas por segundo. O pior caso segue na dívida (B98).
- **B69, `MovJbSortPalpite` usa `serial`.** Nenhum código de produção grava pelo model, mas o padrão agora é o da trigger.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-26 — B69: o teste que intercala model e trigger falhou com `max` (chave primária duplicada na trigger) e passou com `serial`.
- 2026-12-26 — B19/B68: medição feita, alternativas recusadas e regra mantida. Novo teste com dois processos confere que vendas
  instantâneas simultâneas não passam do limite somado do dia. Sem mudança de schema nem de contrato REST.
- 2026-12-26 — Dev: seis vendas instantâneas por dois terminais do mesmo vendedor, em pares simultâneos, saíram com números 2 a 7;
  o reenvio devolveu o mesmo bilhete e a Consulta de Vendas mostrou os seis. Dados de teste removidos. App no aparelho: não
  executado, porque o contrato e o código do app não mudaram.
- 2026-12-26 — Revisão Codex (`gpt-6.3-astra`, médio), 2 rodadas: corrigidas a ordem de limpeza do teste do B19 e a falta do
  responsável nas decisões; segunda rodada sem apontamentos. `composer check`: lint, PHPStan, 612 testes e cobertura verdes; `docs:check` parou no link para
  este plano, ainda não movido, e passou depois da mudança. Os dois testes novos e os demais de concorrência e
  idempotência foram repetidos depois da correção do Codex.
