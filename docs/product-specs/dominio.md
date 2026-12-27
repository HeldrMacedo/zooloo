# Domínio do negócio

Sistema de banca de Jogo do Bicho e derivados.

| Termo | Significado |
|---|---|
| **Área** | Zona geográfica/franquia da banca |
| **Extração** | Sorteio agendado (dias da semana e hora limite para apostas) |
| **Modalidade** | Tipo de aposta (Milhar, Centena, Dezena, Grupo, Duque, Terno...) |
| **Vendedor** | Ponto de venda de bilhetes, vinculado a uma Área |
| **Coletor / Gerente** | Supervisor de vendedores, vinculado a uma Área |
| **Terminal** | Dispositivo de venda (serial pré-cadastrado em `cad_terminal`) |
| **Bilhete / JB** | Registro de aposta (`mov_jb` = jogo do bicho, `mov_bilhetinho` = bilhetinho) |
| **Palpite** | Número apostado em um bilhete |
| **Sorteio** | Ocorrência de uma extração numa data (`mov_sorteio`). Cada extração mantém 7 sorteios abertos, nos dias da semana dela |
| **Resultado** | Números sorteados (`mov_sorteio.numeros_sorteados`) |
| **Cotação** | Multiplicador do prêmio por área/modalidade (`cfg_area_cotacao`) |
| **Comissão** | Percentual do vendedor sobre as vendas |
| **Descarga** | Limite de apostas por número para controle de risco (`cfg_extracao_descarga`) |

## Tipos de jogo (`int_jogo`)

Semeados na tabela `int_jogo` (exemplos):

- `BIL` — Bilhetinho
- `MBP` — Milhar Brinde Progressiva
- `QUI` — Quininha
- `SEN` — Seninha
- `LOT` — Lotinha
- `DD3Li` — Duque de Dezena 3 na Linha
- `TD3Li` — Terno de Dezena 3 na Linha

Formato de `palpites` por modalidade (visão do app): `../app-zooloo/docs/product-specs/regras-jogo.md`.

**Venda do JB comum: o servidor valida** (`BilheteRestService::prepararJogo`, desde 2026-12-14):

- formato do palpite pela sigla e `int_jogo.tamanho_max` (`app/service/jb/PalpiteJb.php`, a
  referência; o app espelha para UX) e palpite repetido no item;
- quantidade até `cad_modalidade.qtd_max_palpites` (nula = sem limite), como no instantâneo;
- colocação de 1 até `cad_extracao.premiacao_maxima` da extração do sorteio (a cartela e o
  instantâneo têm regra própria);
- palpite com `cfg_palpite_cotado` ativo a 0% é recusado ("Número N indisponível"), também pelo
  componente nos compostos (MC, MCD, CD, MI, CI, MCI), como o legado;
- `cfg_extracao_modalidade` é restrição opcional: extração sem linhas aceita todas as modalidades;
  com linhas, só as listadas (na venda e no `ModalidadeRestService::disponiveis`). O allsystem não
  lê a tabela.

## Jogos instantâneos

Quatro jogos com o resultado sorteado no ato da venda: `MINST` Milhar (22), `CINST` Centena
(38), `DINST` Dezena (39) e `GINST` Grupo (40) instantâneos. MINST vem do legado; os outros três
vieram das pules da banca.

- **Tipo de jogo próprio:** "Mod. Instantânea" (`int_jogo.filtro_banca` 5). Ficam fora do Jogo
  do Bicho no app e nos relatórios por tipo (desvio do legado). Ligados e desligados juntos por
  `cfg_parametros.ativo_instantaneo`; para tirar um jogo só, desative a modalidade.
- **Cadastro:** painel em JB → Instantânea (`InstantaneaModalidadeForm`), uma modalidade por
  jogo: multiplicador, quantidade de prêmios (`qtd_premios`, 1 a 10), máximo de palpites por
  aposta (`qtd_max_palpites`, vazio = sem limite), limite de palpite, limite de descarga e os
  dois limites da trava. A modalidade comum (JB → Modalidade) recusa jogo instantâneo.
- **Teto por pule** (decisão de 2026-12-24, B14: igual ao legado): a trava compara a previsão (uma
  colocação), não o prêmio do item. Do 1º ao 5º o item pode pagar até 5 vezes o teto; a soma do dia
  segura o total.
- **Janela de venda por área** (B18, desde 2026-12-24, como a localidade do app-base): hora inicial e
  final no cadastro da Área (Brasília, inicial incluída, final excluída, sem virar o dia); vazias =
  sem restrição. Vale para a venda e o `validar`; a Home e os resultados não mudam.
- **Sem liga/desliga por jogo** (B22). Pule reduzida é opção
  só do app (B21) e os relatórios os mostram no tipo 5 (B23).
- **Extração:** uma só para os quatro, marcada como instantânea no `ExtracaoForm` (hora 23:59,
  todos os dias, `premiacao_maxima` 10). Fica no `filtro_banca` 1 e não segue a regra dos 7
  sorteios abertos. Só vende, aparece na Home do app e mostra
  resultado nas áreas ligadas a ela em `cfg_area_extracao` (Áreas x Extrações), desde 2026-12-24.
  Área nova ou extração recriada começa desligada.
- **Venda:** bilhete separado (não mistura com outros jogos), sem escolher sorteio. Cada item
  ganha um sorteio próprio, com `qtd_premios` milhares. Colocação do 1º até `qtd_premios`.
  Palpites com 4, 3, 2 e 2 dígitos (grupo de 01 a 25); milhares sorteadas de 0000 a 9999. O item
  não pode cobrir todos os palpites do jogo (sempre ganharia). Palpite com `cfg_palpite_cotado`
  ativo a 0% é recusado, como no JB comum. Exige `chave_idempotencia`.
- **Apuração:** como Milhar, Centena, Dezena e Grupo comuns, sobre as milhares sorteadas. O app
  recebe `numeros_sorteados` e `premio_total` na resposta da venda.
- **Trava da banca:** por jogo. Se o item ganhar e a soma de prêmios do dia passar do máximo de
  prêmios diários (`limite_min_sorteio_diario`) ou a previsão do item (multiplicador × valor de
  uma colocação) passar do máximo por poule (`limite_min_sorteio_colocacao_diario`), o sorteio é
  refeito até sair sem prêmio (até 100 tentativas). Um lock
  transacional serializa as vendas instantâneas para a soma do dia não correr.
- **Cancelamento:** proibido pelo app. No painel (Consulta de Vendas), só Master e Administrador
  cancelam bilhete instantâneo, com motivo, sem item premiado (pago ou não) e com o dia do vendedor
  aberto; fica registrado em `system_change_log` e não gasta a cota de cancelamento do vendedor. Resultado do sorteio instantâneo é só leitura no painel.

## Cartela de dezenas (Quininha, Seninha, Lotinha)

O vendedor marca exatamente **"Qtd Números"** dezenas (`cad_modalidade.multiplicador`; ex.:
"Quininha 13" = 13 dezenas) numa cartela de 01 a `cad_modalidade.qtd_dezenas_grade` (editável por
modalidade no admin; Quininha e Seninha 80, Lotinha 25). Mesmo numa cartela de 80, a Quininha 13
aceita só 13 dezenas. Lotinha tem modalidades de 17 a 23 dezenas.

- "Qtd Números" vai no máximo a 67: a cartela é gravada como `01,02,...` (3n−1 caracteres) em
  `mov_jb_sort_palpite.palpite varchar(200)` (`Modalidade::validarCartela`).
- "Qtd Números" fica abaixo dos números da cartela (marcar todos ganha sempre quando a cartela é a
  maior da banca) e não fica abaixo
  do menor acerto premiado (`CartelaDezenas::minimoDezenas`: Quininha 3, Seninha 4, Lotinha 15).
- **Faixa efetiva (CR-05).** O sorteio sai de 01 até a **maior** `qtd_dezenas_grade` da banca (o
  universo, `Modalidade::gradeDaBanca`), mesmo para quem marca numa cartela menor. Com `q` marcadas
  e `s` sorteadas, os acertos possíveis vão de `max(0, q + s − universo)` a `min(q, s)`. Paga
  (`CartelaDezenas::pagaComAcertos`, espelho da trigger): `s` acertos = 1ª faixa; `s−1` = 2ª, ou 3ª
  se a 2ª está zerada; `s−2` = 3ª; Lotinha só a 1ª. Multiplicador zerado ou nulo não paga (a 1ª
  faixa ainda marca `ganhou_colocacao_01`, com prêmio R$ 0,00, e não cai para as de baixo). A configuração só
  vale se ao menos um acerto possível paga **e** ao menos um não paga
  (`CartelaDezenas::validarFaixas`: "nunca ganha" / "sempre ganha"); universo menor que `s`
  também é recusado ("não sorteia N dezenas distintas"). Ex.: Quininha 3 sem terno nunca ganha;
  cartela 6 com 5 marcadas e quina e quadra pagas sempre ganha.
- Onde vale: forms de modalidade (só com `ativo = S`; modalidade inativa salva para poder
  desligar uma histórica), `BilheteRestService::prepararJogo` (`validar` e `registrar`) e a edição
  da grade, que recusa se o novo universo deixar **outra** modalidade ativa, hoje válida, inválida
  (`Modalidade::validarFaixasDaBanca`, também ao desativar a modalidade: inativa conta no universo).
  As edições da mesma banca se serializam por `pg_advisory_xact_lock`. Nada corrige bilhete já
  vendido: o prêmio fica congelado.
- **Edição com aposta em aberto** (B29 e B30, decisão de 2026-12-24). Aposta em aberto = sorteio
  aberto e bilhete não cancelado.
  - Multiplicador das faixas: edição livre, vale só para venda nova. A apuração paga e escolhe a
    faixa pelo prêmio gravado na venda, também na correção de resultado. Faixa religada depois não
    premia quem comprou sem ela.
  - Universo (a maior cartela da banca): não muda, para menos nem para mais, enquanto houver aposta em
    aberto no jogo, porque mudaria a chance de quem já apostou. Mudar uma cartela menor, sem alterar a
    maior, continua livre. A correção de um resultado já encerrado usa o universo do dia da correção.
  - Qtd Números: edição livre. A apuração usa as dezenas gravadas no bilhete.
- **Valor mínimo da cartela** (B31, decisão de 2026-12-24): a venda recusa o valor em que alguma faixa
  ativa pagaria R$ 0,00 depois do arredondamento (`CartelaDezenas::valorMinimo`). Com a menor faixa em
  0,25 ou 0,36 o mínimo é R$ 0,02; em 0,10, R$ 0,05; de 0,50 para cima, R$ 0,01. Faixa zerada não conta.
- `cfg_parametros.sena_inc_quina|sena_inc_quadra|quina_inc_quadra|quina_inc_terno` **não têm efeito**
  (B33). No legado só existem no cadastro de parâmetros; nenhuma trigger, função ou view os lê. Quem liga e
  desliga a faixa é o multiplicador. Os campos ficam na tela por decisão de 2026-12-24.
- Diagnóstico antes de publicar o bloqueio (somente leitura):
  `php scripts/diagnostico-cartelas.php` lista as modalidades que passam a ser recusadas
  (`Modalidade::diagnosticarCartelas`). Modalidade incompatível já cadastrada deixa de vender até
  ser corrigida ou desativada; apostas em aberto seguem apuradas normalmente.
- Sorteadas por concurso: Quininha 5, Seninha 6, Lotinha 15 (`*ResultadoForm::DEZENAS`).
- Prêmios (`func_trg_mv_sorteio_qui_sen`): 1º = todas as sorteadas na cartela, 2º = todas menos 1,
  3º = todas menos 2 (só com `premio_colocacao_0N > 0` gravado na venda); só a maior faixa, sem acumular. Lotinha
  (`func_trg_mv_sorteio_lotinha`): só o 1º. O `registrar` grava `colocao_inicial..final` = 1..3
  (QUI/SEN) ou 1..1 (LOT), senão a trigger não marca `jogou_colocacao_02/03`.
- Prêmio = `multiplicador_colocacao_0N × valor` (ignora `cfg_area_cotacao`). O "possível retorno"
  que o app mostra é o 1º prêmio: `multiplicador_colocacao_01 × valor`.
- O prêmio fica congelado na venda (`mov_jb_sort_palpite.premio_colocacao_0N`). Na Lotinha o
  legado usa a cotação vigente na apuração: o valor só difere se a cotação mudar entre a venda e o
  sorteio.
- Com `cfg_parametros.ativo_quininha|ativo_seninha|ativo_lotinha = 'N'` o app não oferece o jogo e
  as telas do painel avisam e não gravam (`Parametros::exigirJogoLigado`).
- Dezenas com 2 dígitos: a apuração compara texto (`05` ≠ `5`).
- Validação: `app/service/jb/CartelaDezenas.php`. Contrato: [api-contract.md](../references/api-contract.md).

## Lançamento de resultado

Vale para o JB (`ResultadoForm`) e para Quininha, Seninha e Lotinha (`*ResultadoForm`). Regras em
`app/lib/util/ResultadoLancamento.php`; toda gravação passa por `ResultadoGravacao` (trava do sorteio,
prêmio pago e log). Quem apura os ganhadores são as triggers de `mov_sorteio`.

- **Quando:** só a partir de `data_sorteio + hora_sorteio`, no horário de America/Sao_Paulo.
- **Venda:** sorteio com números lançados não vende nem aparece no app, mesmo ainda aberto; limpar o
  resultado libera de novo, se a hora limite não passou. O lançamento espera as vendas em gravação e as
  apura (decisão da banca, 2026-12-23).
- **JB:** exatamente `cad_extracao.premiacao_maxima` milhares de 4 dígitos, como no legado.
- **Loterias:** 5, 6 ou 15 dezenas distintas de 2 dígitos, de 01 até a maior `qtd_dezenas_grade` das
  modalidades da banca (`Modalidade::gradeDaBanca`). Repetida daria prêmio errado: a trigger compara
  conjuntos e ignora duplicatas.
- **Encerrar** confere tudo de novo (pode haver resultado gravado antes destas regras).
- **Corrigir sorteio encerrado** (`ResultadoCorrecao`): só Master e Administrador, com motivo
  obrigatório. Mudar os números reapura os ganhadores; o sorteio continua encerrado.
- **Prêmio pago trava os números:** com algum prêmio do sorteio já pago
  (`mov_jb_sorteio.sorteado_pago = 'S'`), trocar, limpar e corrigir são recusados, com o sorteio aberto
  ou encerrado. Prêmio só é pago com o sorteio encerrado (ver
  "Caixa e prêmio pago"), então aberto com prêmio pago é só histórico. Não há estorno: resultado errado
  descoberto depois do pagamento exige intervenção no banco (Helder Macedo, 2026-12-26, B56).
- **Log:** lançar, limpar, encerrar e corrigir gravam em `system_change_log` (`operation` =
  `Resultado`, `columnname` = a ação, `pkvalue` = `sorteio_id`, números em `oldvalue`/`newvalue`; na
  correção o motivo vai no `newvalue`).
- Sorteio instantâneo é só leitura no painel.

## Valor do palpite (`mov_jb_sorteio.valor_palpites`)

`valor_palpites` é o valor de **uma aposta numa colocação**. As triggers
`func_trg_mov_jb_sorteio_previsao` (previsão) e `func_trg_mv_jb_sorteio_atualiza_palpites`
(prêmio por colocação em `mov_jb_sort_palpite`) calculam `multiplicador × valor_palpites`, então
gravar o valor digitado sem dividir infla previsão **e** pagamento.

**Base zero não vende** (decisão de Helder Macedo, 2026-12-27, B90): se `valor_palpites` arredonda para R$ 0,00
(R$ 0,02 em dez prêmios, R$ 1,00 em 264 combinações), a venda é recusada com aviso para aumentar o valor.

Quem calcula: `ApostaValorCalculator` (`app/service/jb/`), chamado por
`BilheteRestService::registrar`. Regra conferida contra o banco legado `jb` (~97% das linhas
batem; o resto são registros antigos com arredondamento diferente).

Entrada do app por item: `valor_palpite` (valor digitado por palpite) e `rateado`.

| Jogo | `total_sorteio` | `valor_palpites` |
|---|---|---|
| Número único (M, C, D, G, MI, CI, MC, MCI, MCD, CD, MB...) | `valor × palpites` (rateado) ou `valor × colocações × palpites` (por cada) | `total ÷ (apostas × colocações)` |
| Duque/Terno/Passe (`int_jogo.qtd_colocacao_premio > 1`) | `valor × palpites` | `total ÷ palpites` (colocações não dividem; o rateio é feito na apuração por `qtd_colocacao_premio`) |
| BIL | `valor × palpites` | `valor` |
| QUI, SEN, LOT (cartela) | `valor` (a cartela inteira é uma aposta) | `valor` |

- **colocações** = `colocao_final − colocao_inicial + 1`.
- **apostas** = linhas que a trigger gera em `mov_jb_sort_palpite`: 1 por palpite; MC e CD = 2;
  MCD = 3; MI/CI = permutações distintas de 4/3 dígitos; MCI = permutações de 4 + de 3.
- Exemplo: Milhar 1º ao 5º, 2 palpites, R$ 1,00 rateado: total R$ 2,00, `valor_palpites` 0,20,
  previsão `4000 × 0,20` = R$ 800 por colocação. Por cada: total R$ 10,00, `valor_palpites` 1,00.

**Valor mínimo** (A02, decisão de Helder Macedo em 2026-12-24; app-base `numValorMinimoAposta` e
`numValorMinimoPule`): cada modalidade pode ter um mínimo **por prêmio** (o valor de um palpite em uma
colocação: total ÷ (palpites × colocações), sem arredondar) e um **por aposta** (total do item). Vazio =
sem mínimo; igual passa. No rateio entre extrações, vale para a parte de cada uma. Cartela só tem o
mínimo por aposta. Não confundir com o `limite_venda`, que é o máximo do vendedor. Exemplo com mínimo por
prêmio de R$ 1,00, 1º ao 5º: "por todos" R$ 4,99 é recusado, R$ 5,00 passa.

**Rateio entre extrações** (A05, 2026-12-24): o servidor divide o total do item em centavos inteiros e o
resto vai para as primeiras extrações. O total do bilhete é o valor digitado, sem perder centavo.

**Milhar brinde automática** (A08, 2026-12-24; `app/service/jb/MilharBrinde.php`): só com a Milhar
Premiada ativa e o valor do prêmio (Administração › Parâmetros do Sistema) e o "Milhar Brinde a partir
de" (Configurações › Parâmetros). Bilhete cujo total de Jogo do Bicho alcança o mínimo (igual passa) ganha uma milhar
sorteada pelo servidor, que vale só no 1º prêmio, na extração que corre primeiro; um brinde por bilhete.
Cartela e instantâneo não têm. O item é da modalidade Milhar Brinde com valor zero (sem comissão); o
prêmio é o do parâmetro na hora da venda, não o multiplicador nem a cotação da modalidade. Mudar o
parâmetro depois não altera brinde já concedido. A modalidade fica inativa para não ser vendida avulsa.

**Mantido como estava** (Helder Macedo, 2026-12-24): valor elevado sem senha, só `limite_venda` (A03); "por
cada"/"por todos" livre em toda modalidade (A04); dias da semana só por extração (A06).

**Repetir aposta** (`repetir`): o bilhete não guarda o valor digitado nem a opção rateado/por cada.
O item volta `rateado` com `total_sorteio ÷ palpites` em até 10 casas; o total é arredondado em
centavos só no fim, então total e `valor_palpites` repetem o original. Itens "por cada" acima do
limite por palpite depois da conversão geram aviso.

**Limites de venda** (decisão de 2026-12-21, CR-13): valem `limite_palpite` (modalidade ou área),
`limite_venda` do vendedor, `qtd_max_palpites` e a colocação até `premiacao_maxima` (instantâneo:
`qtd_premios`). Valor igual ao limite passa. O `limite_palpite` é comparado com o **valor digitado** no
item, não com `total_sorteio` nem com `valor_palpites` (Helder Macedo, 2026-12-23, B63; o Java e as
triggers do legado não leem esse limite). A quantidade mínima/máxima de colocações por tipo de
jogo do app-base **não foi adotada** (sem cadastro no Zooloo nem no allsystem); a grade 1–10 segue.

## Comissão, cotação e Palpite Cotado

**Comissão da venda** (`func_trg_mv_jb_sorteio_comissao`, em `mov_jb_sorteio.comissao_sorteio`):
vale a primeira linha de `cfg_vendedor_mod_comissao` encontrada nesta ordem, igual ao legado
(configuração por área vence a do vendedor; regra
mantida por Helder Macedo em 2026-12-23, B47):

1. área (modalidade e vendedor vazios);
2. área + modalidade;
3. modalidade (área e vendedor vazios);
4. área + vendedor;
5. área + modalidade + vendedor;
6. senão, `cad_vendedor.comissao`.

Tela: Configurações › Vendedor Comissão Modalidade. Exige área ou modalidade; com vendedor, a área
gravada é a do vendedor. Uma linha por combinação.

**Cotação por área** (`cfg_area_cotacao`): troca o multiplicador da modalidade na venda
(`func_trg_mv_jb_sorteio_atualiza_palpites`). A cotação para TODAS as extrações (`extracao_id`
nulo) vence a da extração (regra do legado, mantida por Helder Macedo em 2026-12-23, B46). Não vale para Bilhetinho (prêmio por `multiplicador_colocacao_0N`), Qui,
Sen, Lot e instantâneas; os compostos MI/CI/MC/MCI/MCD/CD usam a cotação da Milhar, Centena e
Dezena. O combo da tela só oferece as modalidades em que a cotação vale.

**Palpite Cotado** (`cfg_palpite_cotado`): cotação especial para um palpite exato de uma
modalidade. A trigger compara o palpite como texto, então ele é gravado com o tamanho do jogo:
Milhar 4 dígitos, Centena 3, Dezena 2, Grupo de `01` a `25`. Só para Milhar, Centena, Dezena,
Grupo, Milhar Brinde e Milhar Brinde Progressiva (`PalpiteCotado::JOGOS`). Desde 2026-12-27 a
`previsao_premio` também aplica a cotação: vale o maior prêmio possível entre os palpites do item e, nos
compostos, a soma dos componentes do mesmo palpite.

## Apuração: cálculo e jogos liberados

Só existe o cálculo de sorteio 1 (`int_calculo_sorteio`, sorteio digitado); os de 2 a 6 não estão
cadastrados em nenhum banco. `PS` sem sufixo e `DDCOMB` não têm ramo de apuração: ficam inativos em
`int_jogo` e a venda é recusada (`BilheteRestService::SEM_APURACAO`). Só reativar com o ramo na
trigger e acerto e erro testados (Helder Macedo, 2026-12-23, B48/B53).

## Descarrego: o que é marcado como processado

Processar um palpite marca só as apostas não canceladas que jogaram aquela colocação, e só elas
ganham histórico em `data_jb_sort_palpite`. O legado marcava todas; o total descarregado é o mesmo
(Helder Macedo, 2026-12-23, B55).

## Pós-venda pelo app (cancelamento, reimpressão, pagamento)

O vendedor só vê, cancela, reimprime e paga os **próprios** bilhetes, então as flags `_outro` de
`cad_vendedor` (`pode_pagar_outro`, `pode_reimprimir_outro`, `pode_reimprimir_sort_*_outro`) não se
aplicam ao app. Regra em `app/service/jb/PosVenda.php` e `PagamentoPremio.php`.

- **Cancelar** (`pode_cancelar`): exige motivo (3 a 200 caracteres) e é recusado quando o bilhete
  já está cancelado, é instantâneo, tem prêmio pago, tem sorteio encerrado (cancelar depois do
  resultado seria escolher só os perdedores) ou é de um dia que o vendedor já fechou; depois valem
  o tempo desde a venda (`pode_cancelar_tempo`, `00:00:00` = sem limite) e a quantidade diária
  (`pode_cancelar_qtde`, 0 = sem limite).
- **Reimprimir** (`pode_reimprimir`): limite de vezes (`pode_reimprimir_qtde`), tempo desde a venda
  (`pode_reimprimir_tempo`, `00:00:00` = sem limite), bilhete premiado já pago só com
  `pode_reimprimir_sort_pago`, premiado ainda não pago só com `pode_reimprimir_sort_naopg`. Bilhete
  sem prêmio só depende de `pode_reimprimir`.
- **Pagar** pelo app só com `pode_pagar = 'S'` (NULL = não). O painel paga por qualquer vendedor.
- **Mudança de cadastro vale na hora** (decisão da banca, 2026-12-23): desativar o vendedor, reduzir o
  `limite_venda` ou tirar `pode_pagar` atinge também a venda que ainda espera sua vez e o pagamento que
  ainda espera o bilhete. Passada essa espera, o cadastro fica travado e quem o salva aguarda a venda ou o
  pagamento terminar.

## Caixa e prêmio pago

Decisões de Helder Macedo em 2026-12-26 (B34, B41, B13, B56, B66). Valem para `CaixaResumo`, `Coleta`,
`GeralFinanceiroList` e `GeralCaixaJbList`, que usam a mesma regra de pagador (`PagamentoPremio::SQL_PAGADOR`).

- **Quem pagou:** o prêmio sai do caixa do vendedor do usuário que pagou (`pago_usuario_id`). Pago pelo painel
  por quem não é vendedor, ou sem pagador (histórico), é da `BANCA` e **não** reduz o caixa nem o saldo de coleta
  do vendedor do bilhete.
- **Quando:** na data do pagamento (`pago_em`); sem data, na da venda. Bilhete cancelado depois também conta: o
  dinheiro saiu.
- **`GeralCaixaJbList`:** "Prêmio pago por" escolhe a data do pagamento (padrão) ou a da venda (o que já foi pago
  dos bilhetes vendidos no período). Vendas e "Valor Prêmio" são sempre pela data da venda e na linha de quem
  vendeu; por isso "Diferença" (prêmio − pago) pode ser negativa numa linha.
- **Diferenças que sobram:** os relatórios do painel têm a linha `BANCA`, que não existe no caixa nem na coleta;
  com filtro de área, o painel usa a área do bilhete, e o caixa soma tudo que o vendedor pagou. O saldo do
  `CaixaResumo` não desconta comissão; o da Coleta desconta.
- **Sorteio encerrado:** prêmio só é pago depois do encerramento, no app e no painel; instantâneo é exceção.
- **Dia fechado:** recusa o pagamento se o vendedor do bilhete ou o de quem paga fechou o dia. Master e
  Administrador reabrem o dia de hoje em Vendedores › Reabrir dia, com motivo; o resumo anterior fica em
  `system_change_log` (`tablename` = `mov_fechamento_dia`). Dias passados não reabrem.
- **Comprovante:** no reenvio, valor e data são os do pagamento; nome do vendedor e extração seguem o cadastro atual.

## Meio de pagamento da venda

Decisões de Helder Macedo em 2026-12-26. Desenho em [ADR-003](../design-docs/adr/ADR-003-pix-bilhete-so-depois-de-pago.md).

- **Dinheiro ou Pix.** O meio vale para o vendedor só se não estiver bloqueado na banca, na área nem no vendedor. O Pix
  nasce bloqueado na banca. App antigo, que não manda o meio, vende em dinheiro.
- **Pix:** mínimo de R$ 1,00 e 5 minutos para pagar. O bilhete só existe depois do pagamento confirmado. Confirmação
  atrasada vale enquanto o sorteio estiver aberto; depois da hora-limite, a venda é cancelada.
- **Estorno:** cartão, valor menor, hora-limite, venda cancelada antes de pagar e bilhete cancelado depois ficam em
  "Pago — estornar" (Cobranças Pix). O estorno é feito no app da InfinitePay e marcado na tela. O vendedor não devolve dinheiro.
- **Caixa e coleta:** o Pix conta como venda e gera comissão, mas sai do saldo do vendedor e do valor a recolher, porque
  caiu na conta da banca. A comissão dele vira crédito do vendedor. Caixa, Geral Caixa JB e Geral Financeiro mostram
  dinheiro e Pix separados; a coluna Total do Geral Financeiro é o resultado da banca, não o valor a recolher.
- **Fechamento do dia:** recusado com Pix no prazo ou em emissão.

## Coleta: saldo do ponto

Decisões de Helder Macedo em 2026-12-26 (B64, B65). A regra está em `app/service/jb/Coleta.php`; app e painel usam a mesma.

- **Ponto inativo com saldo** continua na carteira do gerente e aceita coleta e pagamento. Sai quando o saldo zera, mas
  ainda aparece nas datas em que teve lançamento, para o gerente poder excluir um lançamento errado do dia.
- **Início global** (Parâmetros do Sistema › Início da coleta): vazio soma todo o histórico, e o painel avisa. Deve ser
  preenchido na publicação.
- **Ponto que entra depois:** o cadastro do vendedor tem "Início da coleta" e "Saldo inicial" (positivo = o ponto deve;
  negativo = o gerente deve ao ponto). Vale a data mais recente entre a do ponto e a global, e o saldo inicial só conta
  se a data do ponto for a que vale (data igual conta). Só Master e Administrador editam; a mudança fica em
  `system_change_log` (`tablename` = `cad_vendedor`, `operation` = `Coleta`).
- **Relatórios › Coleta** (`ColetaList`, só leitura): saldos e lançamentos do dia. Master e Administrador veem todos os
  pontos, inclusive os de área sem gerente; o Gerente, só as áreas dele. O filtro por gerente usa o gerente atual da
  área; o lançamento mostra quem lançou.
- **Desempenho:** o saldo é somado a cada consulta. Com 100 pontos, 474 mil bilhetes e 36 mil lançamentos em um ano,
  `saldos` levou 217 ms (mediana). Saldo acumulado só se passar de 500 ms, com reconstrução após exclusão.

## Venda antecipada

O vendedor pode apostar em sorteios de hoje ou de datas futuras (escolhe a data num calendário
no app). Um bilhete pode ter sorteios de várias datas: cada sorteio é validado e gravado com a
própria data. Cada extração ativa e não instantânea mantém **7 sorteios
abertos**, só nos dias da semana configurados (ex.: só sábado → 7 sábados seguidos), todos com a
hora limite cadastrada na extração. Ao encerrar um, nasce outro no próximo dia válido.

Um sorteio é **vendável** enquanto estiver aberto e sem resultado lançado, `data_sorteio +
hora_limite` estiver no futuro (horário de Brasília) e a extração estiver ativa e ligada à área do vendedor. A mesma regra vale para listar
e para registrar a venda (`SorteioDisponibilidade`). No painel, mover um sorteio para uma data em
que a extração já tem outro aberto é bloqueado. Detalhes técnicos:
[schema-banco.md](../references/schema-banco.md),
[api-contract.md](../references/api-contract.md).

## Avisos ao vendedor (circulares)

Decidido pelo dono do produto em 2026-12-27 (B54). Não existe no allsystem nem no `jb`.

- **Quem cria:** Master e Administrador, em Configurações › Avisos ao vendedor. Texto simples: título até 100 e mensagem até
  1.000 caracteres.
- **Quem recebe:** vendedor ativo, pela área atual. Aviso sem área vale para todas. Coletor sem cadastro de vendedor não recebe.
- **Vigência:** início obrigatório e fim opcional, no horário de São Paulo. Sem fim, vale até ser desativado.
- **Leitura:** uma por usuário, no botão "Li". "Depois" fecha, e o aviso volta no próximo login ou abertura do app. Nunca
  bloqueia a venda.
- **Aviso já lido** não muda de título, mensagem, área ou início, nem é excluído: só o fim muda, ou ele é desativado. Para
  corrigir, criar outro.
- O painel mostra a quantidade de leituras, não os nomes.
