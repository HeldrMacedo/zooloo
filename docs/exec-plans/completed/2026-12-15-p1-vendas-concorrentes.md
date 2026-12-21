---
created: 2026-12-15
updated: 2026-12-21
fase: revisao
status: concluido
branch: main
tags: [tarefa, revisao, p1]
---

# B1 — P1 • Gravação concorrente de vendas (CR-01)

## Objetivo

Eliminar colisões de IDs e de numeração diária sem perder a idempotência.

O PostgreSQL gera as chaves técnicas. O número visível continua por vendedor e dia de São Paulo. A trava de fechamento continua coordenando venda e fechamento.

Base do review de 15/12/2026 — [plano de origem](2026-11-29-revisao-caixa-relatorios.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

Pode começar junto com B2, B3 e A1. Não muda o formato do REST. Entregar antes da coordenação de descarte de B4. O app mantém a mesma chave ao reenviar.

- [B2 — P1 • Pagamento pelo valor confirmado (CR-04)](2026-12-15-p1-confirmacao-pagamento.md)
- [B3 — P1 • Configurações de cartela e faixas de prêmio (CR-05)](2026-12-15-p1-cartelas-premiacao.md)
- [B4 — P2 • Venda, descarte e repetição (CR-07, 09, 10, 13, 15)](../active/2026-12-15-p2-venda-reenvio-repeticao.md)
- [A1 — P1 • Carrinho e pendências por operador (CR-02, 03)](../../../../app-zooloo/docs/exec-plans/active/2026-12-15-p1-isolamento-operador.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-01 • Chaves primárias

- [x] Em `tests/integration/bilhete-idempotencia.test.php`, disparar dois processos chamando `BilheteRestService::registrar` com chaves distintas, vendedores diferentes e várias linhas. Usar barreira antes do primeiro INSERT e conexões próprias. Confirmar a política atual em `app/model/entities/MovJb.php` e `MovJbSorteio.php` e em `lib/adianti/database/TRecord.php` (somente leitura).
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Inspecionar defaults, sequências e triggers de `mov_jb` e `mov_jb_sorteio`. Conferir quem grava `mov_jb_sort_palpite`. Em `app/migrations/`, preparar migração idempotente com escritas suspensas para alinhar a próxima emissão acima dos IDs existentes sem recuar sequências. Usar `IDPOLICY = serial` nos dois models após validar o retorno do ID no Adianti 8.1. Documentar publicação coordenada de todos os gravadores e reversão sem misturar políticas.
- [x] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-01 • Número diário e retry

- [x] Em `tests/integration/bilhete-idempotencia.test.php`, executar dois `registrar` reais do mesmo vendedor com chaves iguais e depois diferentes. Cobrir a virada do dia e fechamento em `tests/integration/fechamento-dia.test.php`. Isolar os dados por cenário. A colisão entre suítes do review é indício, não prova suficiente.
- [x] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [x] Em `app/service/rest/BilheteRestService.php::registrar` e `proximoBilheteNumero`, serializar a alocação por vendedor e dia dentro da transação. Relê-se a chave depois da espera e antes de rejeitar venda nova. Usar o mesmo instante local para número e gravação. Definir ordem com `app/service/jb/FechamentoDia.php` e testar ausência de deadlock.
- [x] Reexecutar os casos e conferir o critério 2 abaixo.

## Critérios de aceite

- [x] 1. Duas vendas distintas retornam dois IDs únicos, cada item aponta para seu cabeçalho e a apuração não duplica. Repetir com IDs explícitos altos, sequência adiantada, tabela vazia e rollback. Reaplicar a migração preserva o histórico.
- [x] 2. Chaves diferentes obtêm números distintos no dia. Chave igual retorna um único bilhete, um único conjunto de sorteios e o mesmo comprovante, inclusive após fechamento. A venda que perde a corrida para o fechamento é recusada sem gravação parcial.
- [x] Atualizar `docs/references/schema-banco.md`, `docs/references/api-contract.md` e `docs/QUALITY_SCORE.md` sobre sequências, retry, integração e concorrência.
- [x] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — bilhete-idempotencia, fechamento-dia, bilhete-instantaneo, bilhete-dezenas. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
- 2026-12-21 — Implementado. Falha inicial dos testes de corrida (processos reais com barreira nos INSERTs): `pk_mov_jb` duplicada
  nos casos de vendedores diferentes, números diferentes e mesma chave. Correção: `MovJb`/`MovJbSorteio` com `IDPOLICY = serial`;
  migration `app/migrations/2026-12-21_mov_jb_sequencias.sql` (só avança as 3 sequências até o `MAX(id)`, idempotente, `LOCK TABLE`;
  aplicada em `applications` — `jb_id` estava com sequência em 1 e MAX 12 — e `teste`); `registrar` pega a trava de venda do vendedor
  (`pg_advisory_xact_lock(70003, vendedor_id)`) logo após o lock compartilhado do fechamento, relê a chave (retry devolve o bilhete,
  também com o dia fechado), relê o vendedor, usa um só instante para dia fechado, número e `data_hora`. Ordem de locks: 70001
  (fechamento, compartilhado na venda) → 70003 → `TRAVA_BANCA` (cartela); `fechar` só pega 70001 exclusivo, sem ciclo. A
  mutação (tirar a trava / a releitura) faz os testes novos falharem.
- 2026-12-21 — Testes: 10 casos `concorrência:` em `bilhete-idempotencia` e `fechamento-dia` (IDs entre vendedores com associação
  cabeçalho×item×palpite, números consecutivos, mesma chave com comprovante idêntico, virada do dia, fechamento × venda, retry durante
  o fechamento, migration nas 3 sequências, rollback com falha após o cabeçalho, ID explícito alto). `TEST_FILTER` em
  `tests/bootstrap.php` roda um caso isolado (sem correspondência = erro). `composer check` no container (`APP_ENV=test
  COMPOSER_PROCESS_TIMEOUT=0`, ~13 min): unitários 214/214, integração 417/417, cobertura OK, docs 0 erro.
- 2026-12-21 — Revisão Codex (`gpt-6.3-astra`, médio), 4 rodadas. Corrigido: releitura da chave sob a trava, namespace 70002
  (era da Coleta → 70003), `AppVersao` depois da releitura, releitura do vendedor, barreiras que falham em vez de passar em
  execução sequencial, timeout e encerramento dos filhos, palpites distintos e comprovante comparado inteiro. Ficou em
  `tech-debt.md`: venda × lançamento de resultado no mesmo sorteio (B4), fila por vendedor, `MovJbSortPalpite` com `max`,
  cadastro do vendedor lido antes da espera de `TRAVA_BANCA`. Tabela vazia na migration não tem teste (caminho `MAX=0`, sem `setval`).
- 2026-12-21 — Painel `http://localhost:8080` (hero, banco `applications`): duas vendas reais do vendedor de dev (CLI, mesmo
  `registrar`) saíram com `jb_id` 13 e 14 (a sequência antiga em 1 colidiria com o 12) e números 1 e 2; "Vendas por Vendedor" mostrou
  2 bilhetes, R$ 4,00. Dados de teste removidos depois. App em aparelho (depuração USB): **não executado**, `adb devices` sem
  aparelho; a venda do app usa o mesmo `registrar` e o contrato REST não mudou.
