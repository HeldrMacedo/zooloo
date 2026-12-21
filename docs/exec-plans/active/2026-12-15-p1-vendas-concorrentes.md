---
created: 2026-12-15
updated: 2026-12-15
fase: revisao
status: em-andamento
branch: main
tags: [tarefa, revisao, p1]
---

# B1 — P1 • Gravação concorrente de vendas (CR-01)

## Objetivo

Eliminar colisões de IDs e de numeração diária sem perder a idempotência.

O PostgreSQL gera as chaves técnicas. O número visível continua por vendedor e dia de São Paulo. A trava de fechamento continua coordenando venda e fechamento.

Base do review de 15/12/2026 — [plano de origem](../completed/2026-11-29-revisao-caixa-relatorios.md) e [princípios do projeto](../../design-docs/golden-principles.md).
PHP 8.2, Adianti 8.1 e PostgreSQL 15. Transações em `permission` com rollback em erro. Testar apenas no banco `teste` com `APP_ENV=test`.

## Dependências e ordem de entrega

Pode começar junto com B2, B3 e A1. Não muda o formato do REST. Entregar antes da coordenação de descarte de B4. O app mantém a mesma chave ao reenviar.

- [B2 — P1 • Pagamento pelo valor confirmado (CR-04)](../completed/2026-12-15-p1-confirmacao-pagamento.md)
- [B3 — P1 • Configurações de cartela e faixas de prêmio (CR-05)](../completed/2026-12-15-p1-cartelas-premiacao.md)
- [B4 — P2 • Venda, descarte e repetição (CR-07, 09, 10, 13, 15)](2026-12-15-p2-venda-reenvio-repeticao.md)
- [A1 — P1 • Carrinho e pendências por operador (CR-02, 03)](../../../../app-zooloo/docs/exec-plans/active/2026-12-15-p1-isolamento-operador.md)

Contratos descritos aqui são propostas. Para cada mudança, o backend define o contrato e os testes antes da adoção no app. Sincronizar `zooloo/docs/references/api-contract.md` e `app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.

## Passos e testes

### 1. CR-01 • Chaves primárias

- [ ] Em `tests/integration/bilhete-idempotencia.test.php`, disparar dois processos chamando `BilheteRestService::registrar` com chaves distintas, vendedores diferentes e várias linhas. Usar barreira antes do primeiro INSERT e conexões próprias. Confirmar a política atual em `app/model/entities/MovJb.php` e `MovJbSorteio.php` e em `lib/adianti/database/TRecord.php` (somente leitura).
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Inspecionar defaults, sequências e triggers de `mov_jb` e `mov_jb_sorteio`. Conferir quem grava `mov_jb_sort_palpite`. Em `app/migrations/`, preparar migração idempotente com escritas suspensas para alinhar a próxima emissão acima dos IDs existentes sem recuar sequências. Usar `IDPOLICY = serial` nos dois models após validar o retorno do ID no Adianti 8.1. Documentar publicação coordenada de todos os gravadores e reversão sem misturar políticas.
- [ ] Reexecutar os casos e conferir o critério 1 abaixo.

### 2. CR-01 • Número diário e retry

- [ ] Em `tests/integration/bilhete-idempotencia.test.php`, executar dois `registrar` reais do mesmo vendedor com chaves iguais e depois diferentes. Cobrir a virada do dia e fechamento em `tests/integration/fechamento-dia.test.php`. Isolar os dados por cenário. A colisão entre suítes do review é indício, não prova suficiente.
- [ ] Executar os casos novos isoladamente e registrar a falha inicial ou o comportamento já correto.
- [ ] Em `app/service/rest/BilheteRestService.php::registrar` e `proximoBilheteNumero`, serializar a alocação por vendedor e dia dentro da transação. Relê-se a chave depois da espera e antes de rejeitar venda nova. Usar o mesmo instante local para número e gravação. Definir ordem com `app/service/jb/FechamentoDia.php` e testar ausência de deadlock.
- [ ] Reexecutar os casos e conferir o critério 2 abaixo.

## Critérios de aceite

- [ ] 1. Duas vendas distintas retornam dois IDs únicos, cada item aponta para seu cabeçalho e a apuração não duplica. Repetir com IDs explícitos altos, sequência adiantada, tabela vazia e rollback. Reaplicar a migração preserva o histórico.
- [ ] 2. Chaves diferentes obtêm números distintos no dia. Chave igual retorna um único bilhete, um único conjunto de sorteios e o mesmo comprovante, inclusive após fechamento. A venda que perde a corrida para o fechamento é recusada sem gravação parcial.
- [ ] Atualizar `docs/references/schema-banco.md`, `docs/references/api-contract.md` e `docs/QUALITY_SCORE.md` sobre sequências, retry, integração e concorrência.
- [ ] `composer check` verde no container, inclusive cobertura. Documentar em `docs/references/schema-banco.md` qualquer migração criada. Registrar evidências no log, reconciliar `docs/exec-plans/tech-debt.md` e atualizar índices ao mover para `completed/`. Atualizar também links dos planos relacionados.

## Validação

Suítes de referência em `tests/integration/` (sufixo `.test.php`) — bilhete-idempotencia, fechamento-dia, bilhete-instantaneo, bilhete-dezenas. Executar em série, sem outra suíte no mesmo banco. Dentro de cada teste de corrida usar conexões independentes com espera limitada e limpeza em `finally`.

```sh
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test composer test"
docker exec -i applications_www sh -lc "cd /var/www/html && APP_ENV=test COMPOSER_PROCESS_TIMEOUT=0 composer check"
```

O segundo comando inclui integração e cobertura. Registrar duração e qualquer timeout. Não executar outra suíte sobreposta.

## Log de progresso

- 2026-12-15 — Plano criado a partir do review de `zooloo@cbd0ba4` e `app-zooloo@38cf9c8`. Implementação e validações deste plano ainda não iniciadas.
