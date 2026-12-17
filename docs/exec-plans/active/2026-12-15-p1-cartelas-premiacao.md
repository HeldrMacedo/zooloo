---
created: 2026-12-15
updated: 2026-12-15
fase: revisao
status: em-andamento
branch: main
tags: [tarefa, revisao, p1]
---

# B3 — P1 • Configurações de cartela e faixas de prêmio (CR-05)

## Objetivo

Impedir configurações sem chance de prêmio ou com prêmio garantido segundo as regras efetivas.

A validação pertence ao backend e usa as faixas pagas pelas triggers. As telas de cadastro e a venda devem concordar com o universo real do sorteio.

Base do review de 15/12/2026 — [plano de origem](../completed/2026-12-07-auditoria-extracao-modalidade.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

Independente de B1 e B2. Conferir com o negócio o tratamento de grades diferentes e de modalidades já vendidas antes de restringir dados. A3 valida as mensagens. Nenhum cálculo de prêmio novo no app.

- [B1 — P1 • Gravação concorrente de vendas (CR-01)](2026-12-15-p1-vendas-concorrentes.md)
- [B2 — P1 • Pagamento pelo valor confirmado (CR-04)](2026-12-15-p1-confirmacao-pagamento.md)
- [A3 — P2 • Pendência, repetição e validação (CR-07, 08, 09, 10, 13, 15)](../../../../app-zooloo/docs/exec-plans/active/2026-12-15-p2-recuperacao-repeticao.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-05 • Faixas possíveis

- [ ] Em `tests/cartela-dezenas.test.php` e `tests/integration/modalidade-form.test.php`, criar casos de Quininha, Seninha e Lotinha com faixas zeradas, somente uma faixa paga, grade menor que o sorteio e grades diferentes na banca. Confrontar `app/migrations/2026-12-07_triggers_loterias.sql` e `Modalidade::gradeDaBanca` com os resultados esperados.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Em `app/service/jb/CartelaDezenas.php` e `app/model/entities/Modalidade.php`, determinar as quantidades de acertos possíveis de `max(0, marcadas + sorteadas − universo)` a `min(marcadas, sorteadas)`. Aplicar as condições e precedência reais da trigger a cada faixa. Exigir ao menos um resultado pagável e um sem prêmio. Preservar restrições de grade, armazenamento e quantidade. Verificar por enumeração em grades pequenas.
- [ ] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-05 • Cadastros e dados antigos

- [ ] Em `tests/integration/bilhete-dezenas.test.php` e `resultado-loterias.test.php`, preparar modalidade histórica incompatível, venda anterior e edição que altera a maior grade. Verificar efeitos nas demais modalidades e em sorteios abertos.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Aplicar a regra nos três forms em `app/control/{quininha,seninha,lotinha}/` e em `app/service/rest/BilheteRestService.php::prepararJogo` para `validar` e `registrar`. Gerar diagnóstico somente leitura das configurações incompatíveis antes de ativar bloqueios. Definir transição para apostas em aberto, sem modificar prêmios já registrados.
- [ ] Reexecutar os casos e conferir o critério 2 abaixo.

## Critérios de aceite

- [ ] 1. Quininha de 3 marcadas com terno desativado é rejeitada. Grade 6, cinco marcadas e cinco sorteadas com quina e quadra pagas é rejeitada. Configurações válidas continuam vendáveis. Testar limites 67 e 68 e grade insuficiente para sorteio distinto.
- [ ] 2. Cadastro, pré-validação e venda concordam. Mensagem identifica a restrição. Edição da grade não invalida silenciosamente outras modalidades. Nenhuma correção retroativa automática de bilhetes.
- [ ] Revisar `docs/product-specs/dominio.md` e `docs/references/schema-banco.md` com a faixa efetiva, tratamento de grades e procedimento de diagnóstico.
- [ ] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — modalidade-form, bilhete-dezenas, resultado-loterias. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
