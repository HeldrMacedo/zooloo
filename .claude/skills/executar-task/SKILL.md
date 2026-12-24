---
name: executar-task
description: Executa um exec-plan do início ao fim, com testes reais e revisão do Codex
argument-hint: <caminho do plano em docs/exec-plans/active/>
disable-model-invocation: true
---

Implemente a task: $ARGUMENTS

Se nenhum caminho foi informado, liste os planos em docs/exec-plans/active/ e pergunte qual executar.

1. Preparação

- Leia o plano inteiro, os planos vinculados, o AGENTS.md, docs/design-docs/golden-principles.md e o código afetado.
- Se o plano não estiver em active/ ou já estiver concluído, pare e me avise.
- Verifique o git status dos repos envolvidos e preserve alterações que não são suas. Se houver mudanças de outra task sem commit, me avise antes de editar.
- Não amplie o escopo. Registre divergências pequenas no plano. Pare e pergunte se surgir mudança de regra de negócio, banco ou contrato REST que o plano não prevê, ou decisão que ele deixa em aberto.
- Se, depois de ler o plano e o código, houver ambiguidades que mudem o resultado (regra de negócio, banco de dados, contrato de API, UX), liste todas numa única mensagem e aguarde minha resposta antes de implementar. Se não houver, comece direto, sem pedir confirmação.

2. Implementação

- Se envolver os dois repos: backend primeiro, app depois.
- Em cada passo, escreva o teste, veja falhar, implemente e veja passar. Inclua casos de erro. Marque o passo e atualize o Log de progresso.
- Mudou schema ou trigger: migration em app/migrations/ e schema-banco.md. Mudou contrato: api-contract.md e, no app, backend-zooloo.md.
- Gate: composer check no container (COMPOSER_PROCESS_TIMEOUT=0, sem outra suíte em paralelo) e, se o app mudou, npm run check. Não remova nem enfraqueça testes.

3. Testes reais

- Painel: <http://localhost:8080> ou <http://localhost> via MCP hero ou Playwright. App: aparelho via USB, se a task afetar o app.
- Cubra critérios de aceite, fluxo principal, erros e regressões. Havendo integração, confira se os dados batem entre app e painel.
- Testes automatizados só no banco teste. No painel e no app, use registros de teste no banco de dev, sem alterar os existentes.
- Se algo estiver indisponível, tente resolver. Se não der, marque NÃO TESTADO com o motivo.

4. Revisão

- Peça ao Codex (gpt-6.3-astra, esforço médio, somente leitura) para revisar o diff da task nos repos afetados contra o plano: bugs, regressões, segurança e requisitos faltantes.
- Confirme cada apontamento no código. Descarte os incorretos com justificativa.
- Após corrigir, repita os testes afetados e peça nova revisão. Máximo de 3 rodadas; se restar algo relevante, me informe.

5. Conclusão

- Com critérios atendidos e checks verdes: marque os critérios, mova o plano para completed/, corrija os links e atualize o índice, tech-debt.md, QUALITY_SCORE.md e docs afetados.
- Se só faltar teste real por indisponibilidade, pode fechar, com a pendência no tech-debt.md. Critério que FALHOU mantém o plano em active/.
- Não faça commit nem push sem eu pedir.
- Informe: o que foi feito e desvios; cada critério como OK, FALHOU ou NÃO TESTADO, com evidência; apontamentos do Codex corrigidos e descartados; pendências e riscos.
