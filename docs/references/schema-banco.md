# Schema do banco (tabelas de negócio)

> Schema completo e triggers: [`docs/generated/schema.sql`](../generated/schema.sql) (ver
> [Schema versionado](#schema-versionado)). Este documento explica o que não se lê no SQL.
> Visão mais detalhada (do lado do app): `../app-zooloo/docs/references/arquitetura-dados.md`.

## Prefixos

| Prefixo | Categoria |
|---|---|
| `cad_*` | Cadastro (dados mestre) |
| `cfg_*` | Configuração |
| `mov_*` | Movimento (transações) |
| `int_*` | Interno/sistema |
| `data_*` | Dados auxiliares |
| `mob_*` | Suporte ao app mobile (`mob_auth_token`) |
| `system_*` | Tabelas do Adianti (usuários, grupos, permissões) |

## Tabelas principais

**Cadastro:**
- `cad_area` — áreas (area_id, descricao, complemento, ativo, instantaneo_hora_inicial/final)
- `cad_vendedor` — vendedores (área + coletor, limites e permissões operacionais do app);
  `coletor_id` segue o gerente da área (`Gerente::gravarAreas`)
- `cad_coletor` — coletores/gerentes. As áreas do gerente ficam em `cfg_coletor_area`; `area_id`
  é só a área principal (a menor), mantida por compatibilidade.
- `cad_extracao` — extrações com dias da semana, hora_limite, premiacao_maxima.
  `extracao_instantanea = 'S'` marca a extração dos jogos instantâneos (no máximo uma: índice
  único parcial `uq_cad_extracao_instantanea`)
- `cad_modalidade` — modalidades (vinculadas a `int_jogo`, com multiplicadores). Nos jogos
  instantâneos: `qtd_premios` (milhares sorteadas por item, 1 a 10, padrão 5; limita a colocação)
  e `qtd_max_palpites` (palpites por item; `NULL` = sem limite)
- `cad_terminal` — terminais de venda (ver `docs/design-docs/terminal-binding.md`)

**Configuração:**
- `cfg_area_extracao` — extrações ativas por área
- `cfg_coletor_area` — áreas de cada gerente (várias por gerente; no máximo um gerente ativo por
  área: índice único parcial `uq_coletor_area_area_ativa`). Fonte do escopo do gerente no painel
  (`EscopoAcesso`) e da carteira da coleta (`Coleta::pontos`). Ver `docs/design-docs/permissoes.md`.
- `cfg_area_cotacao` — multiplicador de premiação por área/extração/modalidade
- `cfg_area_limite` — limite de aposta por área/modalidade; uma linha por par (`uq_area_limite`)
- `cfg_vendedor_mod_comissao` — comissão por área/modalidade/vendedor (vazio = todas/todos), lida
  na venda pela trigger `func_trg_mv_jb_sorteio_comissao` (ordem em `docs/product-specs/dominio.md`).
  Uma linha por combinação (`uq_vendedor_mod_comissao`). Tela: Configurações › Vendedor Comissão
  Modalidade.
- `cfg_palpite_cotado` — cotação especial para palpites específicos
- `cfg_extracao_descarga` — limite de descarga por extração/modalidade
- `cfg_parametros` — parâmetros gerais da banca (uma linha só). Duas telas editam colunas
  disjuntas: `ParametrosForm::CAMPOS` (Configurações › Parâmetros: dados da banca, mensagens,
  Milhar Brinde, `qtde_num_*`) e `ParametrosSistemaForm::CAMPOS` (Administração › Parâmetros do
  Sistema, só Master: o resto). Coluna nova: incluir em uma das duas listas (teste
  `parametros-form` falha se ficar fora).

**Movimento:**
- `mov_sorteio` — sorteios (situacao: A=Aberto, F=Fechado; numeros_sorteados)
- `mov_jb` — bilhetes de Jogo do Bicho (`meio_pagamento`: `DINHEIRO`, `PIX` ou, só no site, `SALDO`)
- `mov_pix_cobranca` — vendas no Pix, da criação do link ao bilhete ou estorno (ADR-003)
- `cfg_meio_pagamento_bloqueio` — meio bloqueado por banca (sem área nem vendedor), área ou vendedor
- `mov_jb_sorteio` / `mov_jb_sort_palpite` — detalhe do JB por sorteio
- `mov_bilhetinho` / `mov_bilhetinho_sorteio` — bilhetinho
- `cad_circular` / `mov_circular_leitura` — avisos da banca ao vendedor (área vazia = todas) e a leitura de cada usuário
- `mov_caixa` / `mov_caixa_lancamentos` — caixa do vendedor

## Triggers importantes

- **7 sorteios abertos por extração** — `func_mantem_sorteios_abertos(extracao_id)` completa até 7
  sorteios `situacao = 'A'` por extração ativa não instantânea, só nos dias da semana marcados,
  com `hora_sorteio = hora_limite`, numeração seguindo a ordem das datas. Parte da maior data já
  existente da extração (+1 dia) e pula hoje se a hora limite (America/Sao_Paulo) já passou.
  Sorteio vencido ainda sem resultado conta entre os 7. Índice único parcial
  `uq_mov_sorteio_aberto_extracao_data (extracao_id, data_sorteio) WHERE situacao = 'A'`.
- `trg_mv_cad_extracao_cria_sorteios` (`func_trg_cad_extracao_criar_sorteio`) — ao criar/ativar
  a extração gera os 7; ao mudar dias da semana apaga abertos futuros **sem aposta nem palpite do site** do dia
  desmarcado e completa; ao mudar `hora_limite` atualiza `hora_sorteio` dos abertos futuros.
- `trg_mv_sorteio_cria_sorteio_aberto` (`func_trg_mv_sorteio_cria_novo_sorteio_aberto`) — sorteio
  `A → F` (resultado lançado) repõe para manter 7 abertos.
- `trg_mv_sorteio_verifica_ganhadores` — ao registrar resultado, calcula premiados
  Terno e duque de dezena (`TD3*`, `DD3*`) só são conferidos quando o sorteio tem aposta dessas
  modalidades (B81).
  A função roda com `enable_nestloop = off` e `jit = off` (B81); um `CREATE OR REPLACE` precisa repetir.
- `trg_mv_sorteio_verifica_ganhadores_lotinha` — versão Lotinha
- `trg_mv_sorteio_verifica_ganhadores_qui_sen` — versão Quininha/Seninha
- `trg_mv_sorteio_numeros_sem_nulo` (`func_trg_mv_sorteio_numeros_sem_nulo`, BEFORE INSERT OR UPDATE
  em `mov_sorteio`) — troca `numeros_sorteados` NULL por `''`. O Adianti grava `''` como NULL, e as
  triggers de ganhadores comparam com `<>`: com NULL não zeram nem apuram
- `trg_mv_jb_sorteio_previsao` (`func_trg_mov_jb_sorteio_previsao`, BEFORE INSERT em
  `mov_jb_sorteio`) — `previsao_premio = multiplicador × valor_palpites`. Com palpite cotado,
  `trg_mv_jb_sorteio` regrava a previsão com a cotação aplicada
- `trg_mv_jb_sorteio` (`func_trg_mv_jb_sorteio_atualiza_palpites`) — expande os palpites em
  `mov_jb_sort_palpite` com o prêmio de cada colocação (`multiplicador × valor_palpites`).
  `valor_palpites` precisa ser o valor de uma aposta numa colocação — ver
  [dominio.md § Valor do palpite](../product-specs/dominio.md). Nos compostos (`MC`, `MCD`,
  `CD`, `MI`, `CI`, `MCI`) as linhas expandidas levam o `modalidade_id` da Milhar/Centena/Dezena
  base (menor id), e é por ele que `cfg_palpite_cotado` é aplicado

- **Jogos instantâneos** (MINST 22, CINST 38, DINST 39, GINST 40; `int_jogo.filtro_banca = 5`,
  "Mod. Instantânea"). `trg_mv_jb_sorteio_instantaneo` (`func_trg_mov_jb_sorteio_instantaneo`,
  BEFORE INSERT em `mov_jb_sorteio`) cria **um `mov_sorteio` já fechado (`'F'`) por item**, na
  extração instantânea (`filtro_banca` 1), com `sorteio_numero = jb_sorteio_id` e data/hora de
  America/Sao_Paulo; não entra na regra dos 7 abertos. Depois de gravar os palpites,
  `func_trg_mv_jb_sorteio_atualiza_palpites` chama `func_sorteio_milhar_instanaea`, que sorteia
  `qtd_premios` milhares (0000 a 9999; o legado ia de 0001) e grava em `numeros_sorteados`; a apuração
  normal (`func_trg_mv_sorteio_regular`) confere como M/C/D/G. **Trava da banca** (igual ao
  legado): refaz o sorteio enquanto o item ganhar e a soma de prêmios do dia do mesmo jogo passar
  de `limite_min_sorteio_diario` ou a previsão do item passar de
  `limite_min_sorteio_colocacao_diario` (limite nulo = 0 = nunca paga). Desvios: lock
  `pg_advisory_xact_lock` entre vendas simultâneas e teto de 100 tentativas (erro, a venda não
  grava). Sem extração instantânea cadastrada, a venda falha.

## Schema versionado

`docs/generated/schema.sql` é o retrato do banco `applications`, gerado por
`scripts/exportar-schema.sh` com `pg_dump --schema-only --no-owner --no-privileges` (PostgreSQL e
`pg_dump` 15.20 em 2026-12-23). Serve para ler a regra de negócio e para criar um banco vazio; quem
muda o schema continua sendo a migration.

**Depois de cada migration:** aplicar em `applications` e `teste`, rodar no host
`bash scripts/exportar-schema.sh` e versionar o `schema.sql` junto. O teste
`tests/integration/schema-versionado.test.php` restaura o arquivo num banco descartável e falha,
listando os objetos, se funções, triggers, colunas (e a ordem delas), constraints, índices, views ou
sequências diferirem do banco `teste`. Não compara permissões, RLS nem collation.

**Restaurar em banco vazio** (só estrutura; para banco com dados mínimos, ver "Banco novo"):
`psql -U postgres -d BANCO -v ON_ERROR_STOP=1 -f schema.sql`.

**Ordem das migrations:** a do nome do arquivo (`ls app/migrations`). `etapa2_auth.sql` não tem data
e fica por último na lista, mas é a mais antiga (2026-05-23); é idempotente e não depende da posição.
Conferido em 2026-12-26: seed `applications.sql` + todas as migrations nessa ordem = `schema.sql`.

**Diferenças esperadas:**
- Exportar de novo um banco restaurado perde só o comentário de seis linhas sobre o schema `public`
  (o `pg_dump` o escreve quando o dono do schema não é o padrão). Nenhum objeto muda.
- O banco guarda o corpo de algumas funções com CRLF (migration aplicada de um checkout Windows). O
  script grava tudo em LF, e o teste compara CRLF e LF como iguais.
- A chave de `\restrict` é fixa (`zooloo`); a padrão é aleatória e mudaria o arquivo a cada exportação.

## Migrations versionadas

- `app/migrations/etapa2_auth.sql` — cria `mob_auth_token` (idempotente)
- `app/migrations/2026-10-24_previsao_lotinha.sql` — `func_trg_mov_jb_sorteio_previsao` igual
  ao legado: Lotinha (jogo 37) usa `multiplicador_colocacao_01` (idempotente; aplicada em
  `applications` e `teste`)
- `app/migrations/2026-11-15_sorteios_abertos.sql` — 7 sorteios abertos por extração (função,
  triggers acima e índice único); aborta se já houver abertos duplicados (idempotente; aplicada em
  `applications` e `teste`)
- `app/migrations/2026-11-29_modalidade_base_deterministica.sql` —
  `func_trg_mv_jb_sorteio_atualiza_palpites` e `func_trg_mov_jb_sorteio_previsao` escolhem a
  Milhar/Centena/Dezena base dos jogos compostos pela de menor `modalidade_id` (antes `SELECT
  ... INTO` sem `ORDER BY`); mesma regra de `ModalidadeRestService::listar` (idempotente;
  aplicada em `applications` e `teste`)

- `app/migrations/2026-11-29_fechamento_dia.sql` — cria `mov_fechamento_dia` (um registro por
  `vendedor_id` + `data_referencia`, único); o registro bloqueia novas vendas do vendedor no dia
  (`FechamentoDiaRestService`, `BilheteRestService::registrar`) (idempotente; aplicada em
  `applications` e `teste`)
- `app/migrations/2026-11-29_fechamento_dia_resumo.sql` — `mov_fechamento_dia.resumo` (`json`:
  retrato de `CaixaResumo::calcular` gravado no fechamento, devolvido na reimpressão) e `DEFAULT`
  de `data_hora` em America/Sao_Paulo (idempotente; aplicada em `applications` e `teste`).
  **Aplicar antes de publicar o código** que a usa.
- `app/migrations/2026-11-29_mov_jb_vendedor_data_hora_idx.sql` — índice
  `idx_mov_jb_vendedor_data_hora (vendedor_id, data_hora)` para os relatórios do vendedor e a
  numeração diária do bilhete. `CREATE INDEX CONCURRENTLY`, sem transação (idempotente; aplicada
  em `applications` e `teste`)

- `app/migrations/2026-11-29_coleta_lancamentos.sql` — Coleta (`ColetaRestService`): `mov_caixa_lancamentos`
  ganha `data_hora`, `coletor_id` (FK `cad_coletor`) e `chave_idempotencia` (único por `(coletor_id, chave_idempotencia)`); `mov_caixa` ganha único `(data, vendedor_id)` (a migration falha se já houver duplicatas); o lote trava os pontos com `pg_advisory_xact_lock` (`Coleta::travarPontos`); cria as
  operações `COLETA` (D) e `PAGAMENTO COLETA` (C) em `mov_caixa_operacao`; **corrige o sinal de `SAIDA`**
  nas triggers `func_trg_ai1_mov_caixa_lancamentos` (insert somava `- SAI`) e `func_trg_mov_caixa_lancamentos`
  (delete somava `+ SAI`), herdadas do legado onde as tabelas nunca foram usadas (idempotente; aplicada
  em `applications` e `teste`). Cria também `mov_coleta_chave_excluida` (PK `(coletor_id,
  chave_idempotencia)`: chave de lançamento excluído continua consumida) e
  `cfg_parametros.coleta_data_inicio` (início do saldo da coleta; `NULL` = todo o histórico; editável
  em Administração › Parâmetros do Sistema). **Aplicar antes de publicar o código** que a usa e **preencher
  `coleta_data_inicio`** antes de liberar o módulo (sem ela, o saldo soma todo o histórico de vendas).

- `app/migrations/2026-12-01_mov_jb_chave_idempotencia.sql` — venda idempotente:
  `mov_jb.chave_idempotencia varchar(64)` (gerada pelo app por tentativa de venda; `NULL` em
  bilhetes antigos e vendas sem chave) e índice único parcial `uq_mov_jb_chave_idempotencia
  (vendedor_id, chave_idempotencia) WHERE chave_idempotencia IS NOT NULL`. O nome do índice é
  usado por `BilheteRestService::registrar` para reconhecer o conflito de duas tentativas
  simultâneas. `CREATE INDEX CONCURRENTLY`, sem transação (idempotente; aplicada em `applications`
  e `teste`). **Aplicar antes de publicar o código**: sem a coluna, todo `registrar` falha.

- `app/migrations/2026-12-21_mov_jb_sequencias.sql` — CR-01, vendas concorrentes: `MovJb` e `MovJbSorteio`
  passam a `IDPOLICY = serial` (o `max` lia o mesmo `MAX(id)+1` em duas vendas simultâneas). A migration
  só **avança** as sequências `mov_jb_jb_id_seq`, `mov_jb_sorteio_jb_sorteio_id_seq` e
  `mov_jb_sort_palpite_jb_palpites_id_seq` até o `MAX(id)` (nunca recua; em `applications`, `jb_id` estava
  com sequência em 1 e `MAX` 12). Idempotente, com `LOCK TABLE ... SHARE ROW EXCLUSIVE` (escritas
  suspensas durante a migration). `mov_jb_sort_palpite` e `mov_sorteio` já usam a sequência: as triggers
  inserem sem informar o ID. **Publicação coordenada:** parar as vendas → aplicar a migration → publicar o
  backend novo → reabrir; backend antigo (`max`) e novo (sequência) nunca gravam juntos. **Reversão:** voltar
  o backend para `max`; a sequência adiantada não atrapalha. Número diário do bilhete: sem coluna nova, a
  trava `pg_advisory_xact_lock(70003, vendedor_id)` (`BilheteRestService::proximoBilheteNumero`) serializa
  o `MAX(bilhete_numero)+1` do vendedor e dia. Aplicada em `applications` e `teste` em 2026-12-21.
  Desde 2026-12-26 o model `MovJbSortPalpite` também é `serial` (B69), sem migration nova.

- `app/migrations/2026-12-01_mov_jb_vendedor_autorizacao_idx.sql` — índice comum
  `idx_mov_jb_vendedor_autorizacao (vendedor_id, string_autorizacao)` para
  `BilheteRestService::porAutorizacao` (leitura do QR Code do pule). Não é único: o legado não
  garante código único. `CREATE INDEX CONCURRENTLY`, sem transação (idempotente; aplicada em
  `applications` e `teste`).

- `app/migrations/2026-12-01_modalidade_qtd_dezenas_grade.sql` — cartela de dezenas por
  modalidade: `cad_modalidade.qtd_dezenas_grade integer NOT NULL DEFAULT 80` (`CHECK` 1 a 99). O app
  desenha a cartela de 01 até esse número e o `registrar` recusa dezena fora dela; a quantidade de
  dezenas a marcar continua em `cad_modalidade.multiplicador` ("Qtd Números"). Editável nos forms de
  modalidade da Quininha, Seninha e Lotinha. Lotinha ainda no padrão 80 passa a 25. Ignorada no JB
  (idempotente; aplicada em `applications` e `teste`). **Aplicar antes de publicar o código**: `listar` e `registrar` leem a coluna.

- **Sem migração (CR-05, 2026-12-21):** a faixa efetiva das cartelas (Quininha, Seninha, Lotinha)
  é validada no PHP (`CartelaDezenas::validarFaixas`) sobre `cad_modalidade.multiplicador`,
  `qtd_dezenas_grade` (maior da banca = universo do sorteio) e `multiplicador_colocacao_01..03`,
  espelhando as condições de `func_trg_mv_sorteio_qui_sen` / `_lotinha`: a 2ª faixa exige
  `multiplicador_colocacao_02 > 0` (desde 2026-12-24 a trigger lê `premio_colocacao_02/03` da venda), a 3ª `> 0` e só pega quem ainda não ganhou (com a 2ª zerada,
  "todas menos 1" cai na 3ª); a 1ª não tem condição de multiplicador. Nada muda no schema nem nas
  triggers. Dados antigos: `php scripts/diagnostico-cartelas.php` (somente leitura) lista as
  modalidades incompatíveis; não há correção retroativa de `mov_jb_sort_palpite`.

- `app/migrations/2026-12-02_cfg_parametros_app_versao.sql` — atualização do app por APK próprio
  (não está na Play Store): `cfg_parametros` ganha `app_versao_minima integer`, `app_versao_atual
  integer` e `app_url_apk varchar(255)` (versões são o `versionCode` do Android). `app_versao_minima
  NULL` = sem bloqueio de venda. As colunas legadas `versao_id`/`versao_app` não são usadas.
  Consumida por `AppVersao::config`/`exigirMinima` e exposta em `AppVersaoRestService::info`
  (idempotente; aplicada em `applications` e `teste`). **Aplicar antes de publicar o código**: sem
  as colunas, `AppVersao::config` lança exceção e todo `registrar` e todo `info` falham com 500.

- `app/migrations/2026-12-04_pagamento_premio.sql` — pagamento de prêmio (`PagamentoPremio`,
  `PremioRestService`, `PremiacaoList`): `mov_jb_sorteio` ganha `pago_em timestamp`,
  `pago_usuario_id integer` (FK `system_users`) e `pagamento_chave varchar(64)` (chave de
  idempotência do pagamento; índice parcial `(jb_id, pagamento_chave)`). Itens pagos antes ficam
  com as três `NULL`. `cfg_parametros.dias_prazo_premio integer NOT NULL DEFAULT 6` (prazo contado
  da data do sorteio; editável em Parâmetros do Sistema). Idempotente; aplicada em `applications` e
  `teste`. **Aplicar antes de publicar o código**: sem as colunas, `situacao`/`pagar` falham com 500.

- `app/migrations/2026-11-29_perfis_acesso.sql` — perfis do painel web (sem schema novo, só dados
  de `system_*`): grupo 1 vira `Master` (todos os programas); cria o grupo 6 `Administrador` (todo
  programa que não começa com `System`, mais tela inicial e perfil, menos `CommonPage` e
  `ParametrosSistemaForm`/`ParametrosSistemaList`); grupo 4 `Gerente` recebe a lista exata da
  decisão D3; `Template - Users` fica só com tela inicial e perfil; cadastra
  `ParametrosSistemaForm`, `ParametrosSistemaList`, `UsuarioList` e `UsuarioForm`; apaga o grupo 3
  (`Application - Programs`). Ids novos por `MAX(id)+n` (tabelas sem sequence). Idempotente;
  aplicada em `applications` e `teste`. Usuários logados precisam entrar de novo.

- `app/migrations/2026-12-05_gerente_areas.sql` — gerente com várias áreas, área exclusiva:
  copia `cad_coletor.area_id` para `cfg_coletor_area`; vínculo de gerente inativo fica inativo;
  área com mais de um gerente ativo fica com o de menor `coletor_id` (os outros vínculos são
  apagados); cria os índices únicos `uq_coletor_area_par (coletor_id, area_id)` e
  `uq_coletor_area_area_ativa (area_id) WHERE ativo`; acerta `cad_coletor.area_id` (menor área ou
  `NULL`) e `cad_vendedor.coletor_id` (gerente da área). Idempotente; aplicada em `applications` e
  `teste`. **Rodar antes do código**: a carteira da coleta passa a vir só de `cfg_coletor_area` e,
  sem a cópia, todo coletor fica sem pontos. **Conferir antes em produção** quais áreas têm mais de
  um gerente (`SELECT area_id, count(*) FROM cad_coletor WHERE ativo = 'S' GROUP BY 1 HAVING count(*) > 1`).

- `app/migrations/2026-12-05_jogos_instantaneos.sql` — jogos instantâneos (ver "Triggers
  importantes"): cria `int_jogo` 38 `CINST`, 39 `DINST`, 40 `GINST` (falha se o id estiver
  ocupado por outro jogo); jogos 22, 38–40 com `filtro_banca = 5` e `informar_valores_modalidade =
  'S'`; `cad_modalidade.qtd_premios` e `qtd_max_palpites`; remove `trg_cad_modalidade_mist` (a
  extração instantânea passa a ser marcada no cadastro de extração); índice
  `uq_cad_extracao_instantanea`; `func_jogo_instantaneo(sigla)`; reescreve
  `func_trg_mov_jb_sorteio_instantaneo` e `func_sorteio_milhar_instanaea`; em
  `func_trg_mv_jb_sorteio_atualiza_palpites` e `func_trg_mv_sorteio_regular` troca só as linhas
  da MINST (troca de texto sobre `pg_get_functiondef`, falha se a linha não existir);
  `mov_jb.sorteios_ids` vira `text` (um sorteio por item instantâneo). Falha com mensagem se já
  houver mais de uma extração instantânea: conferir antes em produção
  (`SELECT extracao_id, descricao FROM cad_extracao WHERE extracao_instantanea = 'S'`).
  Idempotente; aplicada em `applications` e `teste`. **Aplicar antes de publicar o código.**
  **Ordem de publicação:** migrations → backend → app com a tela "Mod. Instantânea" → subir
  `app_versao_minima` → só então cadastrar a modalidade instantânea. O APK antigo recebe o tipo 5
  em `jogos` e abre uma tela vazia.

- `app/migrations/2026-12-05_int_grupo_final_00.sql` — `int_grupo` igual ao legado
  (`final_grupo_id` 0 a 99, o 0 no grupo 25). Os bancos do zooloo vieram com 1 a 100, e a
  apuração do JB (`func_trg_mv_sorteio_regular`, join `substring(milhar, 3, 2)::int4 =
  final_grupo_id`) perdia a milhar terminada em `00` e subia as colocações seguintes. Vale para o
  JB comum também. Conferir antes em produção (`SELECT min(final_grupo_id), max(final_grupo_id)
  FROM int_grupo`; 0 e 99 = já certo). Idempotente; aplicada em `applications` e `teste`.

- `app/migrations/2026-12-05_instantanea_programas.sql` — JB > Instantânea: `system_program`
  `InstantaneaModalidadeList` e `InstantaneaModalidadeForm` (ids `MAX(id)+n`); Master (1) e
  Administrador (6) com os dois, Gerente (4) só com a lista (somente leitura). Idempotente;
  aplicada em `applications` e `teste`. Usuários logados precisam entrar de novo para ver o menu.

- `app/migrations/2026-12-08_cfg_parametros_modo_resultado_instantaneo.sql` — `cfg_parametros`
  ganha `modo_resultado_instantaneo char(1) NOT NULL DEFAULT 'N'` (`N` pule direto, `C` cartas, `A`
  cartas com revelação; check constraint). Editável em Parâmetros do Sistema (só com o instantâneo
  ligado) e exposta em `ModalidadeRestService::jogos`. Não muda sorteio nem apuração. Idempotente;
  aplicada em `applications` e `teste` (em 2026-12-08, depois de conferir que faltava nos dois).
  **Aplicar antes de publicar o código**: `jogos` lê a coluna. Não está no seed
  `applications.sql` (dump de 2026-12-07): banco novo precisa rodar esta migration.

- `app/migrations/2026-12-07_system_users_login_unico.sql` — índice único
  `uq_system_users_login ON system_users (lower(login))`: login único sem diferenciar maiúsculas,
  como o legado. Aborta listando os logins repetidos se houver duplicata. Idempotente; aplicada em
  `applications` e `teste` em 2026-12-09 (nenhuma duplicata). Não está no seed `applications.sql`.

- `app/migrations/2026-12-07_vendedor_mod_comissao.sql` — Configurações › Vendedor Comissão
  Modalidade: `system_program` `VendedorModComissaoList` e `VendedorModComissaoForm` para Master (1)
  e Administrador (6); índice único `uq_vendedor_mod_comissao ON cfg_vendedor_mod_comissao
  (COALESCE(area_id, 0), COALESCE(modalidade_id, 0), COALESCE(vendedor_id, 0))` (vazio = todas/todos).
  Idempotente; aplicada em `applications` e `teste` em 2026-12-09 (tabela vazia nos dois). Não está
  no seed `applications.sql`.
- `app/migrations/2026-12-07_remove_area_comissao_modalidade.sql` — apaga os `system_program`
  `AreaComissaoModalidadeList`/`AreaComissaoModalidadeForm` e as permissões deles
  (`system_group_program`, `system_user_program`, `system_program_method_role`); a tabela saiu em
  2026-12-26. Idempotente; aplicada em `applications` e `teste` em 2026-12-11. O seed `applications.sql` não traz
  mais os dois programas (2026-12-26).
- `app/migrations/2026-12-07_area_limite_unico.sql` — índice único `uq_area_limite ON cfg_area_limite
  (area_id, modalidade_id)`; aborta listando os pares repetidos se houver. Idempotente; aplicada em
  `applications` e `teste` em 2026-12-09 (sem duplicatas nos dois).
- `app/migrations/2026-12-07_triggers_loterias.sql` — versiona `func_trg_mv_sorteio_qui_sen` e
  `func_trg_mv_sorteio_lotinha` (`CREATE OR REPLACE`, cópia do `pg_get_functiondef`, sem mudar a
  apuração). Aplicada em `applications` e `teste` em 2026-12-11; os dois já tinham o mesmo texto.
- `app/migrations/2026-12-15_mov_sorteio_numeros_sem_nulo.sql` — trigger acima, e acerta os sorteios
  que já estão NULL (desmarca em `mov_jb_sorteio` os ganhadores não pagos e grava `''`; as marcas por
  palpite são zeradas no lançamento seguinte). Sem ela, "Limpar" resultado mantém
  os ganhadores antigos e o lançamento seguinte não apura. Idempotente; aplicada em `applications` e
  `teste` em 2026-12-15 (nenhuma linha NULL nos dois). Não está no seed `applications.sql`.

- `app/migrations/2026-12-21_mov_jb_descarte.sql` — CR-07, descarte conclusivo: cria
  `mov_jb_descarte (vendedor_id, chave_idempotencia, descartado_em)`, PK `(vendedor_id,
  chave_idempotencia)`, FK do vendedor com `ON DELETE CASCADE`. `resolverPendencia` grava a chave
  descartada e `registrar` a recusa. **Aplicar antes de publicar o código**: sem a tabela, todo
  `registrar` com chave falha. Idempotente; aplicada em `applications` e `teste` em 2026-12-21.
  Já incluída em `applications.sql`.
  **Sem expurgo** (B26, decisão de 2026-12-23): apagar uma linha permitiria que a chave descartada voltasse a
  vender, e o app guarda a pendência sem prazo. Custo medido: cerca de 170 bytes por descarte com o índice
  (100 mil linhas, 17 MB); a consulta usa a PK. Reavaliar só se passar de 10 milhões de linhas (1,7 GB), e
  antes disso app e servidor precisam recusar chave mais velha que um prazo acordado.

- `app/migrations/2026-12-23_zera_ganhou_premio_total.sql` — B58, reapuração: `func_trg_mv_sorteio_regular`,
  `func_trg_mv_sorteio_qui_sen` e `func_trg_mv_sorteio_lotinha` passam a zerar
  `mov_jb_sort_palpite.ganhou_premio_total` junto com `ganhou_colocacao_01..10`. Troca só essa linha no corpo
  atual (`pg_get_functiondef`). Não corrige linhas antigas, acertadas na próxima apuração do sorteio.
  Idempotente; aplicada em `applications` e `teste` em 2026-12-23.

**Ordem de publicação do fechamento do dia:** migrations `2026-11-29_fechamento_dia.sql` e
`2026-11-29_*.sql` → código do backend → app. Sem a tabela, todo `BilheteRestService::registrar`
falha (`relation "mov_fechamento_dia" does not exist`).

DDL parcial antigo (só `system_users`, `cad_vendedor`): `docs/references/ddl-parcial.md`.

**Banco novo:** `app/database/applications.sql` (pg_dump de 2026-12-07) e, em seguida, todas as
migrations na ordem do nome. O seed cria o schema completo com dados mínimos: programas, grupos e permissões do Adianti,
usuário `admin` (Master), `int_jogo`, `int_grupo`, `int_calculo_sorteio`, `mov_caixa_operacao`,
`cfg_parametros` e as extrações/modalidades da Quininha, Seninha e Lotinha; no fim gera os 7
sorteios abertos dessas extrações. Áreas, gerentes, vendedores, terminais e o resto dos cadastros
vêm vazios. É retrato: migration nova não entra nele sozinha. Faltam nele, no schema, as de
`area_limite_unico`, `system_users_login_unico`, `vendedor_mod_comissao`,
`cfg_parametros_modo_resultado_instantaneo`, `mov_sorteio_numeros_sem_nulo` e `zera_ganhou_premio_total` (conferido em 2026-12-23).
- `app/migrations/2026-12-23_desativa_ps_ddcomb.sql` — B53: `int_jogo.ativo = 'N'` para `PS` sem
  sufixo e `DDCOMB` (sem apuração). Só dados; idempotente.
- `app/migrations/2026-12-24_instantaneo_area_extracao.sql` — B20: os instantâneos passam a respeitar
  `cfg_area_extracao`; liga a extração instantânea a todas as áreas quando ela não tem vínculo nenhum,
  e acerta a sequência da tabela. Só dados; aplicada em `applications` e `teste` em 2026-12-24.
  Rodar uma vez só: depois de desligadas todas as áreas, rodar de novo religa. **Rodar na publicação antes do código**, senão a venda instantânea para em todas as áreas.
- `app/migrations/2026-12-24_instantaneo_janela_area.sql` — B18: `cad_area.instantaneo_hora_inicial` e
  `instantaneo_hora_final` (`time`, as duas ou nenhuma, inicial menor que final). Idempotente; aplicada
  em `applications` e `teste` em 2026-12-24. Rodar na publicação antes do código.
- `app/migrations/2026-12-24_venda_minimos_milhar_brinde.sql` — A02: `cad_modalidade.valor_minimo_premio` e
  `valor_minimo_aposta` (`numeric(15,2)`, nulo = sem mínimo, `CHECK` maior que zero). A08: cria a modalidade
  Milhar Brinde (jogo 20), inativa, quando não existe. Idempotente; aplicada em `applications` e `teste`
  em 2026-12-24. **Rodar na publicação antes do código**, senão toda venda falha (coluna inexistente).
- `app/migrations/2026-12-24_apuracao_terno_duque_so_com_aposta.sql` — guarda no laço de terno e
  duque de dezena de `func_trg_mv_sorteio_regular` (B81). Idempotente; não muda prêmio.
- `app/migrations/2026-12-24_apuracao_sem_nested_loop.sql` — `enable_nestloop = off` e `jit = off` em
  `func_trg_mv_sorteio_regular` (B81). Idempotente; não muda prêmio. Com estatística boa e 20 mil palpites
  a apuração medida foi de 1,4 s para 2,6 s.
- `app/migrations/2026-12-24_apuracao_faixa_pelo_premio_gravado.sql` — B29: `func_trg_mv_sorteio_qui_sen`
  decide a 2ª e a 3ª faixa por `mov_jb_sort_palpite.premio_colocacao_02/03 > 0` (gravado na venda), não por
  `cad_modalidade.multiplicador_colocacao_02/03`. Sem conversão de dados. Idempotente; aplicada em
  `applications` e `teste` em 2026-12-24.
- `app/migrations/2026-12-25_mov_jb_sorteio_aposta_original.sql` — B25: a aposta como foi digitada, em
  `mov_jb_sorteio`: `rateado`, `valor_digitado numeric(20,10)`, `rateio_grupo` (posição do jogo no pedido) e
  `rateio_extracoes` (os dois só no item dividido entre extrações). Nulo = bilhete anterior ou milhar brinde.
  Só `BilheteRestService::repetir` lê; os valores oficiais continuam em `valor_palpites` e `total_sorteio`.
  Idempotente; aplicada em `applications` e `teste` em 2026-12-25. **Rodar na publicação antes do código**,
  senão toda venda falha (coluna inexistente).
- `app/migrations/2026-12-26_mov_jb_sorteio_pagador_idx.sql` — B41: índice parcial `idx_mov_jb_sorteio_pagador`
  (`pago_usuario_id, pago_em`, só pagos), porque caixa e coleta passaram a filtrar por quem pagou. `CONCURRENTLY`: rodar
  fora de transação. Idempotente; aplicada em `applications` e `teste` em 2026-12-26.
- `app/migrations/2026-12-26_coleta_ponto_e_painel.sql` — B64: `cad_vendedor.coleta_data_inicio` (`date`) e
  `coleta_saldo_inicial` (`numeric(15,2)`, positivo = o ponto deve; exige a data, por `CHECK`), para o ponto que entra na
  coleta depois do início global. B65: programa `ColetaList` para Master, Administrador e Gerente. Idempotente;
  aplicada em `applications` e `teste` em 2026-12-26. **Rodar na publicação antes do código**, senão a coleta falha
  (coluna inexistente). Quem está logado precisa entrar de novo para ver a tela.
- `app/migrations/2026-12-26_meio_pagamento_pix.sql` — meio de pagamento na venda: `mov_jb.meio_pagamento` (bilhete anterior
  = `DINHEIRO`), `cfg_meio_pagamento_bloqueio` (criada com o Pix bloqueado na banca inteira), `mov_pix_cobranca` e os
  programas `MeioPagamentoList` e `CobrancaPixList` para Master e Administrador. Idempotente; aplicada em
  `applications` e `teste` em 2026-12-26. **Rodar na publicação antes do código**, senão toda venda falha (coluna
  inexistente). Quem está logado precisa entrar de novo para ver as telas.
- `app/migrations/2026-12-26_vendedor_telefone.sql` — `cad_vendedor.telefone` (DDD + número, só dígitos, opcional): contato
  enviado ao checkout do Pix. Idempotente; aplicada em `applications` e `teste` em 2026-12-26.
- `app/migrations/2026-12-26_retira_estruturas_sem_uso.sql` — B08 a B11 e B52: apaga `system_user_area`,
  `cfg_grade_comissao_itens`, `cfg_grade_comissao`, `cfg_area_comissao_modalidade`, `cad_coletor.outras_areas`,
  `cad_extracao.limite_palpite` (também em `vw_sorteio`, que é recriada) e `cfg_parametros.limite_extracao`. Para sem mudar
  nada se uma das tabelas ou `limite_palpite` tiver dados, ou se um gerente ativo com `outras_areas = 'S'` não tiver área em
  `cfg_coletor_area`. O S/N de `limite_extracao`, sem efeito, se perde. Idempotente; aplicada em `applications` e `teste` em
  2026-12-26. **Fazer `pg_dump -Fc` antes e rodar na publicação depois do código**: o anterior lê as colunas. Se houver
  permissões (`GRANT`) próprias em `vw_sorteio`, refazê-las.
  **Reverter** (ensaiado numa cópia): as tabelas voltam com `pg_restore -L` só com as entradas delas; as colunas, com
  `ALTER TABLE ... ADD COLUMN` e `CREATE OR REPLACE VIEW vw_sorteio` com `limite_palpite` no fim. Voltar o banco antes do código.
- `app/migrations/2026-12-27_circulares.sql` — B54: `cad_circular`, `mov_circular_leitura` e o programa `CircularList` para
  Master e Administrador. Idempotente; aplicada em `applications` e `teste` em 2026-12-27. **Rodar na publicação antes do
  código.** Quem está logado precisa entrar de novo para ver a tela. Área com aviso não pode ser excluída.
- `app/migrations/2026-12-27_vendedor_sem_painel.sql` — DEF-001: tira do grupo Vendedor as telas de negócio do painel.
  Idempotente; aplicada em `applications` e `teste` em 2026-12-27. Pode rodar antes ou depois do código.
- `app/migrations/2026-12-27_previsao_palpite_cotado.sql` — DEF-005: `func_trg_mv_jb_sorteio_atualiza_palpites` regrava
  `previsao_premio` quando há palpite cotado. Só venda nova; o prêmio pago não muda. Idempotente; aplicada em
  `applications` e `teste` em 2026-12-27.
- `app/migrations/2026-12-29_site_schema.sql` — schema `site` do site público: `mov_sorteio`, `mov_jb`, `mov_jb_sorteio`,
  `mov_jb_sort_palpite`, 7 funções de apuração e seus triggers. As cópias saem em
  `2026-12-31_site_tabelas_da_banca.sql`, que não deve ser seguida de nova execução desta nem da próxima. Idempotente; aplicada em `applications` e `teste` em 2026-12-29.
- `app/migrations/2026-12-29_site_servico.sql` — papel `zooloo_site` (escreve só em `site`; em `public`, lê cadastro e
  `mov_sorteio`), `site.parametro` e permissões. Rodar depois da anterior; cria o papel sem senha (ver
  [configuração](../design-docs/configuracao-ambiente.md#site-público)). Idempotente; aplicada em `applications` e `teste` em
  2026-12-29. `schema.sql` não traz papel nem permissão: banco restaurado dele precisa desta migration.
  **Reverter** as duas, só enquanto não houver aposta nem saldo no site: em cada banco, `DROP SCHEMA site CASCADE; DROP OWNED BY
  zooloo_site;`; depois do último, `DROP ROLE zooloo_site;`.
- `app/migrations/2026-12-30_site_conta.sql` — conta do usuário final: `site.usuario`, `site.token` (refresh só com hash),
  `site.codigo_email`, `site.tentativa` (limites), `site.auditoria`, `site.pausa_excluida` (hash
  do e-mail de quem excluiu a conta durante a pausa) e a função `site.liberar_cadastro_abandonado`
  (`SECURITY DEFINER`, única exclusão de conta ao alcance do site). O papel do site não grava `cpf`, `verificacao*` nem
  `bloqueado_em`, e não altera a auditoria. Rodar depois das duas anteriores. Idempotente; aplicada em `applications` e
  `teste` em 2026-12-29. **Reverter**, só enquanto não houver conta com operação financeira: `DROP TABLE site.pausa_excluida, site.auditoria,
  site.tentativa, site.codigo_email, site.token, site.usuario;
  DROP FUNCTION site.liberar_cadastro_abandonado;`.
- `app/migrations/2026-12-30_site_notificacao.sql` — avisos do site: `site.push_inscricao` (uma por sessão, com os tipos ligados no
  aparelho) e `site.notificacao` (o que foi avisado). Rodar depois das três anteriores. Idempotente. Aplicada em
  `applications` e `teste` em 2026-12-30, junto com as quatro seguintes. **Reverter**: `DROP TABLE site.push_inscricao, site.notificacao;`, depois de voltar o código.
- `app/migrations/2026-12-31_site_carteira.sql` — carteira do site em centavos: `site.carteira` (disponível e reservado),
  `site.carteira_lancamento` (só inserção; estorno aponta o original), `site.deposito` e `site.deposito_pagamento` (pedido e cada
  pagamento avisado), `site.saque`, os limites em `site.parametro` (`deposito_*`, `saque_*`; o depósito nasce fechado) e o programa
  `SiteCarteiraList` para Master e Administrador. Rodar depois das anteriores. Idempotente; aplicada em `applications` e `teste` em
  2026-12-30. **Reverter**, só enquanto não houver operação: `DROP TABLE site.saque, site.deposito_pagamento, site.deposito,
  site.carteira_lancamento, site.carteira;` e apagar os parâmetros e o programa. Com operação, só fechar: `UPDATE site.parametro SET
  valor = 'N' WHERE chave = 'deposito_aberto'`.
- `app/migrations/2026-12-31_site_carteira_estorno.sql` — `site.transacao_estornada` (transações devolvidas na InfinitePay, que não
  podem virar saldo) e `site.carteira_lancamento.estorna_id` sem `UNIQUE`, para descontar a dívida de estorno em parcelas. Rodar depois
  da anterior. Idempotente; aplicada em `applications` e `teste` em 2026-12-30. **Reverter**, só sem dívida descontada em parcelas e
  depois de voltar o código: `DROP TABLE site.transacao_estornada; DROP INDEX site.idx_site_lancamento_estorna; ALTER TABLE
  site.carteira_lancamento ADD CONSTRAINT carteira_lancamento_estorna_id_key UNIQUE (estorna_id);`.
- `app/migrations/2026-12-31_site_jogos.sql` — aposta do site: `site.aposta_usuario` (de quem é cada `site.mov_jb`, a chave do pedido e o
  débito), `site.aposta_premio` (quanto cada item creditou e o que falta devolver de correção para menos), os parâmetros
  `aposta_area`, `aposta_quininha`, `aposta_seninha` e `aposta_lotinha` (nascem fechados), leitura de oito colunas de
  `cfg_parametros` e a função `site.travar_sorteios`, que só trava linhas de `public.mov_sorteio`. Tira da cópia `site.mov_sorteio` os
  dois índices únicos por extração. Rodar depois da anterior. Idempotente; aplicada em `applications` e `teste` em 2026-12-30.
  **Reverter**, só enquanto não houver aposta e depois de voltar o código: `DROP FUNCTION site.travar_sorteios(integer[]); DROP TABLE
  site.aposta_premio, site.aposta_usuario;` e apagar os quatro parâmetros. Com aposta, só fechar: `UPDATE site.parametro SET valor = '0'
  WHERE chave = 'aposta_area'`.
- `app/migrations/2026-12-31_site_tabelas_da_banca.sql` — a aposta do site passa a ser bilhete em `public.mov_jb`
  ([ADR-006](../design-docs/adr/ADR-006-aposta-do-site-nas-tabelas-da-banca.md)). Cria área, gerente, vendedor (comissão 0) e terminal
  SITE, sem usuário; `aposta_vendedor` entra no lugar de `aposta_area`. `mov_jb.meio_pagamento` aceita `SALDO`. `mov_jb`,
  `mov_jb_sorteio` e `mov_jb_sort_palpite` ganham segurança por linha: a política `site` só alcança bilhete do vendedor SITE com `SALDO`, e
  a `banca` libera quem não é `zooloo_site`. `site.sorteio_apurado` guarda os números com que cada sorteio foi creditado, e
  `site.vendedor()` devolve o cadastro SITE, ou nada se ele estiver inativo. Apaga as quatro tabelas `mov_*` e as 7 funções copiadas do
  schema `site`; **para sem mudar nada se `site.mov_jb` tiver linha**. Idempotente; aplicada em `applications` e `teste` em 2026-12-30.
  **Fazer `pg_dump -Fc` antes e publicar junto com o código**, com o site fechado: o anterior grava nas cópias. **Reverter:** sem
  bilhete `SALDO`, restaurar o backup e voltar o código. Com bilhete, só fechar: desativar o vendedor SITE.
- `app/migrations/2027-01-01_site_painel.sql` — operação do site pelo painel: `site.auditoria_operador` (só inserção, por trigger que vale
  até para o dono, e fora do alcance do papel do site), `site.ajuste` (pedido de um operador e decisão de outro, garantida por `CHECK`) e
  o lançamento `ajuste`, que uma trigger recusa ao papel do site, `site.tarefa` (com o resultado da última execução), `site.alerta`,
  `site.erro_hora` e `site.medicao` (saúde), os parâmetros `suporte_email` e `suporte_telefone`, `site.chamado` e `site.chamado_mensagem` (o papel do
  site não assina mensagem como operador), o tipo de aviso `suporte` e os oito programas do menu Site, grupos 1 e 6. Rodar depois das
  anteriores e publicar junto com o código. Idempotente; aplicada em `applications` e `teste` em 2026-12-31. **Reverter**, depois de
  voltar o código: tirar do menu com `DELETE FROM system_group_program` e `system_program` desses oito programas; as tabelas podem ficar.
  Com ajuste aprovado, não apagar `site.ajuste`: a conferência da carteira acusaria os lançamentos.
- `app/migrations/2027-01-02_site_comunidade.sql` — comunidade do site: `site.palpiteiro` (nome público), `site.palpite` (`repetido`: a conta com palpite igual foi excluída),
  `site.palpite_milhar`,
  `site.palpite_sorteio` (os números com que cada sorteio foi pontuado), `site.curtida`, `site.seguidor`, `site.denuncia`, `site.ranking_fechamento` e
  `site.ranking_semana` (posição e prêmio, que não mudam depois), `site.brinde` (com o bilhete em que foi usado), onze parâmetros (a comunidade nasce
  fechada e sem prêmio) e três programas do menu Site, grupos 1 e 6. `site.aposta_usuario.lancamento_id` passa a aceitar nulo: aposta com brinde não
  debita. O papel do site não oculta palpite, não troca nome, não bloqueia perfil e não muda ranking nem valor de brinde. Rodar depois da anterior e
  publicar **antes** do código. Idempotente; aplicada em `applications` e `teste` em 2026-12-31. **Reverter:** `UPDATE site.parametro SET valor = 'N' WHERE
  chave = 'comunidade_ativa'` esconde a área e mantém os dados. Com prêmio em créditos já dado, não apagar `site.ranking_semana`: a conferência da
  carteira acusaria os lançamentos.
- `app/migrations/2027-01-03_sorteio_com_palpite.sql` — `func_trg_cad_extracao_criar_sorteio` não apaga mais, ao tirar um dia da semana, o
  sorteio futuro com palpite do site. Ele continua aberto no dia antigo até o painel mudar a data em Vendas por Sorteio, e as apostas e os
  palpites acompanham. Rodar depois da anterior. Idempotente; aplicada em `applications` e `teste` em 2026-12-31. **Reverter:** rodar de
  novo só o `CREATE OR REPLACE` dessa função em `2026-11-15_sorteios_abertos.sql`.
- `app/migrations/2027-01-04_site_jogos_graficos.sql` — jogos gráficos do site: `site.jogo` (ligado, retorno, limites, teto, regra e versão de cada um; nascem
  desligados), `site.rodada` (entrada, sorteio, passos, prêmio e a regra com que foi jogada), `site.rodada_parada` (hora do pedido de parar o Foguetinho) e dois programas do menu Site, grupos 1 e 6. O papel do site
  não muda a configuração nem o sorteio, e uma trigger recusa mudança em rodada encerrada. `antes` e `depois` de `site.auditoria_operador` viram `text`. Rodar depois da anterior e publicar **antes** do código.
  Idempotente; aplicada em `applications` e `teste` em 2027-01-01. **Reverter:** `UPDATE site.jogo SET ativo = false` impede rodada nova e mantém os dados.
  Com rodada jogada, não apagar `site.rodada`: a conferência da carteira acusaria os lançamentos.

**`mov_caixa.anterior` não é saldo acumulado.** `func_trg_ai1_mov_caixa_lancamentos` só procura o caixa anterior quando
não achou caixa do vendedor **na mesma data**, então nunca encontra e grava sempre 0 (igual ao legado, onde a tabela
está vazia). `mov_caixa` guarda entradas e saídas de cada dia. Só a view `vw_caixa_result` lê `anterior`; o saldo da
coleta não depende dele nem de `mov_caixa`: vem de `mov_jb`, `mov_jb_sorteio` e `mov_caixa_lancamentos`.
