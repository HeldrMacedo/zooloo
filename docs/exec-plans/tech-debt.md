# Dívida técnica

Fila de coisas conhecidas para limpar. Ao resolver um item, remova-o daqui no mesmo PR.

## Crítico

- [ ] [B01](active/2026-12-22-dt-schema.md) **Versionar schema e triggers.** A regra de negócio (`trg_mv_*`) vive só no banco.
      Gerar `docs/generated/schema.sql` com `pg_dump --schema-only` e criar migrations
      para mudanças futuras. Sem isso o agente não enxerga a lógica principal.
- [ ] [B02](active/2026-12-22-dt-seguranca.md) **Segredos no código:** `rest_key => 'zooloo_api_key_2025'` e `seed` em
      `app/config/application.php`; `REST_KEY = '123'` em `SystemUserRestService`. Mover para
      env e rotacionar (já estão no histórico do git).
- [ ] [B03](active/2026-12-22-dt-seguranca.md) CORS `['*']` e `debug` — garantir valores de produção por env.
- [ ] [B04](active/2026-12-22-dt-seguranca.md) **Cadastro público aberto:** `permission.user_register = '1'` em `app/config/application.php`
      deixa qualquer pessoa criar usuário pela tela de login (`SystemRegistrationForm`, grupo
      `default_groups = 2`). Hoje o grupo 2 só dá tela inicial e perfil, mas um painel de banca não
      deveria aceitar cadastro anônimo. Decidir com o dono do produto e desligar.

- [ ] [B05](active/2026-12-22-dt-seguranca.md) **`VendasJbRestService::relVendasJb`/`getNsu`/`pegarDetalhesVendas` não escopam pelo vendedor
  autenticado:** aceitam `vendedor`, `area`, `combo` do cliente e leem `vw_vendajb` da banca inteira.
  Qualquer token válido (inclusive de vendedor) vê vendas de outros. O app **não** usa esses
  endpoints; relatórios do vendedor usam `CaixaRestService::resumo`. Escopar por `_auth` ou
  restringir a perfil administrativo antes de qualquer uso pelo app. Hoje fora da allowlist do
  `rest.php` (`RestEndpoints`): responde 404 até ser escopado.

- [ ] [B06](active/2026-12-22-dt-painel.md) **`VendedorList::onAdvanced` abre `VendedorAdvancedForm`, que não existe.** O botão dá erro. Criar a tela ou remover a ação.
- [ ] [B07](active/2026-12-22-dt-painel.md) **Filtro "Área" do `GerenteList`** compara com `cad_coletor.area_id` (área principal), não
      com todas as áreas de `cfg_coletor_area`. A coluna da lista já mostra todas.
- [ ] [B08](active/2026-12-22-dt-limpeza-banco.md) **`cad_coletor.outras_areas`** não tem mais efeito (desde 2026-12-05 as áreas do gerente vêm
      de `cfg_coletor_area`), mas ainda vai no login do app. Remover do payload e da tabela quando o
      app deixar de ler.
- [ ] [B09](active/2026-12-22-dt-limpeza-banco.md) **`system_user_area`** (legado, vazia) segue sem uso; não confundir com `cfg_coletor_area`.
      Apagar.
- [ ] [B10](active/2026-12-22-dt-limpeza-banco.md) **`cfg_grade_comissao`/`cfg_grade_comissao_itens`** ficaram sem código (telas e models
  apagados em 2026-12-09; nenhuma trigger lê). Vazias em `jb`, `applications` e `teste`: apagar as
  tabelas depois de conferir que também estão vazias em produção.
- [ ] [B11](active/2026-12-22-dt-limpeza-banco.md) **`cfg_area_comissao_modalidade`** ficou sem código (tela, model e `system_program` apagados
  em 2026-12-11; nenhuma trigger lê). Vazia em `jb`, `applications` e `teste`: apagar a tabela
  depois de conferir que também está vazia em produção. O seed `applications.sql` ainda traz os
  `system_program` 80 e 81 (`AreaComissaoModalidade*`); tirar no próximo dump.
- [ ] [B12](active/2026-12-22-dt-seguranca.md) **`SystemUserRestService`/`SystemUserGroupRestService`** e os scripts `rest/*.php` do
  template: fora da allowlist do REST, sem uso. Apagar.

- [ ] [B13](active/2026-12-22-dt-financeiro.md) **Fechamento do dia (`mov_fechamento_dia`):** bloqueia venda e cancelamento de bilhete do dia
      fechado (`PosVenda::motivoNaoCancela`), mas não há como reabrir o dia sem SQL. Decidir com o
      negócio: tela no painel Adianti para reabrir? (o legado reabria por nova autenticação / primeiro
      login do dia seguinte).

- [ ] [B14](active/2026-12-22-dt-instantaneos.md) **Trava da banca dos jogos instantâneos compara a previsão, não o prêmio real** (igual ao
      legado, confirmado pelo usuário em 2026-12-05). O "máximo de prêmio por poule"
      (`limite_min_sorteio_colocacao_diario`) é comparado com `previsao_premio` (multiplicador ×
      valor de uma colocação). Com colocação do 1º ao 5º, o item pode acertar várias colocações e
      pagar até 5× a previsão sem a trava pegar; a soma do dia segura o total. Se a banca quiser,
      comparar `sorteado_valor` do item com o limite em `func_sorteio_milhar_instanaea`.
- [ ] [B15](active/2026-12-22-dt-instantaneos.md) **Bilhete instantâneo cancelado pelo painel** mantém o prêmio já apurado no insert
      (`cancelado = 'S'` não desfaz `sorteado_valor`), igual ao legado.
- [ ] [B16](active/2026-12-22-dt-instantaneos.md) **Cancelamento de bilhete pelo painel ainda não existe** (`ConsultaVendasList`). Quando for
      feito: bilhete instantâneo só pode ser cancelado por Master e Administrador, nunca pelo
      Gerente (decisão 10 do plano `2026-12-03-milhar-instantanea.md`).
- [ ] [B17](active/2026-12-22-dt-painel.md) **`ExtracaoForm` sem cálculo escolhido** envia `calculo_id` vazio e o banco recusa
      (`cad_extracao.calculo_id` NOT NULL, padrão 1). Tornar o campo obrigatório ou usar o padrão.
- [ ] [B18](active/2026-12-22-dt-instantaneos.md) **Janela de venda dos jogos instantâneos** (`strHoraCobrancaInicialJI/FinalJI` do app-base)
      não existe no allsystem nem aqui. Plano próprio se a banca pedir.
- [ ] [B19](active/2026-12-22-dt-desempenho.md) **Lock global das vendas instantâneas** (`pg_advisory_xact_lock` em
      `func_sorteio_milhar_instanaea`) serializa todas as vendas instantâneas da banca para a
      soma diária da trava não correr. Revisar se o volume crescer (lock por jogo, por exemplo).
      Uma aposta que quase sempre ganha acima da trava (ex.: 99 dezenas do 1º ao 5º) esgota as 100
      tentativas e segura o lock por ~10 s; a cobertura total já é recusada no PHP.
- [ ] [B20](active/2026-12-22-dt-instantaneos.md) **Jogos instantâneos ignoram `cfg_area_extracao`:** vendem e mostram o resultado em toda
      área, igual ao legado.
- [ ] [B21](active/2026-12-22-dt-instantaneos.md) **Pule reduzida dos instantâneos** (`bitPuleReduzidaJI` no app-base): decisão do app, sem
      campo no backend.
- [ ] [B22](active/2026-12-22-dt-instantaneos.md) **Liga/desliga dos instantâneos é um só** (`cfg_parametros.ativo_instantaneo`) para os
      quatro jogos. Para desligar um jogo só, desativar a modalidade em JB → Instantânea.
- [ ] [B23](active/2026-12-22-dt-instantaneos.md) **Relatórios por tipo mostram os instantâneos no tipo 5** ("Mod. Instantânea"), não no
      Jogo do Bicho como no legado (decisão 16 do plano `2026-12-03-milhar-instantanea.md`).

- [ ] [B24](active/2026-12-22-dt-rest.md) **Validações de negócio viram `Erro interno` em produção.** `BilheteRestService` migrado para
      `BusinessException` (CR-15, 2026-12-21). Faltam as `Exception` de outros serviços REST.
- [ ] [B25](active/2026-12-22-dt-repeticao.md) **Repetir não recupera "por cada" nem o valor digitado (CR-09/10).** `mov_jb_sorteio` não guarda
      a opção; o item volta rateado com o total das colocações (avisa só se passar do limite por palpite).
      Guardar `rateado` exige o app estimar "por cada" no carrinho (`utils/repeticao.ts`) antes.
- [ ] [B26](active/2026-12-22-dt-pendencia.md) **`mov_jb_descarte` cresce sem expurgo (CR-07).** Uma linha por venda descartada.
- [ ] [B27](active/2026-12-22-dt-pendencia.md) **Pendência não sabe de qual vendedor é (CR-07).** A chave vale por vendedor. Se o usuário for
      transferido para outro vendedor entre a venda sem resposta e o `resolverPendencia`, a resposta é
      `descartada` mesmo com o bilhete gravado no vendedor anterior (o mesmo já vale para `porChave` e
      o reenvio). O app já guarda o vendedor. Falta enviá-lo e validá-lo no servidor.
- [ ] [B28](active/2026-12-22-dt-resultados.md) **`CURRENT_DATE` com o banco em UTC** vira o dia às 21h de Brasília. Corrigido em
      `BilheteRestService` (numeração do bilhete e limite diário de cancelamentos) e em
      `ResultadoRestService::recentes` (2026-12-03). Ainda usa: `ResultadoList` (sorteios do dia). Trocar por data do PHP
      ou `(now() AT TIME ZONE 'America/Sao_Paulo')::date`.
      Efeito visto em 2026-12-01 às 21h28 de Brasília (00h28 UTC): 8 testes de integração de
      caixa, coleta e fechamento falham (valores zerados), além de
      `dezenas: recusa Milhar em extração de Quininha`. Falham igual sem as mudanças do QR do pule.

- [ ] [B29](active/2026-12-22-dt-cartelas.md) **Apuração da cartela lê os multiplicadores vigentes (CR-05, 2026-12-21).** A trigger
  `func_trg_mv_sorteio_qui_sen` decide a 2ª e a 3ª faixa por `cad_modalidade.multiplicador_colocacao_0N > 0`
  no momento da apuração, não pelo `premio_colocacao_0N` gravado na venda. Zerar uma faixa depois da
  venda faz bilhete em aberto perder aquele prêmio (valor gravado intacto, acerto não reconhecido).
  Hoje só o painel edita; decidir com o negócio entre travar a edição de faixa com apostas abertas ou
  apurar pelo valor congelado (mudaria a trigger e exigiria migration).
- [ ] [B30](active/2026-12-22-dt-cartelas.md) **Editar "Qtd Números" ou a cartela com apostas em aberto (CR-05).** A validação olha a
  configuração nova, não as cartelas já vendidas: reduzir o universo ou trocar a Qtd Números pode
  tornar o prêmio garantido (ou impossível) para um bilhete aberto sem tocar nos multiplicadores. Só
  dezena acima do novo universo é bloqueada hoje. Decidir com o negócio travar a edição com apostas
  abertas daquela modalidade. Sem teste com duas conexões para a trava venda × edição (o harness de
  corrida de B1/CR-01 existe: `cc_vender_em_paralelo` em `bilhete-idempotencia.test.php`; falta o caso da edição).
- [ ] [B31](active/2026-12-22-dt-cartelas.md) **Faixa positiva que arredonda para R$ 0,00 (CR-05).** `validarFaixas` trata qualquer
  multiplicador > 0 como faixa paga; prêmio = multiplicador × valor em `numeric(15,2)`, então Terno
  0,10 com aposta de R$ 0,01 paga R$ 0,00. Só aparece com multiplicador menor que 1 e aposta mínima.
- [ ] [B32](active/2026-12-22-dt-cartelas.md) **Cartela de dezenas sem amostra real.** O `jb` não tem nenhuma venda de Quininha, Seninha ou
  Lotinha: `palpites_quantidade = 1`, dezenas em ordem e colocações 1–3/1 saíram das triggers, não de
  vendas do legado. Conferir com a primeira venda real e com o relatório de vendas do painel.
- [ ] [B33](active/2026-12-22-dt-cartelas.md) **`cfg_parametros.sena_inc_quina`/`quina_inc_quadra`/`quina_inc_terno`** existem no admin mas
  nenhuma trigger lê. Descobrir no legado se mudavam a apuração.
- [ ] [B34](active/2026-12-22-dt-financeiro.md) **`GeralCaixaJbList` ainda conta prêmio pago pela data da venda.** `CaixaResumo`,
  `Coleta` (app) e `GeralFinanceiroList` já contam pela data do pagamento, mas
  `GeralCaixaJbList` filtra pela venda. Com prazo de 6 dias a diferença é
  pequena; alinhar quando esses relatórios forem revistos. Origem: plano 2026-12-04-pagamento-premio.

## Verificação mecânica

- [ ] [B35](active/2026-12-22-dt-rest.md) **Dinheiro ainda em float fora dos serviços migrados (ADR-001).** Só ecoam valor, sem conta,
  mas devem passar por `Dinheiro` e entrar em `tests/dinheiro-sem-float.test.php`:
  `VendasJbRestService` (`comissao_sorteio`, `total_sorteio`, `sorteado_valor*`, `previsao_premio`),
  `ModalidadeRestService` (`limite_palpite`, `limite_aceite`, `limite_descarga`; multiplicadores
  ficam float), `VendedorRestService` e `ApplicationAuthenticationRestService` (`limite_venda`) e
  as telas de `app/control/relatorio/`, `premiacao/`, `descarrego/`.
- [ ] [B36](active/2026-12-22-dt-testes.md) CI (GitHub Actions) com Postgres de serviço rodando `composer check` no banco `teste`.
- [ ] [B37](active/2026-12-22-dt-testes.md) Análise estática (phpstan nível baixo) no `composer check`.
- [ ] [B38](active/2026-12-22-dt-testes.md) `tests/bilhete-palpites-trigger.integration.php` é script solto, fora de `composer check`
      (já usa a regra de data + hora limite). Migrar para `tests/integration/` quando o banco
      `teste` tiver seeds de modalidade (item abaixo).
- [ ] [B39](active/2026-12-22-dt-testes.md) **`fx_limpar_extracao` não apaga extração que não é JB.** `func_trg_cad_extracao_validacao`
      (igual ao legado) devolve `NEW`, que é NULL no DELETE, quando `filtro_banca <> 1`: o delete
      vira no-op sem erro. Cada `tests/integration/run.php` deixa ~14 extrações `TESTE-INT-*` de
      Quininha/Lotinha no banco `teste`. Em 2026-12-07 havia 1039 sobrando, mais 68 fixtures
      `EG-*` de execuções interrompidas que quebravam 2 testes; foram apagadas com
      `SET LOCAL session_replication_role = replica` e checagem de órfãos depois. Corrigir o
      fixture (ou a trigger, se o negócio quiser excluir extração de loteria).
- [ ] [B40](active/2026-12-22-dt-testes.md) **`composer test:integration`/`composer check` estouram o `process-timeout` de 300 s do composer**
      (a suíte leva ~12 min) e matam o runner no meio, deixando fixtures no banco. Rodar com
      `COMPOSER_PROCESS_TIMEOUT=0`; manter o registro até uma execução integral limpa sem a variável
      ou com `"process-timeout": 0` no `config` do `composer.json`.
- [ ] [B41](active/2026-12-22-dt-financeiro.md) **Pagamento sem `pago_em` (histórico) conta no dia da venda (CR-12, 2026-12-21).** Vale para
      `CaixaResumo`, `Coleta` e `GeralFinanceiroList` (que antes o omitia, como o legado). O legado
      Java não conta esses pagamentos; sem pagador conhecido, o painel os mostra na linha `BANCA`.
      Pagamento de bilhete cancelado depois também conta (o dinheiro saiu). `GeralCaixaJbList` segue
      por data da venda e **exclui** bilhete cancelado (inclusive o prêmio já pago dele); por isso difere
      do Geral Financeiro nos prêmios pagos de dias anteriores e nos de bilhete cancelado depois.
- [ ] [B42](active/2026-12-22-dt-rest.md) `tests/rest-endpoints-contract.test.php` confere que o `unset($request['_auth'],
      $request['_app_versao'])` existe (duas asserções com o mesmo literal), mas não que ele vem
      antes de `$request['_app_versao'] = AppVersao::lerHeader($headers)`. Trocar por uma
      asserção de ordem (posição do `unset` antes da atribuição no texto do arquivo).
- [ ] [B43](active/2026-12-22-dt-testes.md) **Gate de 90% só nos arquivos de `tests/coverage-targets.php`.** Elevar para o projeto
      inteiro exige cobrir `BilheteRestService` (cancelar, detalhe, lista, reimpressão) e as telas
      Adianti. Triggers PL/pgSQL não são medidas por pcov — cobrir com testes de integração.

## Docs e código divergentes

- [ ] [B44](active/2026-12-22-dt-seguranca.md) **TTL do access token:** código usa 24 h (`ACCESS_TTL_SECONDS = 86400`); docblock da
      classe e docs antigas dizem 15 min. Decidir e alinhar código + docs dos dois repos.
- [ ] [B45](active/2026-12-22-dt-repositorio.md) `.claude/skills/` duplica as skills `reversa-*` de `.agents/skills/` e não tem a
      `adianti-expert`. Escolher uma fonte só.

## Decisões pendentes do negócio

Iguais ao legado, mas suspeitos ([auditoria](../references/auditoria-paridade-2026-12-06.md)).
Não mudam sem resposta do negócio.

- [ ] [B46](active/2026-12-22-dt-regras.md) **Cotação TODAS vence a da extração:** a trigger ordena `cfg_area_cotacao.extracao_id` com
      `NULLS FIRST`, então a cotação sem extração vale mesmo havendo uma específica. É a regra?
- [ ] [B47](active/2026-12-22-dt-regras.md) **Comissão por vendedor só sem comissão de área:** com qualquer linha por área em
      `cfg_vendedor_mod_comissao`, a do vendedor é ignorada. É a regra ou o vendedor deveria vencer?
- [ ] [B48](active/2026-12-22-dt-regras.md) **`int_calculo_sorteio` 2 a 6:** os dois bancos só têm o calc 1. Produção usa outro cálculo?
      Se usar, portar os gaps de apuração desses cálculos.

## Limpeza de repo

- [ ] [B49](active/2026-12-22-dt-repositorio.md) Configs sobra do template: `unit_a.php`, `unit_b.php`, `sample.php`, `unit_database.php`
      e `app/database/*.db`.
- [ ] [B50](active/2026-12-22-dt-repositorio.md) Scripts manuais na raiz: `test-login-api.php`, `test-vendasjb-api.php` — virar teste ou
      `scripts/`.
- [ ] [B51](active/2026-12-22-dt-repositorio.md) `.idea/` versionado.
- [ ] [B52](active/2026-12-22-dt-limpeza-banco.md) **`cad_extracao.limite_palpite` e `cfg_parametros.limite_extracao` sem leitor:** nenhuma
      trigger (`applications`, `jb`) nem serviço lê; no legado só a tela da extração grava
      (`extracao-update.component.html:255-258`). Migration para apagar as colunas e tirar
      `limite_extracao` do `ParametrosSistemaForm` e o campo comentado do `ExtracaoForm`.

## TODOs de produto

- [ ] [B53](active/2026-12-22-dt-regras.md) **`PS` sem sufixo e `DDCOMB` sem apuração:** existem em `int_jogo`, mas
      `func_trg_mv_sorteio_regular` não tem ramo para eles. `BilheteRestService::registrar`
      recusa a venda (`SEM_APURACAO`). Decidir com o negócio: implementar o ramo na trigger
      ou desativar os jogos em `int_jogo`.

- [ ] [B54](active/2026-12-22-dt-circulares.md) **Circulares/avisos ao vendedor** (o legado `CircularActivity` mostrava `{titulo, mensagem}`
  depois do login). Adiado em 2026-11-30 até o negócio confirmar o uso: nem o `jb` nem o allsystem
  têm tabela de circular. Se voltar: `cad_circular` (título, mensagem, vigência, área opcional) +
  leitura por usuário, CRUD no painel e endpoints `pendentes`/`marcarLida`.
- [ ] [B55](active/2026-12-22-dt-regras.md) **Descarrego marca também apostas canceladas e colocações não jogadas** (herdado do
      legado `processarPalpites`): o `UPDATE` de `DescarregoList::executarProcessamento` filtra só
      data, extração, modalidade e palpite, sem olhar `mov_jb.cancelado` nem `jogou_colocacao_NN`,
      e o histórico (`data_jb_sort_palpite`) ganha linha para essas apostas. Não muda o valor
      descarregado (a consulta ignora canceladas). Decidir com o negócio se restringe.
- [ ] [B56](active/2026-12-22-dt-financeiro.md) **Desfazer pagamento ao corrigir sorteio:** `ResultadoGravacao` recusa mudar o resultado com
      prêmio já pago (decisão de 2026-12-07; vale também para sorteio aberto). Resultado errado
      descoberto depois do primeiro pagamento ainda exige SQL. Falta definir com o negócio o estorno
      (caixa do dia, coleta) e se o prêmio deveria ser pago só com o sorteio encerrado.
- [ ] [B57](active/2026-12-22-dt-resultados.md) **`VendasPorSorteioList::onSalvarData` altera a data de sorteio encerrado:** a lista só mostra os
      abertos, mas o salvar não confere `situacao`. Com o `sorteio_id` na URL, Master ou Administrador
      muda a data de um encerrado e, com ela, o prazo de pagamento do prêmio. Exigir `situacao = 'A'`.
- [ ] [B58](active/2026-12-22-dt-resultados.md) **`mov_jb_sort_palpite.ganhou_premio_total` fica com o valor antigo** quando o palpite deixa de
      ganhar: as triggers de apuração zeram `ganhou_colocacao_NN`, mas não o total. Nenhuma tela nem o
      app leem a coluna (o pagamento usa `mov_jb_sorteio`). Zerar junto nas três funções ao versionar
      `func_trg_mv_sorteio_regular`.
- [ ] [B59](active/2026-12-22-dt-resultados.md) **`ResultadoForm::controlFieldsAccess` não esconde botão nenhum:** procura `btn_save`,
      `btn_clear` e `btn_close_draw`, mas os botões se chamam `btn_salvar`, `btn_limpar` e
      `btn_encerrar`. Em sorteio encerrado eles aparecem e o servidor recusa.
- [ ] [B60](active/2026-12-22-dt-painel.md) **`ParametrosForm::onSave` (campos de versão do app):** `ctype_digit` não dá `trim` antes
      de validar (`" 123"` é recusado), aceita `"0"` como versão mínima/atual válida, e uma
      string de dígitos acima do `int32` passa a validação e quebra no `INSERT` com erro bruto do
      Postgres (overflow). Corrigir: `trim` antes do `ctype_digit` e exigir a faixa
      `1..2147483647`.
- [ ] [B61](active/2026-12-22-dt-seguranca.md) Auth pré-produção: `debug='0'`, `cors_allowed_origins` explícito, binding
      `terminal_id`/serial no JWT, auditoria de refresh/logoutAll.
- [ ] [B62](active/2026-12-22-dt-historico.md) Bilhetes gravados antes de 2026-10-24 têm `mov_jb_sorteio.valor_palpites` = valor digitado
      (sem dividir por colocações/apostas), logo `previsao_premio` e os prêmios em
      `mov_jb_sort_palpite` estão inflados quando há mais de uma colocação ou jogo expandido
      (MC, MI...). Se algum desses dados for real, recalcular com `ApostaValorCalculator`;
      `UPDATE` de `valor_palpites` reexpande os palpites pela trigger, mas `previsao_premio`
      (trigger só BEFORE INSERT) precisa ser atualizado junto.
- [ ] [B63](active/2026-12-22-dt-regras.md) `validarLimitePalpite` compara o limite com o valor digitado; confirmar no legado se o
      limite é sobre o valor digitado, o total do item ou `valor_palpites`.
- [ ] [B64](active/2026-12-22-dt-coleta.md) Coleta (`Coleta.php`): (a) `mov_caixa.anterior` é sempre 0 (trigger herdada do legado busca o
      "último caixa" na mesma data; o saldo da Coleta não usa esse campo); (b) pontos inativos saem
      da carteira mesmo com saldo a recolher; (c) `saldos` agrega `mov_jb` desde
      `coleta_data_inicio` a cada chamada (usar saldo acumulado se ficar lento); (d) a data de início
      é global (`cfg_parametros`): ponto que entrar depois com histórico próprio precisaria de saldo
      inicial por ponto; (e) `coleta_data_inicio` vazia = todo o histórico (preencher no deploy).
- [ ] [B65](active/2026-12-22-dt-coleta.md) Coleta sem consulta no painel web: saldo por coletor/ponto e lançamentos (`mov_coleta`) só
      existem via `ColetaRestService` (app). O allsystem não tem coleta (veio do app legado
      `Cobranca.svc`), então não há tela de referência; reaproveitar `Coleta::saldos`/`lancamentos`
      numa listagem em `app/control/relatorio/`.
- [ ] [B66](active/2026-12-22-dt-financeiro.md) **Comprovante do reenvio não é imutável (B2/CR-04):** o reenvio por chave devolve o valor pago
      original, mas nome do vendedor e descrição da extração vêm do cadastro atual (mudam se
      editados). Se o negócio exigir comprovante imutável, gravar os dados do comprovante no
      pagamento.
- [ ] [B67](active/2026-12-22-dt-concorrencia.md) **`pode_pagar` do vendedor é lido antes das travas de `PagamentoPremio::pagar`:** o REST carrega a
      permissão fora da transação e repassa o booleano. Se um administrador a revoga enquanto o
      pagamento espera a trava do bilhete, ele ainda paga. Reler `cad_vendedor.pode_pagar` dentro da
      transação (depois do reconhecimento do reenvio), preservando o painel (que ignora a flag), com
      teste de duas conexões. Anterior ao CR-04; achado da revisão Codex de 2026-12-21.
- [ ] [B68](active/2026-12-22-dt-desempenho.md) **Vendas do mesmo vendedor entram em fila até o commit (B1/CR-01).** A trava
      `pg_advisory_xact_lock(70003, vendedor_id)` é pega depois do lock do fechamento e antes das
      validações (a releitura da chave e as regras valem para o estado já confirmado) e segurada até o
      commit, junto com a gravação dos itens e a trigger do instantâneo. Terminais do mesmo vendedor
      vendem em fila. Se virar gargalo: contador por vendedor e dia (tabela com `UPDATE ... RETURNING`)
      ou coluna única `(vendedor_id, dia, bilhete_numero)` com retry. Não há unicidade no banco para o
      número (só a trava garante); bilhetes antigos podem ter número repetido.
- [ ] [B69](active/2026-12-22-dt-desempenho.md) **`MovJbSortPalpite` ainda usa `IDPOLICY = max` (B1/CR-01).** A trigger grava
      `mov_jb_sort_palpite` pela sequência; o model só é usado em leitura/testes. Trocar para `serial`
      se algum código passar a gravar por ele.
- [ ] [B70](active/2026-12-22-dt-concorrencia.md) **Venda × lançamento de resultado no mesmo sorteio (achado da revisão Codex de B1, anterior ao CR-01).**
      `registrar` valida o sorteio aberto e grava os itens sem travar a linha de `mov_sorteio`;
      `ResultadoGravacao` usa `FOR NO KEY UPDATE`, que não conflita com o `FOR KEY SHARE` da FK dos itens.
      Um resultado lançado e apurado entre a validação e o commit da venda deixa item novo num sorteio já
      encerrado e fora da apuração. Travar o sorteio com `FOR SHARE` (ordem de `sorteio_id`) na venda, ou
      reapurar no commit, com teste de duas conexões. Acompanhar em dt-concorrencia.
- [ ] [B71](active/2026-12-22-dt-concorrencia.md) **Cadastro do vendedor lido antes de esperas dentro da venda (achado da revisão Codex de B1).**
      `registrar` relê o vendedor depois das travas de fechamento e de venda, mas a edição de cartela
      (`TRAVA_BANCA`) ainda é esperada depois; desativar o vendedor ou reduzir `limite_venda` nesse
      intervalo não vale para a venda em curso (vale para a seguinte). Mesmo comportamento de qualquer
      leitura em READ COMMITTED; se o negócio exigir, `SELECT ... FOR SHARE` do vendedor depois de todas as
      travas, com teste de duas conexões.
