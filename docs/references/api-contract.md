# Contrato REST

Este repo é **dono do contrato**. O app (`../app-zooloo`) registra o que consome em
`../app-zooloo/docs/references/backend-zooloo.md` — atualize os dois no mesmo ciclo.

Base: `http://localhost/rest.php` (dev). Roteador chama `Classe::metodo`.
Envelope: `{ "status": "success"|"error", "data": ... }`.

## Autenticação (`app/service/auth/ApplicationAuthenticationRestService.php`)

| Método | Bearer? | Descrição |
|---|---|---|
| `login` | Não | Devolve `token` (access), `refresh_token`, `user`, `vendedor` + `permissoes` |
| `refreshToken` | Não | Rotaciona o par a partir de `refresh_token` (revoga o antigo) |
| `validateToken` | — | Valida access token (checa `jti` não revogado) |
| `logout` | Sim | Revoga access + refresh persistidos |
| `logoutAll` | Sim | Revoga todos os tokens ativos do usuário |
| `getToken` | — | Legado do template |

Tokens:
- **access:** JWT com `jti`, TTL `ACCESS_TTL_SECONDS` (**hoje 86400 s = 24 h** no código;
  docs antigas diziam 15 min — ver tech-debt).
- **refresh:** JWT com `jti`, TTL `REFRESH_TTL_SECONDS` (30 dias), persistido em
  `mob_auth_token` e revogável. Rotação obrigatória; reuso de refresh já rotacionado revoga a
  árvore inteira (replay detection).
- HS256, chave `APPLICATION_NAME + seed` (`app/config/application.php`).
- Login resolve `system_users.id -> cad_vendedor.usuario_id` e devolve as flags do vendedor.
- Erro de login é genérico (evita enumeração de usuário).
- Rate limit (`AuthRateLimiter`, arquivos em `tmp/ratelimit/`): por login 5/5 min com bloqueio
  de 15 min; por IP 20/5 min. Config em `application.php -> rate_limit`.

Segurança em `rest.php`: CORS por `security.cors_allowed_origins` (`['*']` só em dev); sem
`Authorization` -> 401 JSON; erro interno não vaza mensagem com `debug='0'`.

Erros de regra de negócio (`BusinessException`, `app/lib/util/`) respondem **HTTP 422** com
`{ status: 'error', data: '<mensagem para o usuário>' }` mesmo com `debug='0'`. Hoje: período
inválido do caixa, `Dia fechado...` e `O dia mudou...`. As demais validações ainda usam `Exception`
e viram `Erro interno` em produção (ver `tech-debt.md`).

Doc completa do fluxo (diagrama, checklist de produção):
`../app-zooloo/docs/design-docs/autenticacao.md`.

## Serviços de negócio (`app/service/rest/`)

| Classe | Métodos | Usado pelo app? |
|---|---|---|
| `BilheteRestService` | `registrar`, `cancelar`, `detalhe`, `lista` | `registrar`, `lista`, `detalhe`, `cancelar` |
| `SorteioRestService` | `abertos`, `datas` | sim |
| `ModalidadeRestService` | `listar`, `disponiveis` | só `listar` |
| `ResultadoRestService` | `recentes` | não |
| `CaixaRestService` | `resumo` | sim (menu → Relatórios) |
| `FechamentoDiaRestService` | `situacao`, `fechar` | sim (menu → Fechamento do dia) |
| `VendedorRestService` | `me` | não |
| `TerminalRestService` | `registrar` | não |
| `VendasJbRestService` | `relVendasJb`, `getNsu`, `pegarDetalhesVendas`, `consultaVendasJb`, `buscarNsu`, `buscarDetalhes` | não |
| `SystemUserRestService`, `SystemUserGroupRestService` | CRUD do template Adianti | não |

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
`total_vendido`, `total_cancelado`, `total_liquido`, `total_comissao`, `total_premios_pagos`,
`saldo_liquido`, `por_extracao[]` (`extracao_id`, `extracao_descricao`, `qtde_bilhetes`,
`total_vendido`), `por_modalidade[]` (`modalidade_id`, `modalidade`, `sigla`, `qtde_bilhetes`,
`total_vendido`). Valores em reais, arredondados a 2 casas.

Fórmulas (`app/service/jb/CaixaResumo.php`): `total_liquido = total_vendido - total_cancelado`;
`saldo_liquido = total_liquido - total_premios_pagos` — a comissão **não** é descontada do saldo,
vem à parte em `total_comissao`.

Regras: `total_comissao` ignora bilhetes cancelados; `total_premios_pagos` soma prêmios pagos dos
bilhetes **vendidos** no período (data da venda, não do pagamento); `por_extracao` e
`por_modalidade` só contam bilhetes ativos.

### `FechamentoDiaRestService`

Fechamento manual do dia do **vendedor autenticado** (legado: `FechamentoDiaManualActivity`).
O dia é sempre hoje em America/Sao_Paulo (data do servidor).

- `situacao` → só leitura. `{ data, fechado, fechado_em, ja_fechado }` (`ja_fechado` = `fechado`).
  Com o dia fechado traz também `resumo`: o **retrato gravado no fechamento** (não é recalculado).
  É o que a reimpressão do comprovante usa.
- `fechar` → idempotente. Body opcional `data` (`YYYY-MM-DD`, o dia que o usuário viu na tela): se
  não for hoje no servidor responde 422 `O dia mudou desde que a tela foi aberta...` e não fecha
  nada. Resposta: a mesma forma de `situacao`, sempre com `resumo` (= `CaixaRestService::resumo` de
  hoje no instante do fechamento, gravado em `mov_fechamento_dia.resumo`). `ja_fechado: true` quando
  o dia já estava fechado; `fechado_em` e `resumo` mantêm os originais.

Efeito: com o dia fechado, `BilheteRestService::registrar` responde 422 `Dia fechado. Novas vendas
só a partir do próximo dia.` A trava é por vendedor e por data: o dia seguinte abre sozinho e não há
"reabrir" pela API. Cancelamento **não** é bloqueado (ver `tech-debt.md`).

Concorrência (`app/service/jb/FechamentoDia.php`): venda e fechamento do mesmo vendedor são
serializados por advisory lock de transação (venda compartilhado, fechamento exclusivo). Uma venda
ou entra antes do fechamento — e no `resumo` gravado — ou é recusada; nunca passa depois.

### `BilheteRestService::registrar`

Body: `{ terminal_id, nome_cliente?, fone_cliente?, jogos: [...] }`. Cada jogo:

| Campo | Tipo | Observação |
|---|---|---|
| `sorteio_id` | int | sorteio aberto para a área do vendedor |
| `modalidade_id` | int | |
| `palpites` | string[] | |
| `colocacao_inicial`, `colocacao_final` | int | padrão 1 |
| `valor_palpite` | number | valor digitado **por palpite** (> 0) |
| `rateado` | bool | opcional, padrão `true`. `true` = valor dividido entre as colocações; `false` = "por cada", valor cobrado em cada colocação |

O backend calcula `total_sorteio` e `valor_palpites` (valor de uma aposta numa colocação, base
de previsão e pagamento) — regra em
[dominio.md § Valor do palpite](../product-specs/dominio.md). A resposta (igual a `detalhe`)
traz por item `modalidade_sigla` (`int_jogo.abreviacao`), `palpites` (array com os palpites
brutos gravados em `mov_jb_sorteio`), `valor_palpites`, `total_sorteio` e `previsao_premio`;
para exibir o valor pago pelo item use `total_sorteio`.

`registrar` recusa modalidades sem apuração em `func_trg_mv_sorteio_regular` (`PS` sem
sufixo e `DDCOMB`) com `Modalidade X não pode ser vendida: o sorteio não apura este jogo`.

### `ModalidadeRestService::listar`

Body: `{ filtro_banca?: int }` (padrão `1` = JB). Além dos campos de `cad_modalidade` e
`int_jogo` (`abreviacao`/`sigla`, `tamanho_max`/`digitos`, `qtd_colocacao_premio`), retorna
`palpites_cotados`: lista de `{ palpite, cotacao, componente }` ativos em `cfg_palpite_cotado`
que a trigger aplica na modalidade (aviso informativo no app; aplicação da cotação continua na
trigger do banco). `cotacao` é o percentual do prêmio (`premio * cotacao / 100`). `componente`
é a sigla da modalidade de onde vem o registro: a própria, ou `M`/`C`/`D` nos jogos compostos
(`MC`, `MCD`, `CD`, `MI`, `CI`, `MCI`), porque a trigger grava as linhas expandidas com o
`modalidade_id` da Milhar/Centena/Dezena — cotação cadastrada na própria composta não vale e
não é devolvida. O app compara pelo fim do palpite (MC/MCD/CD) ou por arranjo dos dígitos
(invertidas).

### `SorteioRestService::abertos` e `::datas`

Sorteio **vendável** = `situacao = 'A'`, extração ativa e ligada (ativa) à área do vendedor, e
`data_sorteio + hora_limite` ainda no futuro em America/Sao_Paulo. Regra única em
`app/service/jb/SorteioDisponibilidade.php`, também usada por `BilheteRestService::registrar`
(`validarSorteioAberto`), que recusa com `Sorteio N não disponível para esta área ou já encerrado`.

- `abertos` — body `{ data_sorteio?: "AAAA-MM-DD" }` (padrão: hoje em São Paulo). Devolve os
  sorteios vendáveis daquela data, por hora limite: `sorteio_id`, `sorteio_numero`,
  `data_sorteio`, `hora_sorteio`, `situacao`, `extracao_id`, `descricao_mobile`, `descricao`,
  `hora_limite`, `extracao_instantanea`, `minutos_restantes`, `urgente` (≤ 30 min).
  Erros: `data_sorteio inválida`; `Data do sorteio não pode ser anterior a hoje`.
- `datas` — sem body. Devolve `string[]` com as datas (`AAAA-MM-DD`, crescentes, sem repetir) que
  têm ao menos um sorteio vendável na área. Alimenta o calendário do app (venda antecipada).

Cada extração mantém 7 sorteios abertos (ver `schema-banco.md`), então `datas` cobre em geral os
próximos 7 dias de sorteio de cada extração.

Testes de contrato: `tests/rest-endpoints-contract.test.php`, `tests/rest-services-validation.test.php`.

Última verificação contra o código: 2026-11-15.
