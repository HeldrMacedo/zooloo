# Dívida técnica

Fila de coisas conhecidas para limpar. Ao resolver um item, remova-o daqui no mesmo PR.

## Crítico

- [ ] **Versionar schema e triggers.** A regra de negócio (`trg_mv_*`) vive só no banco.
      Gerar `docs/generated/schema.sql` com `pg_dump --schema-only` e criar migrations
      para mudanças futuras. Sem isso o agente não enxerga a lógica principal.
- [ ] **Segredos no código:** `rest_key => 'zooloo_api_key_2025'` e `seed` em
      `app/config/application.php`; `REST_KEY = '123'` em `SystemUserRestService`. Mover para
      env e rotacionar (já estão no histórico do git).
- [ ] CORS `['*']` e `debug` — garantir valores de produção por env.

- [ ] **`VendasJbRestService::relVendasJb`/`getNsu`/`pegarDetalhesVendas` não escopam pelo vendedor
  autenticado:** aceitam `vendedor`, `area`, `combo` do cliente e leem `vw_vendajb` da banca inteira.
  Qualquer token válido (inclusive de vendedor) vê vendas de outros. O app **não** usa esses
  endpoints; relatórios do vendedor usam `CaixaRestService::resumo`. Escopar por `_auth` ou
  restringir a perfil administrativo antes de qualquer uso pelo app.

- [ ] **Fechamento do dia (`mov_fechamento_dia`):** só bloqueia **venda**. Cancelamento de bilhete
      do dia já fechado continua permitido (o resumo impresso no fechamento pode mudar depois) e não
      há como reabrir o dia sem SQL. Decidir com o negócio: bloquear cancelamento? tela no painel
      Adianti para reabrir? (o legado reabria por nova autenticação / primeiro login do dia seguinte).

## Verificação mecânica

- [ ] CI (GitHub Actions) com Postgres de serviço rodando `composer check` no banco `teste`.
- [ ] Análise estática (phpstan nível baixo) no `composer check`.
- [ ] `tests/bilhete-palpites-trigger.integration.php` é script solto, fora de `composer check`
      (já usa a regra de data + hora limite). Migrar para `tests/integration/` quando o banco
      `teste` tiver seeds de modalidade (item abaixo).
- [ ] Seeds para o banco `teste`: hoje os testes de integração criam os próprios dados com `fx_*`
      (`tests/integration/fixtures.php`), mas o banco não tem modalidade Milhar/Centena etc., então
      a venda ponta a ponta (`BilheteRestService::registrar`) não tem teste de integração.
- [ ] **Gate de 90% só nos arquivos de `tests/coverage-targets.php`.** Elevar para o projeto
      inteiro exige cobrir `BilheteRestService` (cancelar, detalhe, lista, reimpressão) e as telas
      Adianti. Triggers PL/pgSQL não são medidas por pcov — cobrir com testes de integração.

## Docs e código divergentes

- [ ] **TTL do access token:** código usa 24 h (`ACCESS_TTL_SECONDS = 86400`); docblock da
      classe e docs antigas dizem 15 min. Decidir e alinhar código + docs dos dois repos.
- [ ] `.claude/skills/` duplica as skills `reversa-*` de `.agents/skills/` e não tem a
      `adianti-expert`. Escolher uma fonte só.

## Limpeza de repo

- [ ] Configs sobra do template: `unit_a.php`, `unit_b.php`, `sample.php`, `unit_database.php`
      e `app/database/*.db`.
- [ ] Scripts manuais na raiz: `test-login-api.php`, `test-vendasjb-api.php` — virar teste ou
      `scripts/`.
- [ ] `.idea/` versionado.

## TODOs de produto

- [ ] **`PS` sem sufixo e `DDCOMB` sem apuração:** existem em `int_jogo`, mas
      `func_trg_mv_sorteio_regular` não tem ramo para eles. `BilheteRestService::registrar`
      recusa a venda (`SEM_APURACAO`). Decidir com o negócio: implementar o ramo na trigger
      ou desativar os jogos em `int_jogo`.

- [ ] Ao deixar um Gerente inativo, deixar também o usuário do sistema inativo (parcial na list).
- [ ] `ResultadoForm`: verificar o horário limite da extração (data + hora) antes de salvar.
- [ ] Auth pré-produção: `debug='0'`, `cors_allowed_origins` explícito, binding
      `terminal_id`/serial no JWT, auditoria de refresh/logoutAll.
- [ ] Bilhetes gravados antes de 2026-10-24 têm `mov_jb_sorteio.valor_palpites` = valor digitado
      (sem dividir por colocações/apostas), logo `previsao_premio` e os prêmios em
      `mov_jb_sort_palpite` estão inflados quando há mais de uma colocação ou jogo expandido
      (MC, MI...). Se algum desses dados for real, recalcular com `ApostaValorCalculator`;
      `UPDATE` de `valor_palpites` reexpande os palpites pela trigger, mas `previsao_premio`
      (trigger só BEFORE INSERT) precisa ser atualizado junto.
- [ ] `validarLimitePalpite` compara o limite com o valor digitado; confirmar no legado se o
      limite é sobre o valor digitado, o total do item ou `valor_palpites`.
- [ ] `BilheteRestService::lista` aceita `situacao=premiados` (comentário no código) mas não
      filtra: devolve todos. O app (`app-zooloo`, aba Bilhetes) não oferece o filtro por isso.
      Implementar (`EXISTS` em `mov_jb_sorteio` com `sorteado = 'S'`, bilhete não cancelado) com
      teste de integração e documentar em `api-contract.md`.
