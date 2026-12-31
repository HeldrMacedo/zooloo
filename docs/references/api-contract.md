# Contrato REST

Este repo é **dono do contrato**. O app (`../app-zooloo`) registra o que consome em
`../app-zooloo/docs/references/backend-zooloo.md` — atualize os dois no mesmo ciclo.

Base: `http://localhost/rest.php` (dev). Roteador chama `Classe::metodo`.
Envelope: `{ "status": "success"|"error", "data": ... }`.

## Autenticação (`app/service/auth/ApplicationAuthenticationRestService.php`)

| Método | Bearer? | Descrição |
|---|---|---|
| `login` | Não | Devolve `token` (access), `refresh_token`, `user`, `vendedor` + `permissoes`. Excesso de falhas: 429. Servidor sem onde contar as falhas: 503 `Login indisponível no momento. Avise o suporte.` |
| `refreshToken` | Não | Rotaciona o par a partir de `refresh_token` (revoga o antigo); confere o terminal |
| `validateToken` | — | Valida access token (checa `jti` não revogado) |
| `logout` | Sim | Revoga o access do Bearer e os `token`/`refresh_token` do corpo. Sem o `refresh_token` no corpo, ele continua válido. Falha ao gravar responde `success: false` |
| `logoutAll` | Sim | Revoga todos os tokens ativos do usuário |
| `trocarSenha` | Sim | Troca a senha (só pelo app); revoga todas as sessões e devolve par novo |
| `getToken` | — | Legado do template |

Tokens:
- **access:** JWT com `jti`, TTL `ACCESS_TTL_SECONDS` = 86400 s (24 h;
  [ADR-002](../design-docs/adr/ADR-002-ttl-access-token-24h.md)).
- **refresh:** JWT com `jti`, TTL `REFRESH_TTL_SECONDS` (30 dias), persistido em
  `mob_auth_token` e revogável. Rotação obrigatória; reuso de refresh já rotacionado revoga a
  árvore inteira (replay detection).
- `refreshToken` valida o terminal do token como no login (desde 2026-12-23): bloqueado, excluído, com
  serial trocado ou de outro vendedor responde HTTP 200 com `{ success: false, message }` (`Terminal
  bloqueado.`, `Terminal não cadastrado...`, `Terminal vinculado a outro vendedor.`, `Terminal
  alterado. Faça login novamente.`). Nenhum token é revogado; os campos da resposta não mudaram.
- HS256, chave `APPLICATION_NAME + APP_SEED` (variável de ambiente; trocar derruba todas as sessões,
  ver [configuracao-ambiente.md](../design-docs/configuracao-ambiente.md)).
- Login resolve `system_users.id -> cad_vendedor.usuario_id` e devolve as flags do vendedor.
- Login também devolve `coletor` (`{ coletor_id, nome, area_id }`, de `cad_coletor.usuario_id` com `ativo = 'S'`) ou `null` (`outras_areas` saiu em 2026-12-26). É o perfil que habilita a Coleta. Coletor sem `cad_vendedor` loga em terminal `multi_usuario = 'S'` e não recebe `warning`.
- Erro de login é genérico (evita enumeração de usuário).
- `login` não diferencia maiúsculas (desde 2026-12-09): `Fulano` e `fulano` são o mesmo usuário.
  O backend grava o login em minúsculas e devolve `user`/`login` como está gravado.
- Rate limit (`AuthRateLimiter`, arquivos em `tmp/ratelimit/`): por login (em minúsculas) 5/5 min com bloqueio
  de 15 min; por IP 20/5 min. Config em `application.php -> rate_limit`.
- `_auth` (injetado pelo `rest.php`) = `{ id, login, name, email }` + `terminal_id`/`serial`
  quando o access veio de login mobile.

### `trocarSenha`

Params planos: `senha_atual`, `nova_senha` (confirmação fica na tela do app). Exige token com
binding de terminal (login mobile); sem ele, 422 `A troca de senha é feita só pelo app.`.
Regra simples: 4 a 72 caracteres, diferente da atual; **não** aplica `validate_strong_pass`
(regra do painel). Senha atual confere com `password_hash` ou md5 legado.

Resposta: `{ success, message, token, expires_at, refresh_token, refresh_expires_at }`. Todos os
tokens do usuário são revogados (`revoked_reason = 'password_change'`) e o par devolvido mantém
o mesmo terminal: o aparelho que trocou segue logado (o app grava o par novo), os outros caem com
401 no próximo request.

Erros 422: `Informe a senha atual e a nova senha.`, `A nova senha deve ter pelo menos 4
caracteres.`, `... no máximo 72 caracteres.`, `A nova senha deve ser diferente da atual.`,
`Senha atual incorreta.`, `Usuário inativo.`. Senha atual errada conta no `AuthRateLimiter` num
bucket próprio (`trocar_senha:<id>`, não trava o login; o bucket de IP é comum); bloqueado
responde **429** `Muitas tentativas. Tente novamente em N minuto(s).`.

Segurança em `rest.php`: `_auth` do corpo da requisição é descartado (só o token Bearer validado o define); CORS por `CORS_ALLOWED_ORIGINS` (`*` só em dev); sem
`Authorization` -> 401 JSON; erro interno não vaza mensagem com `debug='0'`.

O header `X-App-Version` (versionCode do Android) é lido por `AppVersao::lerHeader` e vira
`$request['_app_versao']` (int positivo ou `null`); o `_app_versao` que porventura venha no corpo
da requisição também é descartado (mesmo tratamento do `_auth`). `Access-Control-Allow-Headers`
inclui `X-App-Version`. `BilheteRestService::registrar` responde **422** com a mensagem exata
`Versão do app desatualizada. Atualize o app para continuar vendendo.` quando falta o header ou a
versão enviada está abaixo de `cfg_parametros.app_versao_minima` (`NULL` = sem bloqueio) — ver
nota na seção do método abaixo. Só a venda nova é afetada; consulta (`porChave`, `porAutorizacao`,
`detalhe`, `lista`), caixa e pagamento continuam liberados abaixo da mínima.

Erros de regra de negócio (`BusinessException`, `app/lib/util/`) respondem **HTTP 422** com
`{ status: 'error', data: '<mensagem para o usuário>' }` mesmo com `debug='0'`. Hoje: período
inválido do caixa, `Dia fechado...`, `O dia mudou...`, as validações de `trocarSenha` e, desde 2026-12-21 (CR-15), todas as
recusas do `BilheteRestService` (exceto o conflito de `vendedor_esperado`, que é **409**, inclusive depois da venda gravada; limite de venda e por palpite, sorteio encerrado, terminal, item inválido, cancelamento,
bilhete inexistente ou de outro vendedor, com a mesma mensagem). Erro técnico continua 500 `Erro interno`; também são 500,
de propósito, `Vendedor não encontrado` e qualquer falha ao montar a resposta depois de a venda gravada, para o app
não dar como recusada uma venda que pode existir.

Desde 2026-12-23 (B24) as recusas dos demais serviços da allowlist também são 422 (antes, 500 `Erro interno` com
`debug='0'`): `Usuário não autenticado` (chamada com `rest_key`, sem usuário) e `Vendedor não encontrado` em
`CaixaRestService`, `FechamentoDiaRestService`, `ModalidadeRestService::disponiveis`, `PremioRestService`,
`ResultadoRestService`, `SorteioRestService` e `TerminalRestService`; `Usuário não autenticado` no `ColetaRestService`; `sorteio_id é obrigatório` e `Sorteio não encontrado
ou não está aberto` (`disponiveis`); as validações de data e `filtro_banca` do `SorteioRestService`; e o serial
obrigatório e as recusas de terminal do `TerminalRestService`. Exceção: `PremioRestService::pagar` mantém
`Vendedor não encontrado` como 500, porque no reenvio o prêmio pode já estar pago e o app trocaria a chave.
O formato dos valores não mudou (números em reais).

Doc completa do fluxo (diagrama, checklist de produção):
`../app-zooloo/docs/design-docs/autenticacao.md`.

## Serviços de negócio (`app/service/rest/`)

**Allowlist:** `rest.php` só executa os pares classe/método de `RestEndpoints::MAPA`
(`app/service/rest/RestEndpoints.php`). Qualquer outro (classe de tela, CRUD do template,
helper público, `ApplicationAuthenticationRestService::getToken`) responde **404**
`Endpoint not found`, mesmo com token válido ou `rest_key`. Endpoint novo precisa entrar no mapa
e nesta tabela. O app guarda uma cópia do mapa e dos métodos `public static`
(`../app-zooloo/docs/generated/rest-catalogo.json`): mudou, faça o commit aqui e rode
`npm run rest:exportar` lá.

| Classe | Métodos | Usado pelo app? |
|---|---|---|
| `BilheteRestService` | `registrar`, `validar`, `porChave`, `resolverPendencia`, `porAutorizacao`, `cancelar`, `detalhe`, `repetir`, `lista` | todos |
| `PremioRestService` | `situacao`, `pagar` | sim (bilhete → Pagar prêmio) |
| `SorteioRestService` | `abertos`, `datas` | sim |
| `ModalidadeRestService` | `listar`, `disponiveis`, `jogos` | `listar`, `jogos` |
| `ResultadoRestService` | `recentes` | sim (menu → Relatórios → Resultados) |
| `CaixaRestService` | `resumo` | sim (menu → Relatórios) |
| `FechamentoDiaRestService` | `situacao`, `fechar` | sim (menu → Fechamento do dia) |
| `ColetaRestService` | `saldos`, `lancamentos`, `lancar`, `excluir` | em desenvolvimento (app: menu → Coleta, só coletor) |
| `PagamentoRestService` | `meios`, `status` | sim (venda) |
| `VendedorRestService` | `me` | sim (menu → Conta → Meu perfil); sem vendedor ativo = 422; `comissao` é `null` quando `exibe_comissao <> 'S'` (mesmo campo no `vendedor` do login) |
| `CircularRestService` | `pendentes`, `marcarLida` | sim (home, depois do login e ao voltar para o app) |
| `TerminalRestService` | `registrar` | não |
| `VendasJbRestService` | `relVendasJb`, `getNsu`, `pegarDetalhesVendas`, `consultaVendasJb`, `buscarNsu`, `buscarDetalhes` | não; **fora da allowlist** (404) |
| `AppVersaoRestService` | `info` | sim (público, sem Bearer) |

### `CaixaRestService::resumo`

Resumo financeiro do **vendedor autenticado** (nunca aceita `vendedor_id` do cliente). Base de
Caixa, Movimento do dia e Comissão do app.

Body (todos opcionais), em ordem de prioridade: `data_inicio`, `data_fim` (`YYYY-MM-DD`; `data_fim`
ausente = `data_inicio`); `data` (contrato antigo, vale para os dois extremos); `dias` (1–93: os
últimos N dias terminando **hoje no servidor** — o app usa para "7 dias"/"30 dias", sem depender do
relógio do aparelho). Sem nada = hoje no servidor. Erros (422): formato inválido, `data_inicio`
posterior a `data_fim`, período acima de 93 dias, `dias` fora de 1–93.

Resposta: `data` (= `data_inicio`), `data_inicio`, `data_fim`, `vendedor_id`, `vendedor_nome`,
`exibe_comissao` (`S`/`N` — o app esconde comissão quando `N`), `qtde_bilhetes`, `qtde_cancelados`,
`total_vendido`, `total_cancelado`, `total_liquido`, `total_comissao` (`null` quando
`exibe_comissao <> 'S'`: quem não vê a comissão não a recebe; vale a permissão **atual**, também em
`FechamentoDiaRestService`), `total_pix`, `total_dinheiro` (os dois desde 2026-12-26; ausentes no retrato de
fechamento anterior), `total_premios_pagos`,
`saldo_liquido`, `por_extracao[]` (`extracao_id`, `extracao_descricao`, `qtde_bilhetes`,
`total_vendido`), `por_modalidade[]` (`modalidade_id`, `modalidade`, `sigla`, `qtde_bilhetes`,
`total_vendido`). Valores em reais, arredondados a 2 casas.

Fórmulas (`app/service/jb/CaixaResumo.php`): `total_liquido = total_vendido - total_cancelado`;
`total_pix` = bilhetes ativos pagos no Pix; `total_dinheiro = total_liquido - total_pix`;
`saldo_liquido = total_dinheiro - total_premios_pagos` (o Pix cai na conta da banca) — a comissão **não** é descontada do saldo,
vem à parte em `total_comissao`.

Regras: `total_comissao` ignora bilhetes cancelados; `total_premios_pagos` soma os prêmios que **o próprio vendedor
pagou** no período (`mov_jb_sorteio.pago_usuario_id` e `pago_em`; sem data, pela data da venda — mesma regra da
Coleta e dos relatórios Geral Financeiro e Geral Caixa JB do painel; conta mesmo se o bilhete foi cancelado
depois). Desde 2026-12-26 o prêmio que a banca pagou pelo painel, ou o histórico sem pagador, não entra; `por_extracao` e
`por_modalidade` só contam bilhetes ativos.

### `ColetaRestService`

Coleta do **coletor/gerente** (`cad_coletor`) sobre os pontos (vendedores) da carteira dele: os
vendedores das áreas do gerente (`cfg_coletor_area` ativa; cada área tem no máximo um
gerente). Desde 2026-12-26 o vendedor **inativo** continua na carteira, e aceita coleta e pagamento, enquanto o
saldo for diferente de zero ou houver lançamento na data consultada. Desde 2026-12-05 `cad_vendedor.coletor_id` segue o
gerente da área (migration `2026-12-05_gerente_areas.sql`).
Usuário que não é coletor ativo recebe 422 `Acesso restrito ao coletor.`. Regras e fórmulas em
`app/service/jb/Coleta.php`; o app só exibe o que volta. Params planos (não usa o envelope `data`);
`data` é sempre `YYYY-MM-DD` (padrão hoje no servidor).

- `saldos` (`data?`) → `{ data, saldo_desde, pontos[], totais }`. `saldo_desde` = início da coleta
  (`cfg_parametros.coleta_data_inicio`, `YYYY-MM-DD`) ou `null` (sem corte). Ponto: `vendedor_id`, `nome`, `ativo` (boolean, desde 2026-12-26), `saldo_dia`,
  `acertado_dia`, `saldo_atual`, `tipo_sugerido` (`coleta` se `saldo_atual > 0`, `pagamento` se `< 0`,
  `null` se zero), `ultima_venda`. Totais: `qtd_pontos`, `saldo_dia`, `acertado_dia`, `saldo_atual`,
  `a_coletar` (soma dos positivos), `a_pagar` (soma dos negativos em módulo).
- `lancamentos` (`data?`) → `{ data, lancamentos[], totais }`, mais recentes primeiro. Item = recibo
  (campos de `lancar`) + `permite_exclusao` (lançamento do próprio coletor, feito hoje). Totais:
  `quantidade`, `coleta`, `pagamento`.
- `lancar` (`lancamentos[]`) → `{ lancamentos[] }`. Item de entrada: `chave` (obrigatória, até 64
  caracteres, gerada pelo app uma vez por lançamento), `vendedor_id`, `tipo` (`coleta`|`pagamento`),
  `valor` (> 0, 2 casas, até 9.999.999,99), `observacao?` (até 200). Lote de 1 a 100 itens, **tudo
  ou nada** (uma transação). Individual = lote de 1. Recibo de saída: `lancamento_id`, `vendedor_id`,
  `vendedor_nome`, `tipo`, `valor`, `observacao`, `data_hora`, `coletor_id`, `coletor_nome`,
  `saldo_atual` (do ponto após o lote; `null` se o ponto já saiu da carteira), `repetido`.
- `excluir` (`lancamento_id`) → `{ excluido, lancamento_id }`. Só o próprio coletor e só no dia do
  lançamento (422 `O lançamento só pode ser excluído no dia em que foi feito`); outro coletor ou id
  inexistente = 422 `Lançamento não encontrado`. A trigger estorna `mov_caixa`. A chave do lançamento
  excluído fica consumida (`mov_coleta_chave_excluida`).

Idempotência: `chave` é única **por coletor** (`uq_caixa_lancamentos_chave`) e não expira. Reenviar a
mesma chave com o mesmo ponto, tipo e valor devolve o recibo **original** (data, hora e observação
gravadas; a observação do reenvio é ignorada) com `repetido: true` e não grava de novo, mesmo que o
ponto tenha saído da carteira depois. Com ponto, tipo ou valor diferentes responde 422 `Chave de
lançamento já usada com outros dados`. Chave de lançamento excluído responde 422 `O lançamento N já
foi registrado e depois excluído; confira em Lançamentos do dia`. Lançamentos e exclusões no mesmo
ponto são serializados (`pg_advisory_xact_lock`).

Saldo (por ponto): `a recolher = Σ(total do bilhete - comissão)` dos bilhetes ativos `- prêmios que o ponto pagou`
(o que a banca pagou pelo painel não entra, desde 2026-12-26);
`saldo_atual = a recolher - (coletas - pagamentos)` de `saldo_desde` (inclusive; `null` = todo o
histórico) até o **fim da `data` pedida** (consultar um dia passado mostra o saldo daquele dia);
ponto com início próprio (`cad_vendedor.coleta_data_inicio` não anterior a `saldo_desde`) soma a partir dessa data, mais o
`coleta_saldo_inicial`, já incluído em `saldo_atual`; `saldo_dia`/`acertado_dia` só da data. Prêmio conta pela data do pagamento (`pago_em`; sem data, pela venda). Somas em centavos. Positivo = o ponto deve ao coletor (sugere coleta); negativo = o coletor deve ao ponto
(sugere pagamento). Coleta = `mov_caixa_lancamentos` `tipo_dc = 'D'` (operação `COLETA`); pagamento
= `'C'` (operação `PAGAMENTO COLETA`).

### `FechamentoDiaRestService`

Fechamento manual do dia do **vendedor autenticado** (legado: `FechamentoDiaManualActivity`).
O dia é sempre hoje em America/Sao_Paulo (data do servidor).

- `situacao` → só leitura. `{ data, fechado, fechado_em, ja_fechado }` (`ja_fechado` = `fechado`).
  Com o dia fechado traz também `resumo`: o **retrato gravado no fechamento** (não é recalculado).
  É o que a reimpressão do comprovante usa. O retrato guarda o valor contábil; na saída, `situacao`
  e `fechar` aplicam a permissão **atual** (`resumo.exibe_comissao` = perfil de agora e
  `resumo.total_comissao = null` se `exibe_comissao <> 'S'`). Trocar a permissão não altera totais nem
  o retrato gravado.
- `fechar` → idempotente. Body opcional `data` (`YYYY-MM-DD`, o dia que o usuário viu na tela): se
  não for hoje no servidor responde 422 `O dia mudou desde que a tela foi aberta...` e não fecha
  nada. Resposta: a mesma forma de `situacao`, sempre com `resumo` (= `CaixaRestService::resumo` de
  hoje no instante do fechamento, gravado em `mov_fechamento_dia.resumo`). `ja_fechado: true` quando
  o dia já estava fechado; `fechado_em` e `resumo` mantêm os originais.

Efeito: com o dia fechado, `BilheteRestService::registrar` responde 422 `Dia fechado. Novas vendas
só a partir do próximo dia.` A trava é por vendedor e por data: o dia seguinte abre sozinho e não há
"reabrir" pela API. No painel, Master e Administrador reabrem o dia de hoje com motivo (`FechamentoReabertura`, desde
2026-12-26): `situacao` volta a `fechado: false` e um novo `fechar` grava outro `resumo`. O cancelamento de bilhete do dia fechado também é recusado (ver `BilheteRestService::cancelar`).

Concorrência (`app/service/jb/FechamentoDia.php`): venda e fechamento do mesmo vendedor são
serializados por advisory lock de transação (venda compartilhado, fechamento exclusivo). Uma venda
ou entra antes do fechamento — e no `resumo` gravado — ou é recusada; nunca passa depois.

### `BilheteRestService::registrar`

Body: `{ terminal_id, nome_cliente?, fone_cliente?, meio_pagamento?, jogos: [...] }`. `meio_pagamento` é `DINHEIRO`
(padrão) ou `PIX`; ver [Pagamento no Pix](#pagamento-no-pix-pagamentorestservice). Cada jogo:

| Campo | Tipo | Observação |
|---|---|---|
| `sorteio_id` | int | sorteio aberto para a área do vendedor |
| `ratear_sorteios` | int[] | opcional, no lugar de `sorteio_id` (desde 2026-12-24): o valor do item é dividido entre estes sorteios |
| `modalidade_id` | int | |
| `palpites` | string[] | |
| `colocacao_inicial`, `colocacao_final` | int | padrão 1 |
| `valor_palpite` | number | valor digitado **por palpite** (> 0) |
| `rateado` | bool | opcional, padrão `true`. `true` = valor dividido entre as colocações; `false` = "por cada", valor cobrado em cada colocação |

**Rateio entre extrações** (`ratear_sorteios`): `valor_palpite` é o valor **digitado**; o servidor
calcula o total do item, divide em centavos inteiros e põe o resto nos primeiros sorteios da lista
(R$ 10,00 em 3 = 3,34 + 3,33 + 3,33), gravando um item por sorteio. O `limite_palpite` e os mínimos
valem para a parte de cada extração. 422: `Extrações do rateio inválidas.` (vazia, repetida ou com
id inválido) e `Esta aposta não pode ser dividida entre extrações.` (cartela e instantâneo). O formato
antigo, com `sorteio_id` e o valor já dividido pelo app, continua aceito.

**Valor mínimo** (`cad_modalidade.valor_minimo_premio` e `valor_minimo_aposta`, desde 2026-12-24;
nulo = sem mínimo, igual passa). 422: `O valor mínimo por prêmio é R$ X nesta modalidade. Verifique o
valor, os palpites e os prêmios.` e `O valor mínimo por aposta é R$ X. Valor apostado: R$ Y`. Valem
para todos os jogos, no `registrar` e no `validar`. Regra:
[dominio.md § Valor mínimo](../product-specs/dominio.md).

**Milhar brinde** (desde 2026-12-24): com o brinde ligado em `cfg_parametros` e o total do Jogo do Bicho
no bilhete a partir de `valor_milhar_brinde`, o servidor grava mais um item em `sorteios[]`:
`modalidade_sigla` `MB`, `total_sorteio` 0, uma milhar sorteada, colocação 1 a 1 e `previsao_premio`
igual ao prêmio. O cliente não pede nem calcula o brinde: mostra o que veio. O reenvio da mesma chave
devolve o mesmo brinde, e `repetir` não o devolve.

O backend calcula `total_sorteio` e `valor_palpites` (valor de uma aposta numa colocação, base
de previsão e pagamento) — regra em
[dominio.md § Valor do palpite](../product-specs/dominio.md). A resposta (igual a `detalhe`)
traz por item `modalidade_sigla` (`int_jogo.abreviacao`), `palpites` (array com os palpites
brutos gravados em `mov_jb_sorteio`), `valor_palpites`, `total_sorteio` e `previsao_premio`;
para exibir o valor pago pelo item use `total_sorteio`.

`registrar` recusa modalidades sem apuração em `func_trg_mv_sorteio_regular` (`PS` sem
sufixo e `DDCOMB`, também inativos em `int_jogo`) com `Modalidade X não pode ser vendida: o sorteio não apura este jogo`,
modalidade com `cad_modalidade.ativo <> 'S'` (qualquer jogo) com `Modalidade inativa.` e item cujo
total arredonda para zero (ex.: R$ 0,01 rateado em 3 extrações) com `Valor da aposta abaixo de R$ 0,01.`
Desde 2026-12-27 recusa também (422; no `validar`, resposta normal com `valido: false` e a mensagem em `erros[]`):

- item cuja base do prêmio (`valor_palpites`) arredonda para zero, com ou sem rateio entre extrações:
  `Valor muito baixo para esta aposta: dividido entre os prêmios e as combinações, o prêmio seria R$ 0,00. Aumente o valor.`
- duque, terno e passe (`qtd_colocacao_premio > 1`) fora da janela da modalidade, do 1º ao N do sufixo `1/N` ou ao 5º
  sem sufixo: `Colocação inválida: esta modalidade vale do 1º ao Nº.`

Cada item precisa estar numa extração do mesmo jogo da modalidade (`cad_extracao.filtro_banca` =
`int_jogo.filtro_banca`); senão 422 `A extração escolhida não é deste jogo.` Se a extração tem
linhas em `cfg_extracao_modalidade`, só as modalidades listadas são vendidas (sem linhas = todas);
senão 422 `Modalidade não disponível nesta extração.`

**Jogo do Bicho comum** (fora a cartela e o instantâneo; desde 2026-12-14, `PalpiteJb`). Regras
(422 com a mensagem entre aspas; `X` = palpite recusado):

- formato pela sigla e `int_jogo.tamanho_max`, depois de tirar os espaços das pontas (o palpite
  gravado vem sem eles): fixas (M, C, D, MC, MCD, CD, MB, MBP) com exatamente N dígitos, "O
  palpite deve ter N dígitos: X"; G de `01` a `25`, "O grupo deve ser de 01 a 25: X"; invertidas
  (MI, CI, MCI) de 4 (CI: 3) a `tamanho_max` dígitos, "O palpite deve ter de N a M dígitos: X";
  duque/terno (DG, TG, DD, TD, PS1/2, GCOMB, DD3L*, TD3L*) em partes de 2 dígitos separadas por
  `x`, "Informe N números de 2 dígitos (grupos|dezenas): X", "Cada grupo deve ser de 01 a 25: X"
  (siglas DG, TG, PS e GCOMB) e "O palpite não pode ter grupos|dezenas repetidos: X" (GCOMB e
  DD3L*/TD3L* aceitam repetido); sigla sem regra, "Modalidade não disponível";
- "Palpite repetido: X" no mesmo item;
- quantidade até `cad_modalidade.qtd_max_palpites` (nula = sem limite): "Esta modalidade aceita no
  máximo N palpite(s) por aposta.";
- colocação de 1 até `cad_extracao.premiacao_maxima` (vem no `abertos`) e inicial ≤ final:
  "Colocação inválida: esta extração paga do 1º ao Nº." (com 1: "só o 1º.");
- palpite em `cfg_palpite_cotado` ativo com `cotacao = 0` (nos compostos, pelo componente, como em
  `palpites_cotados` do `listar`): "Número N indisponível", com N = número cotado.

**Quininha, Seninha e Lotinha (cartela).** `palpites` = as dezenas marcadas, uma por posição
(`["01","05",...]`). Regras (422 com a mensagem entre aspas):

- exatamente `qtd_dezenas` dezenas da modalidade (`cad_modalidade.multiplicador`): "Marque
  exatamente N dezenas.";
- cada uma com 2 dígitos: "Dezena inválida: X. Use 2 dígitos.";
- entre 01 e `qtd_dezenas_grade`: "Dezena X fora da cartela (01 a NN).";
- sem repetir: "Dezena repetida: X.";
- jogo ligado (`int_jogo.ativo` e `cfg_parametros.ativo_<jogo>`, mesma regra de `jogos`):
  "Quininha não está liberada para venda.";
- modalidade com chance de prêmio e de não ganhar nas faixas pagas, sobre a maior cartela da banca
  (`validar` e `registrar` iguais, desde 2026-12-21): "Qtd Números (N) nunca ganha: ..." ou
  "Qtd Números (N) sempre ganha: ..." ou "Cartela de N números não sorteia S dezenas distintas.".
  Configuração histórica incompatível deixa de vender até o painel corrigi-la; o app só exibe a
  mensagem (nenhum cálculo novo no app);
- valor em que toda faixa ativa paga ao menos R$ 0,01 (`validar` e `registrar`, desde 2026-12-24):
  "Valor mínimo desta cartela: R$ X,XX. Abaixo disso, uma faixa de prêmio pagaria R$ 0,00.".

O backend grava as dezenas em ordem crescente, num único palpite (`palpites_quantidade = 1`),
ignora `colocacao_*` e `rateado` e fixa as colocações que a trigger apura (Quininha/Seninha 1º ao
3º, Lotinha 1º). `total_sorteio = valor_palpites = valor_palpite` (a cartela é cobrada uma vez).

**Jogos instantâneos (Milhar, Centena, Dezena e Grupo; siglas `MINST`, `CINST`, `DINST`,
`GINST`; tipo de jogo `filtro_banca` 5).** O resultado sai na venda: cada item ganha um sorteio
próprio na extração instantânea, já fechado e apurado, e a resposta do `registrar` já traz os
números e o prêmio. Regras (422 com a mensagem entre aspas):

- sem `sorteio_id` (ausente ou 0; um valor enviado é ignorado);
- bilhete só de instantâneos (os quatro misturam entre si): "Jogo instantâneo é vendido em
  bilhete separado." (no `validar`, vem em `erro_geral`);
- jogo ligado (`int_jogo.ativo` e `cfg_parametros.ativo_instantaneo`): "Jogo instantâneo não está
  liberado para venda.";
- extração instantânea cadastrada no painel: "Jogos instantâneos não estão configurados."; e
  ativa (`cad_extracao.ativo`): "Jogo instantâneo não está liberado para venda.";
- extração instantânea ligada à área do vendedor (`cfg_area_extracao`, desde 2026-12-24): "Jogo
  instantâneo não está liberado para a sua área.";
- dentro da janela da área (`cad_area.instantaneo_hora_inicial/final`, vazias = sem restrição):
  "Fora do horário de venda do jogo instantâneo (das HH:MM às HH:MM).". O reenvio de um bilhete já
  gravado continua respondendo;
- `chave_idempotencia` obrigatória (sem ela o reenvio sortearia de novo): "Bilhete instantâneo
  precisa da chave_idempotencia.";
- palpite com os dígitos do jogo: Milhar 4, Centena 3, Dezena 2, Grupo `01` a `25` com dois
  dígitos. Erros: "Milhar inválida: X", "Centena inválida: X", "Dezena inválida: X", "Grupo
  inválido: X"; repetido no item: "Milhar repetida: X" (e "Centena repetida", "Dezena repetida",
  "Grupo repetido"); a milhar `0000` vale (o sorteio vai de `0000` a `9999`);
- o item não pode ter todos os palpites do jogo (10000 milhares, 1000 centenas, 100 dezenas, 25
  grupos), porque sempre ganharia: "A aposta não pode ter todos os palpites possíveis do jogo.";
- quantidade de palpites até `cad_modalidade.qtd_max_palpites` (nula = sem limite): "Esta
  modalidade aceita no máximo N palpite(s) por aposta.";
- colocação de 1 até `cad_modalidade.qtd_premios`: "Colocação inválida: escolha do 1º ao Nº
  prêmio." (ou "escolha só o 1º prêmio.");
- palpite em `cfg_palpite_cotado` ativo com `cotacao = 0`, como no JB comum: "Número N
  indisponível";
- a trava da banca não encontrou sorteio dentro do limite (a aposta sempre premiaria acima dele):
  "Não foi possível fazer o sorteio desta aposta dentro do limite da banca. Diminua o valor ou a
  quantidade de palpites." Nada é gravado.

Valor como no JB (`rateado` e colocações valem). O reenvio com a mesma `chave_idempotencia`
devolve o mesmo bilhete e os mesmos números, sem sortear de novo: em erro de rede, reenvie com a
mesma chave. `mov_jb.sorteios_ids` lista os sorteios de todos os itens.

**Campos do `detalhe`** (valem para todo bilhete; também na resposta de `registrar`, `porChave` e
`porAutorizacao`):

- por item em `sorteios[]`: `instantanea` (bool, item da extração instantânea),
  `numeros_sorteados` (`[{ posicao, numero, grupo, grupo_descricao }]`, mesmo formato de
  `ResultadoRestService::recentes`; `[]` enquanto o sorteio não sai) e `sorteado_colocacao`
  (texto gravado pela apuração; `'0'` = nenhuma);
- no bilhete: `meio_pagamento` (`DINHEIRO` ou `PIX`, desde 2026-12-26);
- no bilhete: `premio_total` (soma de `sorteado_valor` dos itens).
- no bilhete: `pule`, os textos do comprovante lidos de `cfg_parametros` na hora da chamada (a
  reimpressão mostra o parâmetro vigente, não o da venda; `app/service/jb/PuleParametros.php`):

  ```json
  "pule": {
    "nome_banca": "Zooloo",
    "dias_reclamacao": 6,
    "milhar_brinde": { "valor_minimo": "5.00", "valor_premio": "300.00" }
  }
  ```

  `dias_reclamacao` = `dias_prazo_premio`, o mesmo prazo do pagamento (`PagamentoPremio::prazoDias`,
  6 sem parâmetro). `milhar_brinde` traz `valor_milhar_brinde` ("a partir de") e
  `valor_milharpremiada` ("no valor de") em string decimal; é `null` com
  `ativo_milharpremiada <> 'S'`, com um dos valores nulo, com prêmio zero, sem a modalidade Milhar
  Brinde cadastrada e em bilhete sem Jogo do Bicho (cartela ou instantâneo). Se o bilhete ganhou o
  brinde, `valor_premio` é o prêmio concedido na venda, mesmo que o parâmetro mude.
  `mensagem_01..05` não vão no pule (o legado não as imprimia).

**Idempotência.** `chave_idempotencia` (string opcional, `[A-Za-z0-9-]{8,64}`; o app manda um
UUID por tentativa de venda) vai no body ao lado de `terminal_id`. Se o vendedor já tem bilhete
com essa chave, `registrar` não grava nada e devolve esse bilhete, sem revalidar dia fechado, hora
limite nem limites (podem ter mudado desde a venda). A resposta sempre traz `reenvio`: `false` =
bilhete criado agora, `true` = bilhete já existia. Duas tentativas simultâneas com a mesma chave
gravam um bilhete só (índice único `uq_mov_jb_chave_idempotencia`; a que perde devolve o da
outra). Chave fora do formato: 422 `chave_idempotencia inválida`. Sem chave, nada muda.

**Vendedor esperado (B27, 2026-12-23).** `vendedor_esperado` (inteiro, opcional) é o `vendedor_id` que o app
gravou como dono da venda. Vai em `data` no `registrar` e plano em `porChave` e `resolverPendencia`. Se o
usuário autenticado estiver ligado a outro vendedor, os três respondem **HTTP 409** `Seu usuário está ligado a
outro vendedor. Entre de novo e confira a venda com a banca.` sem gravar, mostrar nem descartar nada no outro
vendedor. A conferência vem antes da consulta. `registrar` e `resolverPendencia` a repetem depois das
travas, a última vez com o cadastro do vendedor travado até o commit e antes da versão mínima.

- O 409 é só deste conflito nesses métodos: o cliente decide pelo status, nunca pelo texto. A mensagem não
  identifica nenhum vendedor.
- **409 não é recusa da venda.** O bilhete pode já existir no vendedor esperado (inclusive gravado nesta mesma
  chamada, se o vínculo mudou logo depois do commit). O cliente mantém a pendência, também no primeiro envio.
  De volta ao vendedor original, a mesma chave devolve o bilhete único.
- Valor malformado (texto não numérico, zero, booleano, fração): 422 `vendedor_esperado inválido`. Texto
  numérico é aceito.
- **Sem o campo** (ou `null`) vale o comportamento anterior: a chave é procurada no vendedor autenticado, sem
  proteção contra a troca de vínculo. É o caso dos APKs anteriores ao A15 do app, que consultam `VendedorRestService::me` só antes de reenviar ou resolver, não no primeiro envio.
- **Versão mínima:** o app envia o campo desde 2026-12-23 (plano A15), ainda sem APK publicado. Ao publicá-lo, subir
  `cfg_parametros.app_versao_minima` para o `versionCode` dele. Isso bloqueia só a venda nova dos APKs antigos;
  consulta e descarte não checam versão (B84 no `tech-debt.md`).

**Concorrência (CR-01).** Sem mudança de formato. `mov_jb.jb_id` e `mov_jb_sorteio.jb_sorteio_id` vêm da
sequência do PostgreSQL (`IDPOLICY = serial`): duas vendas simultâneas não colidem na PK. O
`bilhete_numero` é por vendedor e dia local; `registrar` serializa as vendas do mesmo vendedor numa trava
de venda do vendedor (`pg_advisory_xact_lock(70003, vendedor_id)`, pega logo depois do lock do fechamento
e antes das validações; liberada no commit) e usa o mesmo instante para dia fechado, número e `data_hora`. Depois de esperar o lock de venda (vendas e fechamento do mesmo
vendedor se serializam), a chave é relida **antes** de recusar por dia fechado: o retry de uma venda que
gravou durante a espera devolve o bilhete (`reenvio: true`), também com o dia já fechado. A venda que
perde a corrida para o fechamento recebe 422 `Dia fechado...` sem nenhuma gravação.

**Resultado e cadastro durante a venda (B70/B71).** Sem mudança de formato. A venda nova pega todas as
travas antes de validar e as segura até o commit, nesta ordem: fechamento (70001, compartilhado), vendas
do vendedor (70003), cartelas (`Modalidade::TRAVA_BANCA + filtro_banca`, compartilhado), sorteios
(`mov_sorteio FOR SHARE`, em ordem de `sorteio_id`) e vendedor (`cad_vendedor FOR SHARE`). Quem grava
sorteio usa `FOR NO KEY UPDATE`: ou espera a venda e a apura, ou a venda o espera e recebe 422
`Sorteio N não disponível...`. Desativação, limite de venda menor e hora limite que vence durante a
espera valem para a venda em curso. O reenvio por chave volta antes dessas travas.
Política do app (não vende offline, reenvio após timeout):
`../app-zooloo/docs/design-docs/adr/ADR-001-venda-sem-offline.md`.

**Versão mínima do app.** `AppVersao::exigirMinima` roda **depois** do retorno do reenvio: uma
chave já gravada devolve o bilhete existente (`reenvio: true`) mesmo vindo de um app desatualizado
ou sem o header `X-App-Version` — não é venda nova. Só a venda nova é recusada com 422 quando
falta o header ou a versão é menor que `cfg_parametros.app_versao_minima` (mensagem em
`AppVersao::MENSAGEM_DESATUALIZADA`, ver seção de segurança do `rest.php` acima).

### `BilheteRestService::cancelar`

Body: `{ bilhete_id, data: { motivo } }`, de um bilhete do vendedor autenticado, respeitando
`cad_vendedor.pode_cancelar`, `pode_cancelar_tempo` e `pode_cancelar_qtde` (a cota diária é contada e gravada sob
`pg_advisory_xact_lock(70004, vendedor_id)`, pega depois da linha do bilhete e do lock de venda:
com uma vaga restante só um de dois cancelamentos simultâneos efetiva; bilhete instantâneo, que só o painel cancela, não
entra na conta). Resposta
`{ jb_id, cancelado, data_cancelamento }`. Regra do estado em `app/service/jb/PosVenda.php`; a linha
do `mov_jb` é lida com `FOR UPDATE` e o cancelamento usa a mesma trava do fechamento do dia
(`FechamentoDia::travarVenda`). Erros 422, na ordem:

- `Informe o motivo do cancelamento (3 a 200 caracteres)` — motivo obrigatório (sem espaços nas
  pontas);
- `Vendedor não tem permissão para cancelar bilhetes`, `Bilhete não pertence a este vendedor`;
- `Bilhete já está cancelado`;
- `Bilhete do site: só a pessoa cancela, pelo site` (`meio_pagamento = 'SALDO'`: o valor volta ao saldo dela);
- `Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.`;
- `Bilhete com prêmio pago não pode ser cancelado` (algum item `sorteado_pago = 'S'`);
- `Bilhete com sorteio encerrado não pode ser cancelado` (algum sorteio com `situacao = 'F'`:
  cancelar depois do resultado seria escolher só os perdedores);
- `Dia já fechado: o bilhete não pode ser cancelado` (o vendedor fechou o dia da venda);
- `Tempo limite para cancelamento esgotado`, `Limite diário de cancelamentos atingido`.

### `BilheteRestService::detalhe` com `reimprimir=1` (reimpressão)

Valida, incrementa `mov_jb.reimpressao` e grava `data_reimpressao`. Erros 422, na ordem
(`PosVenda::motivoNaoReimprime`): `Vendedor não tem permissão para reimprimir`
(`pode_reimprimir`), `Limite de reimpressões atingido para este bilhete` (`pode_reimprimir_qtde`,
0 = sem limite), `Tempo limite para reimpressão esgotado` (`pode_reimprimir_tempo` desde a venda,
`00:00:00` = sem limite), `Sem permissão para reimprimir bilhete premiado pago`
(`pode_reimprimir_sort_pago`), `Sem permissão para reimprimir bilhete premiado` (item premiado
ainda não pago, `pode_reimprimir_sort_naopg`). Bilhete sem prêmio só depende de `pode_reimprimir`.

### `BilheteRestService::lista`

`comissao_valor` por bilhete é `null` quando `exibe_comissao <> 'S'` (mesma permissão do caixa).

`situacao`: `todos` (padrão), `ativos`, `cancelados` ou `premiados` (não cancelado com algum item
`sorteado = 'S'`; `total` e paginação contam só esses).

### `BilheteRestService::validar`

Pré-validação do carrinho no Preview, antes de gerar a venda. Body: o mesmo do `registrar`
(`chave_idempotencia` é ignorada). Roda as mesmas regras sem gravar nada e sem o lock do
fechamento. Resposta:

```json
{
  "valido": false,
  "total_bilhete": 10.00,
  "erro_geral": null,
  "erros": [{ "indice": 1, "sorteio_id": 9, "modalidade_id": 2, "mensagem": "Valor R$ 50,00 excede o limite de R$ 20,00 para esta modalidade" }]
}
```

- `erros`: um por jogo recusado (no rateio, um por extração recusada, com o mesmo `indice` e o
  `sorteio_id` dela). `indice` é a posição em `data.jogos` (base 0) e a mensagem é a
  mesma que o `registrar` daria para esse jogo. Um erro técnico (ex.: de banco) vira `Não foi possível validar
  esta aposta.`
- `erro_geral`: regra que vale para o bilhete todo (dia fechado, terminal, meio de pagamento, limite de
  venda do vendedor) ou `null`.
- `meio_pagamento` (desde 2026-12-27): se vier, recusa o meio bloqueado como o `registrar`. Sem o campo, porque
  o app valida antes da escolha, só recusa se nenhum meio estiver liberado.
- `total_bilhete`: soma dos jogos válidos (o limite de venda é checado sobre ela).
- Sem autenticação, `terminal_id` ou `jogos`, e com versão abaixo da mínima, responde 422 como o
  `registrar`.

`valido: true` não garante o `registrar`: hora limite e limites podem mudar entre as duas chamadas.

### `BilheteRestService::repetir`

Botão "Repetir aposta" do app (detalhe do bilhete e pule). Body: `{ bilhete_id, formato? }`, de um
bilhete do vendedor autenticado (pode estar cancelado). Sem `formato` (ou `1`), a resposta é a que todo APK
entende:

```json
{
  "jb_id": 123,
  "itens": [{ "modalidade_id": 2, "filtro_banca": 1, "palpites": ["1234"], "colocacao_inicial": 1,
              "colocacao_final": 5, "valor_palpite": 10.00, "rateado": true }],
  "ignorados": 0,
  "avisos": []
}
```

- Cada item vem no formato de jogo do `registrar`, sem `sorteio_id`: o vendedor escolhe data e
  extrações de novo.
- O item volta sempre convertido, porque o APK antigo estima errado o total de um item "por cada":
  `rateado: true` com `valor_palpite = total_sorteio / palpites_quantidade`, com até 10 casas
  (fração de centavo: R$ 10,00 em 3 palpites = `3.3333333333`), que cobra o mesmo total e grava o
  mesmo `valor_palpites` da venda original. O cliente não arredonda antes de reenviar.
- A cópia do mesmo item em outra extração não multiplica o carrinho: cada item volta tantas vezes
  quantas aparece na extração em que mais aparece; itens instantâneos voltam todos. O valor é o de
  uma extração; o rateio entre extrações da venda original não é refeito. Rateio com centavo residual
  (3,34 e 3,33) volta como um item só, no menor valor, com aviso.
- `avisos` (strings para mostrar antes de vender de novo; `[]` = nenhum): itens que não eram iguais
  em todas as extrações; valor por palpite acima do limite atual (inclui o item "por cada", que volta
  como rateado com o valor somado das colocações); registro antigo cujo total ou base do prêmio a
  nova venda não reproduz.
- `ignorados` conta as apostas que ficaram de fora pela mesma regra de ocorrências dos itens.
- Item de modalidade ou jogo inativo fica de fora e conta em `ignorados`.

**`formato: 2`** (desde 2026-12-25): a aposta como foi digitada. Só para o cliente que estima "por cada"
(valor × colocações) e sabe ligar a divisão entre extrações.

```json
{
  "jb_id": 123,
  "ratear_extracoes": true,
  "itens": [{ "modalidade_id": 2, "filtro_banca": 1, "palpites": ["1234"], "colocacao_inicial": 1,
              "colocacao_final": 1, "valor_palpite": 10.00, "rateado": true, "valor_por_extracao": 3.33 }],
  "ignorados": 0,
  "avisos": [],
  "avisos_sem_divisao": []
}
```

- `valor_palpite` e `rateado` são os enviados no `registrar`. Itens iguais e independentes não se fundem.
- `ratear_extracoes: true`: todos os itens foram divididos entre as mesmas extrações. `valor_palpite` é o valor
  a dividir; o cliente envia `ratear_sorteios` de novo e o centavo residual se repete. Se a divisão não couber
  no carrinho (já há outros itens), o cliente usa `valor_por_extracao` como `valor_palpite`, com `rateado: true`,
  e mostra também `avisos_sem_divisao` (limite de hoje sobre esse valor).
- `ratear_extracoes: false`: `valor_por_extracao` é `null`. Bilhete que mistura itens divididos e não divididos,
  ou divididos entre extrações diferentes, já volta com o valor de uma extração, com aviso.
- O limite por palpite é conferido sobre o valor digitado; na divisão, pela parte de cada extração.
- Bilhete anterior a 2026-12-25 não tem os dados: volta como no formato 1, com o aviso "Bilhete antigo: não dá
  para saber se era Por Cada. Confira o valor e o total.".

Erros: 422 `bilhete_id é obrigatório`, `formato inválido`, `Bilhete não pertence a este vendedor`.

### `BilheteRestService::porChave`

Body: `{ chave_idempotencia, vendedor_esperado? }`. Devolve o bilhete do vendedor autenticado gravado com a chave (mesmo
formato de `detalhe`, sem `reenvio`) ou `null`. O app consulta antes de descartar uma venda que
ficou sem resposta. Erros: 422 `chave_idempotencia é obrigatória`, `chave_idempotencia inválida`,
`vendedor_esperado inválido`; 409 com outro vendedor autenticado (ver "Vendedor esperado" no `registrar`).
Somente leitura: `null` **não** prova que a venda não será gravada (a requisição pode estar a
caminho). Cliente novo só devolve os itens ao carrinho depois de `resolverPendencia`.

### `BilheteRestService::resolverPendencia`

Body: `{ chave_idempotencia, vendedor_esperado? }` (plano, como em `porChave`). Decide o destino da venda sem resposta:

- `{ "estado": "confirmada", "bilhete": { ...mesmo formato de `detalhe`... } }`: a chave já tem
  bilhete do vendedor. Mostrar o recibo.
- `{ "estado": "descartada" }`: não há bilhete e a chave fica gravada em `mov_jb_descarte`; um
  `registrar` atrasado ou reenviado com ela responde 422 `Esta venda foi descartada e não pode mais
  ser gravada. Monte a aposta de novo.` Só então os itens voltam ao carrinho (chave nova na próxima venda).

Usa a mesma trava por vendedor do `registrar`: só um dos dois vence, em qualquer ordem. Repetir é
estável. Um 422 do `registrar` no **reenvio** de uma pendência não encerra a chave (a primeira tentativa ainda pode
chegar): o cliente também chama `resolverPendencia` antes de remover a pendência. A chave vale por vendedor. Não exige versão mínima do app nem terminal. Erro ou timeout:
manter a pendência. Erros: 422 `chave_idempotencia é obrigatória`, `chave_idempotencia inválida`,
`vendedor_esperado inválido`; 409 com outro vendedor autenticado, sem descartar.
O descarte **não expira** (B26, 2026-12-23): o app guarda a pendência sem prazo, então a chave mais antiga
ainda pode ser reenviada e continua recusada.
Backend sem o método responde 404 `Endpoint not found`: manter a pendência.
Venda no Pix: descartar também cancela a cobrança. Se o pagamento já foi confirmado e o bilhete ainda não saiu, 422
`O pagamento já foi recebido. Aguarde a emissão do bilhete.` e nada é descartado.

### Pagamento no Pix (`PagamentoRestService`)

Desde 2026-12-26. Decisão: [ADR-003](../design-docs/adr/ADR-003-pix-bilhete-so-depois-de-pago.md).

**`meios`** (sem body): `{ "meios": [{ "codigo": "PIX", "descricao": "Pix", "valor_minimo": 1 }] }`. Só os liberados para o
vendedor (bloqueio por banca, área ou vendedor); lista vazia = não pode vender. `valor_minimo` nulo = sem mínimo. O
Pix também some sem as credenciais no servidor. `registrar` confere de novo e recusa meio bloqueado com 422.

**`registrar` com `meio_pagamento: "PIX"`** valida a venda, exige `chave_idempotencia` e **não** cria bilhete:

```json
{
  "aguardando_pagamento": true,
  "cobranca": {
    "chave_idempotencia": "v-...", "situacao": "aguardando", "valor": 12.5,
    "url": "https://checkout.infinitepay.io/...", "segundos_restantes": 300, "motivo": null
  }
}
```

Reenviar a mesma chave devolve a mesma cobrança, sem outro link; se o bilhete já saiu, devolve o bilhete com `reenvio: true`.

**`status`** com `{ chave_idempotencia, vendedor_esperado? }` devolve os campos de `cobranca` e `bilhete` (formato de `detalhe`
quando `paga`, senão `null`):

| `situacao` | Significado |
|---|---|
| `aguardando` | no prazo. `url` pode ser nula por instantes, enquanto o link é criado |
| `expirada` | passou o prazo. **Ainda pode virar `paga`**: a confirmação atrasada vale se o sorteio estiver aberto |
| `confirmando` | pagamento confirmado, bilhete em emissão |
| `paga` | bilhete emitido |
| `cancelada` | o vendedor desistiu ou o link não foi criado |
| `estorno` | pago, sem bilhete válido; `motivo` diz por quê. A banca estorna |

Para desistir, usar `BilheteRestService::resolverPendencia`. O link continua pagável na InfinitePay até expirar: pagamento
posterior vira `estorno`. `FechamentoDiaRestService::fechar` responde 422 com cobrança no prazo ou em emissão.

**`pix.php`** (raiz, público, fora do `rest.php`) recebe o webhook (POST) e a volta do checkout (GET). O conteúdo só
serve para consultar o `payment_check`. Webhook: 200 aceito, 400 malformado, desconhecido ou não confirmado, 500 falha
técnica (a InfinitePay reenvia).

### `BilheteRestService::porAutorizacao`

Body: `{ autorizacao }`. Busca o bilhete do vendedor autenticado pelo código de autorização
(`string_autorizacao`, o `Aut:` do pule). É o que o QR Code do pule carrega: o app lê o QR, ou o
vendedor digita o código, e abre o detalhe. Aceita minúsculas e espaços nas pontas. Resposta: o
mesmo formato de `detalhe`. O código não é único no banco; num conflito, vale o bilhete mais
recente. Bilhete de outro vendedor conta como não encontrado. Erros: 422 `Informe o código do
bilhete`, `Código do bilhete inválido` (fora de `[A-Z0-9]{6,60}`), `Bilhete não encontrado`.

### `ModalidadeRestService::listar`

Body: `{ filtro_banca?: int }` (padrão `1` = JB; `5` = jogos instantâneos MINST, CINST, DINST e
GINST, que por isso não saem na lista do JB). Além dos campos de `cad_modalidade` e
`int_jogo` (`abreviacao`/`sigla`, `tamanho_max`/`digitos`, `qtd_colocacao_premio`,
`multiplicador_colocacao_01..05`), retorna `qtd_dezenas` (quantas dezenas marcar; = `multiplicador`,
só faz sentido em Quininha/Seninha/Lotinha), `qtd_dezenas_grade` (cartela de 01 até este número),
`qtd_premios` (colocação máxima do jogo instantâneo; nos outros jogos vem 5 e o app ignora),
`qtd_max_palpites` (`int|null`: palpites por item no jogo instantâneo; `null` = sem limite) e
`palpites_cotados`: lista de `{ palpite, cotacao, componente }` ativos em `cfg_palpite_cotado`
que a trigger aplica na modalidade (aviso informativo no app; aplicação da cotação continua na
trigger do banco). `cotacao` é o percentual do prêmio (`premio * cotacao / 100`). `componente`
é a sigla da modalidade de onde vem o registro: a própria, ou `M`/`C`/`D` nos jogos compostos
(`MC`, `MCD`, `CD`, `MI`, `CI`, `MCI`), porque a trigger grava as linhas expandidas com o
`modalidade_id` da Milhar/Centena/Dezena — cotação cadastrada na própria composta não vale e
não é devolvida. O app compara pelo fim do palpite (MC/MCD/CD) ou por arranjo dos dígitos
(invertidas).

### `ModalidadeRestService::disponiveis`

Body: `{ sorteio_id }` (sorteio aberto). Modalidades da extração do sorteio, agrupadas por
`descricao_grupo`, com `multiplicador` e `limite_palpite` da área do vendedor, só do jogo da
extração (`int_jogo.filtro_banca` = `cad_extracao.filtro_banca`). Extração sem linhas
em `cfg_extracao_modalidade` lista todas as modalidades ativas do jogo; com linhas, só as listadas (mesma
regra do `registrar`; antes de 2026-12-14 a lista vinha vazia sem linhas). Uma linha por
modalidade: com cotação da área para TODAS as extrações e para a extração do sorteio, vale a
TODAS (mesma ordem da trigger de palpites, `ORDER BY extracao_id NULLS FIRST`).

### `ModalidadeRestService::jogos`

Sem body. O item `INST` só vem para vendedor de área ligada à extração instantânea
(`cfg_area_extracao`, desde 2026-12-24). Jogos que o app mostra na Home, na ordem JB, Quininha, Seninha, Lotinha e Mod.
Instantânea: `[{ filtro_banca, sigla, nome }]` (`sigla`: `JB`, `QUI`, `SEN`, `LOT`, `INST`;
`INST` é o `filtro_banca` 5, nome `Mod. Instantânea`). Um jogo entra se `int_jogo.ativo = 'S'`,
tem ao menos uma modalidade ativa e, fora o JB,
`cfg_parametros.ativo_quininha|ativo_seninha|ativo_lotinha|ativo_instantaneo` não é `'N'` (sem
linha em `cfg_parametros` = ligado). Vale para a banca toda, não por vendedor.
- O item `filtro_banca` 5 traz `modo_resultado` (`'N'` pule direto, `'C'` cartas, `'A'` cartas
  com revelação), de `cfg_parametros.modo_resultado_instantaneo` (desde 2026-12-08). Os outros
  itens não têm o campo. App sem suporte ignora o campo.
- O item `filtro_banca` 1 vem com o nome `JB Zooloo` (antes `Jogo do Bicho`, até 2026-12-28). `sigla` e os outros nomes não
  mudaram. O nome é só para mostrar na tela: identifique o jogo por `filtro_banca`.

### `SorteioRestService::abertos` e `::datas`

Sorteio **vendável** = `situacao = 'A'`, sem resultado lançado (`numeros_sorteados` vazio, desde
2026-12-23: limpar o resultado libera de novo), extração ativa e ligada (ativa) à área do vendedor, e
`data_sorteio + hora_limite` ainda no futuro em America/Sao_Paulo. Regra única em
`app/service/jb/SorteioDisponibilidade.php`, também usada por `BilheteRestService::registrar`
(`validarSorteioAberto`), que recusa com `Sorteio N não disponível para esta área ou já encerrado`.

Os dois aceitam `filtro_banca` (1 = JB, 2 = Quininha, 3 = Seninha, 4 = Lotinha; padrão 1) e
devolvem só as extrações daquele jogo. Fora de 1 a 4: 422 `filtro_banca inválido`.

- `abertos` — body `{ data_sorteio?: "AAAA-MM-DD", filtro_banca?: int }` (padrão: hoje em São
  Paulo). Devolve os sorteios vendáveis daquela data, por hora limite: `sorteio_id`, `sorteio_numero`,
  `data_sorteio`, `hora_sorteio`, `situacao`, `extracao_id`, `descricao_mobile`, `descricao`,
  `hora_limite`, `extracao_instantanea`, `premiacao_maxima` (int, desde 2026-12-14: colocação
  máxima que o `registrar` aceita no JB comum), `minutos_restantes`, `urgente` (≤ 30 min).
  Erros 422: `data_sorteio inválida`; `Data do sorteio não pode ser anterior a hoje`.
- `datas` — body `{ filtro_banca?: int }`. Devolve `string[]` com as datas (`AAAA-MM-DD`, crescentes, sem repetir) que
  têm ao menos um sorteio vendável na área. Alimenta o calendário do app (venda antecipada).

Cada extração mantém 7 sorteios abertos (ver `schema-banco.md`), então `datas` cobre em geral os
próximos 7 dias de sorteio de cada extração.

### `PremioRestService::situacao` e `pagar`

Pagamento de bilhete premiado, só pelo vendedor que vendeu. Regra em
`app/service/jb/PagamentoPremio.php` (a mesma do painel). Params planos (sem envelope `data`).

- `situacao` — `{ bilhete_id }`. Resposta `{ jb_id, bilhete_numero, string_autorizacao, cancelado,
  itens[], total_a_pagar, pode_pagar, motivo, versao_pagamento }`. Item: `{ jb_sorteio_id, data_sorteio,
  extracao_descricao, modalidade_apresentacao, palpites[], sorteado_colocacao, sorteado_valor, pago
  ('S'|'N'), pago_em ('AAAA-MM-DD HH:MM:SS' ou null), prazo_ate ('AAAA-MM-DD'), expirado,
  aguarda_encerramento }`. `aguarda_encerramento` (bool, desde 2026-12-26): premiado cujo sorteio ainda não foi
  encerrado; fica fora de `total_a_pagar` e é pago numa consulta posterior. Instantâneo nunca aguarda.
  `motivo` é `null` quando há o que pagar; senão a mesma mensagem que `pagar` devolveria.
  `versao_pagamento` é um hash opaco (64 hex) do que seria pago agora (vendedor, bilhete, IDs dos
  itens a pagar e valores exatos); `null` quando `pode_pagar` é `false`. O app a devolve em `pagar`
  sem interpretá-la. Vendedor com `cad_vendedor.pode_pagar <> 'S'` (NULL = `N`) recebe `pode_pagar: false` e
  `motivo: "Vendedor sem permissão para pagar prêmios"`, antes de qualquer outro motivo. No `pagar`
  a permissão vale para pagamento novo: o reenvio de uma chave já paga devolve o comprovante.
- `pagar` — `{ bilhete_id, chave_idempotencia, versao_pagamento }` (8–64 caracteres, letras, dígitos e `-`; gerada
  pelo app por tentativa). Paga todos os itens premiados, não pagos, de sorteio encerrado e no prazo
  (`cfg_parametros.dias_prazo_premio`, padrão 6, contado da data do sorteio). Resposta
  `{ jb_id, bilhete_numero, string_autorizacao, vendedor_nome, itens[], total_pago, pago_em,
  reenvio }`; item sem `pago`/`pago_em`/`prazo_ate`/`expirado`/`aguarda_encerramento`. Reenvio com a mesma chave devolve o
  mesmo comprovante com `reenvio: true`. Valor e data são os do pagamento; `vendedor_nome` e
  `extracao_descricao` vêm do cadastro atual (decisão de 2026-12-26, B66).

**Versão de pagamento (CR-04).** `pagar` só liquida se `versao_pagamento` ainda for a atual,
conferida sob as mesmas travas e antes do `UPDATE` (depois de permissão, dia fechado e prazo). Se
o conjunto ou algum valor mudou desde a consulta (prêmio apurado depois, item trocado, correção de
resultado, inclusive a que tira todos os prêmios), devolve 422 `Prêmio alterado, consulte novamente` sem pagar nada; o app chama `situacao`
de novo e pede nova confirmação. A mesma `chave_idempotencia` já paga devolve o comprovante
original, sem olhar a versão. O painel (`PremiacaoList`) leva a versão da pergunta de confirmação
(que mostra o total) e sempre a envia.

Antes → depois, bilhete com R$ 100 consultado e mais R$ 50 apurados em seguida:

```
situacao  → { total_a_pagar: 100.0, versao_pagamento: "a1…" }
pagar     { bilhete_id, chave_idempotencia: "p-00000002", versao_pagamento: "a1…" }
          → 422 "Prêmio alterado, consulte novamente"   (nada pago)
situacao  → { total_a_pagar: 150.0, versao_pagamento: "b7…" }
pagar     { …, chave_idempotencia: "p-00000003", versao_pagamento: "b7…" } → comprovante de R$ 150
```

**Obrigatória por padrão (2026-12-21).** Ainda não há vendedores em produção, então não há app
antigo a proteger e o servidor já nasce exigindo: pagamento novo sem `versao_pagamento` recebe 422
`versao_pagamento é obrigatória. Atualize o aplicativo e consulte o bilhete novamente`; reenvio de
chave já paga continua devolvendo o comprovante. O app que envia a versão é o do plano A2.

Reversão: `PAGAMENTO_EXIGE_VERSAO=0` no ambiente do PHP volta ao modo compatível (sem versão ainda
paga, sem conferência), sem deploy de código. Se um dia houver app antigo em campo, usar isso na
janela de atualização e voltar a exigir depois.

`pode_pagar` vale só para o app: o painel (`PremiacaoList`) paga por qualquer vendedor. No `pagar` ele é
lido (`FOR SHARE`, com `ativo` e o vínculo do usuário) depois da espera pelo bilhete: permissão revogada
nesse meio-tempo recusa o pagamento novo; o reenvio de um pagamento já feito devolve o comprovante.
`pode_pagar_outro` não se aplica: o vendedor só vê e paga os próprios bilhetes.

Erros 422: `bilhete_id é obrigatório`, `chave_idempotencia é obrigatória`,
`chave_idempotencia inválida`, `Vendedor sem permissão para pagar prêmios`, `Bilhete não encontrado` (inclui bilhete de outro vendedor),
`Bilhete cancelado`, `Bilhete não premiado`, `Prazo de pagamento expirado em DD/MM/AAAA`,
`Prêmio só pode ser pago depois do encerramento do sorteio` (só há item premiado de sorteio ainda aberto),
`Prêmio já pago em DD/MM/AAAA HH:MM` (ou `Prêmio já pago` em pagamentos antigos sem data),
`Prêmio alterado, consulte novamente` (a `versao_pagamento` enviada não é mais a atual, ou o
`UPDATE` não encontrou todos os itens elegíveis; o app deve chamar `situacao` de novo e reconfirmar),
`versao_pagamento inválida` (valor que não é texto, como `false` ou número: nunca é tratado como
ausente), `versao_pagamento é obrigatória. Atualize o aplicativo e consulte o bilhete novamente`, `Dia fechado. Pagamentos só a partir do próximo dia.` (o vendedor já fechou o dia e o
pagamento entraria no caixa de hoje; no painel vale também o dia fechado do vendedor do usuário que paga; reenvio com a mesma chave continua devolvendo o comprovante).

Prêmio vencido não é pago, mas o bilhete **não** é cancelado (`cancelado` continua `N`): cancelar
tiraria a venda do caixa. O prêmio pago entra no caixa e na coleta do dia do pagamento (`pago_em`).

`BilheteRestService::detalhe`: cada item de `sorteios` traz `sorteado_pago` (`'S'|'N'`).

Testes: `tests/pagamento-premio.test.php`, `tests/integration/pagamento-premio.test.php`,
`tests/rest-services-validation.test.php`.

### `ResultadoRestService::recentes`

Resultados dos sorteios **encerrados** (`situacao = 'F'`) de um dia, nas extrações do jogo ligadas
(ativas) à área do vendedor. Regra em `app/service/jb/ResultadoSorteio.php`. Params planos (sem o
envelope `data`), todos opcionais:

- `data` (`AAAA-MM-DD`, padrão hoje em São Paulo). Aceita de hoje até 30 dias atrás.
- `filtro_banca` (1 = JB, padrão; 2 = Quininha, 3 = Seninha, 4 = Lotinha).
- `extracao_id` (0 ou ausente = todas).

Resposta `{ data, hoje, data_minima, resultados[] }`: `hoje` e `data_minima` (hoje − 30) são do
servidor, para o app montar o seletor de dias sem usar o relógio do aparelho. Item de
`resultados` (da última hora limite para a primeira): `sorteio_id`, `sorteio_numero`,
`data_sorteio`, `hora_sorteio`, `extracao_id`, `extracao_descricao` (`descricao_mobile` ou
`descricao`), `instantanea` (bool), `numeros[]` = `{ posicao, numero, grupo, grupo_descricao }` na ordem sorteada (1º ao
último prêmio lançado). No JB `numero` é a milhar com 4 dígitos e o grupo vem da dezena final
(01–04 = 1 Avestruz ... 97–00 = 25 Vaca). Nos jogos de dezenas `numero` tem 2 dígitos e `grupo` e
`grupo_descricao` são `null`.

A extração instantânea (`extracao_instantanea = 'S'`, `filtro_banca` 1) entra no JB como no
legado: um sorteio por item de jogo instantâneo vendido, com `qtd_premios` milhares (da
modalidade) e `instantanea: true`. Desde 2026-12-24 só aparece na área ligada à extração
instantânea em `cfg_area_extracao`, como as demais (B20).

Erros 422: `data inválida. Use AAAA-MM-DD`, `Data não pode ser posterior a hoje`,
`Consulta limitada aos últimos 30 dias`, `filtro_banca inválido`, `extracao_id inválido`.

Até 2026-12-03 o método aceitava `dias` e devolvia uma lista solta. Nenhum cliente usava. O grupo
da milhar terminada em `00` saía errado (1 em vez de 25), e a data vinha do `CURRENT_DATE` em UTC.

### `CircularRestService::pendentes` e `marcarLida`

Avisos da banca ao vendedor (desde 2026-12-27). Regra em `app/service/jb/Circular.php`; params planos.

- `pendentes` (sem params) → `{ circulares: [{ circular_id, titulo, mensagem, inicio, versao }] }`, do início mais antigo ao
  mais novo. Só avisos ativos, vigentes (horário de São Paulo), da área atual do vendedor ou sem área, que o usuário ainda
  não leu. `mensagem` é texto simples com `\n`; `inicio` é `AAAA-MM-DD HH:MM:SS`. Usuário sem vendedor ativo (coletor)
  recebe a lista vazia.
- `marcarLida` com `circular_id` e `versao` (a recebida em `pendentes`) → `{ circular_id, lida: true }`. Repetir devolve o
  mesmo e mantém a primeira leitura. A leitura vale para o usuário em qualquer aparelho. Aviso vencido ou desativado depois
  de exibido ainda aceita a leitura.
- Erros 422: `Aviso não encontrado.` (inexistente, futuro ou de outra área), `O aviso mudou. Leia de novo.` (`versao` de
  texto anterior: consultar `pendentes` outra vez), `Vendedor não encontrado`, `Usuário não autenticado`.

Falha nestes métodos não mexe na sessão nem na venda. Testes: `tests/integration/circulares.test.php`.

Testes de contrato: `tests/rest-endpoints-contract.test.php`, `tests/rest-services-validation.test.php`.

Última verificação contra o código: 2026-12-04 (avisos: 2026-12-27).
