---
created: 2026-12-15
updated: 2026-12-15
fase: revisao
status: em-andamento
branch: main
tags: [tarefa, revisao, p2]
---

# B4 — P2 • Venda, descarte e repetição (CR-07, 09, 10, 13, 15)

## Objetivo

Preservar o efeito de cada venda quando há timeout, repetição ou recusa de negócio.

O servidor decide o estado de cada chave e reconstrói a aposta com dados persistidos. O app exibe os resultados e pede confirmação quando a reconstrução exata for impossível.

Base do review de 15/12/2026 — [plano de origem](../completed/2026-12-07-app-venda-validacoes.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

CR-07 depende da coordenação de B1. Especificar os contratos abaixo antes da integração A3. CR-13 depende de decisão comercial com base no app-base. Os demais itens podem avançar separadamente.

- [B1 — P1 • Gravação concorrente de vendas (CR-01)](../completed/2026-12-15-p1-vendas-concorrentes.md)
- [A3 — P2 • Pendência, repetição e validação (CR-07, 08, 09, 10, 13, 15)](../../../../app-zooloo/docs/exec-plans/active/2026-12-15-p2-recuperacao-repeticao.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-07 • Descarte conclusivo

- [ ] Em `tests/integration/bilhete-idempotencia.test.php`, sincronizar duas conexões em ambas as ordens de registrar e descartar. Cobrir queda da resposta, reenvio de descarte e a mesma chave de outro vendedor.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Propor `BilheteRestService::resolverPendencia` com `chave_idempotencia` plana e resposta `estado` igual a `confirmada` com `bilhete` ou `descartada`. Serializar por vendedor e chave com `registrar`. Persistir o descarte em migração de `app/migrations/` e impedir gravação tardia. Manter `porChave` somente leitura. Cadastrar em `app/service/rest/RestEndpoints.php`.
- [ ] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-09 e CR-10 • Identidade e valor

- [ ] Em `tests/integration/bilhete-repetir.test.php`, testar dois itens iguais na mesma extração e replicados em duas, dois instantâneos iguais, Por Cada, cartela e total de R$ 10 dividido por três palpites. Conferir nova venda com a mesma seleção contra o original.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Em `app/service/rest/BilheteRestService.php::repetir` substituir deduplicação global por identificação da ocorrência original. Avaliar persistência de origem, valor exato e rateio no registro por migração. Conservar o contrato de escolha de novas extrações. Para histórico ambíguo, propor `avisos` na resposta e exigir revisão no app quando não houver reconstrução fiel. Não inventar precisão perdida.
- [ ] Reexecutar os casos e conferir o critério 2 abaixo.

### 3. CR-13 e CR-15 • Validações

- [ ] Em `tests/integration/bilhete-palpite-jb.test.php` e `bilhete-validar.test.php`, cobrir valores e quantidades nas fronteiras, mudança da extração entre validar e registrar e venda acima do limite com debug desligado.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Confrontar `JogoPremioActivity.java:192–194,478–513` com `app/service/rest/ModalidadeRestService.php` e `BilheteRestService.php`. Registrar quais limites mínimos/máximos se aplicam. Se aprovados, expor parâmetros opcionais e validar no servidor. Se descartados, documentar motivo e preservar a grade já decidida. Converter apenas rejeições previstas em `BusinessException`.
- [ ] Reexecutar os casos e conferir o critério 3 abaixo.

## Critérios de aceite

- [ ] 1. Somente um desfecho vence. Descarte repetido é estável. Erro ou timeout não permite concluir ausência. Nenhum cliente novo apaga a pendência por um `null` de `porChave`.
- [ ] 2. Duas ocorrências voltam duas vezes, cópias de extrações distintas não multiplicam o carrinho e instantâneos permanecem independentes. Comparar totais e base da premiação em centavos. Diferença inevitável em histórico é informada antes do novo envio.
- [ ] 3. A3 recebe a decisão de cada limite. Com debug desligado, falha operacional retorna 422 legível. Erro técnico continua genérico. `validar` e `registrar` aplicam a mesma regra e não gravam em caso de recusa.
- [ ] Atualizar `docs/references/api-contract.md`, `docs/references/schema-banco.md` e o espelho do app. Registrar limites e arredondamento em `docs/product-specs/dominio.md`.
- [ ] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — bilhete-idempotencia, bilhete-repetir, bilhete-palpite-jb, bilhete-validar. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
