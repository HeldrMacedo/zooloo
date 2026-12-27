---
created: 2026-12-22
updated: 2026-12-27
status: concluido
branch: codex/dt-circulares
tags: [divida-tecnica, decisao]
---

# Avisos ao vendedor

## Objetivo

Confirmar uso com a banca antes de criar tabela ou rota. O plano `dt-produto-operacao` do app foi encerrado em 2026-12-24 sem aprovar circulares: se aprovadas, a exibição pós-login no app é escopo deste plano.

**Arquivos e pontos de intervenção** — app/migrations/, app/control/, app/service/rest/RestEndpoints.php, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B54

- [x] Definir autoria, escopo por área, vigência e leitura por usuário. Se aprovado desenhar cad_circular, registro de leitura, CRUD, pendentes e marcarLida autenticados.
- [x] **Aceite** — Testar vencida, futura, global, outra área e leitura repetida. Falha ao consultar avisos não deve invalidar sessão.

**Decisões (dono do produto, 2026-12-27):** aprovado. As regras estão em
[dominio.md](../../product-specs/dominio.md#avisos-ao-vendedor-circulares) e o contrato em
[api-contract.md](../../references/api-contract.md).

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-27 — Aprovado com as recomendações: autoria de Master e Administrador, uma área ou todas, só vendedor ativo, início
  obrigatório e fim opcional, "Li" por usuário sem bloquear a venda, aviso lido congelado, contagem de leituras no painel.
- 2026-12-27 — Implementado: migration `2026-12-27_circulares.sql`, `Circular`, `CircularRestService`, `CircularList` e, no app,
  `AvisosBanca` na home. Acréscimo ao desenho: `marcarLida` exige a `versao` do texto exibido, para a leitura não valer para um
  texto trocado com a tela aberta.
- 2026-12-27 — Testado no painel (criar, recusar, editar, desativar, excluir) e no aparelho SM-A715F, com usuários de teste
  apagados depois: só os avisos vigentes da área apareceram; "Depois", reabertura, texto trocado e falta de rede como
  previsto; sem rede o app abriu com a sessão mantida; as leituras do app apareceram na lista do painel.
- 2026-12-27 — Codex, 3 rodadas, 12 achados, todos corrigidos: token de sessão nas ações da tela, ativar com estado final, datas
  sem conversão do Adianti nem do seletor, área e fim inválidos recusados, e corridas do modal no app (foco, reabertura, 422,
  rolagem). No teste real apareceu um erro que os testes não pegavam: a grade não mostrava o aviso recém-salvo (`TPage::show`
  executa o método depois da carga). Corrigido, com teste que segue o ciclo da tela.
- 2026-12-27 — Encerrado. Publicação e exportação do catálogo REST do app em B100.
