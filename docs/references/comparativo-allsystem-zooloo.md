# Comparativo tela a tela: allsystem × zooloo

> **Auditoria de regras de negócio de 2026-12-06:** veja
> [auditoria-paridade-2026-12-06.md](auditoria-paridade-2026-12-06.md). Ela registra divergências
> que este documento ainda não reflete. As correções que ela apontou neste documento foram
> aplicadas em 2026-12-07.

**Data da análise:** 2026-07-17  
**Conclusão:** o zooloo **não está 100% implementado** em relação ao allsystem. Cobre bem o esqueleto de cadastros e configurações e tem a maioria das telas operacionais/relatórios **existentes**, mas a **lógica de negócio de várias telas é parcial** — especialmente consulta de vendas, premiação, resultado JB (sorteio automático) e todo o stack de **Bilhetinho**.

| **allsystem / jballsystem** (legado) | `../jballsystem/allsystem/` (ou `desenvolvimento/jballsystem`) | Java/Spring Boot + Angular (JHipster) |
| **zooloo** (reescrita) | `./` (ou `desenvolvimento/zooloo`) | PHP + Adianti Framework 8.1 |

---

## Visão geral de cobertura

| Categoria | Telas allsystem | Situação no zooloo |
|---|---|---|
| Cadastros | 10 | 5 ok / 4 parciais / 5 ausentes |
| Configurações | 7 | 6 implementadas / 1 parcial |
| JB / Lotinha / Qui / Sen | 12 | em geral implementadas (Resultado JB parcial) |
| Operacional | 10 | 7 parciais / 3 ausentes |
| Relatórios | 10 | 7 parciais / 3 ausentes |

**Lógica pesada compartilhada (OK):** apuração de ganhadores continua nas **triggers do PostgreSQL** (`trg_mv_sorteio_verifica_ganhadores`, `_lotinha`, `_qui_sen`). Os dois sistemas gravam o resultado; o banco calcula premiados.

### Legenda de status

| Status | Significado |
|---|---|
| **Implementado** | Tela existe e cobre o fluxo principal com paridade de lógica |
| **Parcial** | Tela existe, mas faltam campos, validações, ações ou a lógica diverge |
| **Não implementado** | Sem controller/menu (pode haver apenas model) |

---

## 1. Cadastros

| Tela allsystem | Zooloo | Status | Lógica / gaps principais |
|---|---|---|---|
| **Área** | `AreaList` / `AreaForm` | **Implementado** | CRUD completo; paridade de campos (`descricao`, `ativo`) |
| **Setorista/Coletor** | `GerenteList` / `GerenteForm` | **Parcial** | Cria `SystemUser` + grupo GERENTE. **Falta no form:** `acesso_web`. Multi-área: feito (campo Áreas) |
| **Vendedor** | `VendedorList` / `VendedorForm` | **Parcial** | Cria usuário + grupo VENDEDOR; cascade área→coletor. `observacao` existe mas **não vai pro layout**. Flags de reimpressão avançadas sem UI |
| **Extração** | `ExtracaoList` / `ExtracaoForm` | **Parcial** | Dias da semana, hora, calc_sorteio. **Faltam:** `gerar_restante`, auto `premiacao_maxima` pelo calc. Avisa quando a extração ativa não tem dia |
| **Modalidade** | `ModalidadeList` / `ModalidadeForm` | **Parcial** | Multiplicador e limites ok. "Valor Palpite" da Milhar Moto e jogos `informar_valores_modalidade = N` sem multiplicador corrigidos (2026-12-11). **Faltam:** max prêmio diário/poule |
| **Terminal** | `TerminalList` / `TerminalForm` | **Implementado** | No menu (commit 22d80b1). Vincula terminal a vendedor; model sem `area_id` |
| **Grade Comissão + Itens** | — | **Removido** (2026-12-09) | O legado esconde a tela e nenhuma trigger lê a grade. Tabelas apagadas em 2026-12-26 |
| **Vendedor Comissão Modalidade** | `VendedorModComissao*` | **Implementado** (2026-12-09) | Área/modalidade/vendedor opcionais (exige área ou modalidade), comissão 0–100%, uma linha por combinação. É a comissão que a venda usa |
| **Setorista Área** | `GerenteForm` (campo Áreas) | **OK** (2026-12-05) | Gerente com várias áreas em `cfg_coletor_area`; no máximo um gerente por área. `outras_areas` removido |
| **Modalidade Bilhetinho** | só model | **Não implementado** | Sem tela de multiplicadores por colocação |
| **Milhar instantânea (MINST)** | `InstantaneaModalidadeList` / `InstantaneaModalidadeForm` (JB → Instantânea) | **OK** (2026-12-05) | Paridade com o legado: sorteio no ato da venda e trava da banca. Centena, Dezena e Grupo instantâneos (CINST, DINST, GINST) vão **além do allsystem**, vindos das pules da banca |

### Detalhamento — Cadastros

#### 1.1 Área — Implementado

| Campo | allsystem | zooloo |
|---|---|---|
| `area_id` | sim | sim |
| `descricao` | obrigatório | obrigatório |
| `ativo` | checkbox | combo S/N |
| `complemento` | comentado no domain | ausente (alinhado) |

Sem side effects relevantes.

#### 1.2 Gerente (Coletor) — Parcial

| Campo | allsystem | zooloo form | zooloo model |
|---|---|---|---|
| `coletor_id`, `nome`, `area_id` | sim | sim | sim |
| login / senha | sim | sim | via `SystemUser` |
| `acesso_web` | editável | **ausente no form** | existe |
| `outras_areas` | editável | substituído pelo campo Áreas | removido (2026-12-26) |
| `ativo` | sim | sim | sim |

**Side effects:** allsystem cria User JHipster (`lastName=SETORISTA`); zooloo cria `SystemUser` + grupo GERENTE.

**Desativar/excluir (2026-12-09):** desativar solta as áreas (o legado só considera gerente
ativo, `ColetorService.java:89-91`) e reativar devolve só as livres. Excluir apaga gerente, áreas e
usuário como o legado (`ColetorService.java:77-81`), mas gerente com vendedor ou movimento recebe
mensagem para desativar em vez do erro de FK. Login em minúsculas e único sem diferenciar
maiúsculas; senha de 3 a 16 caracteres, como no form do legado.

**Gaps:** `acesso_web` sem UI. `outras_areas` foi substituído por `cfg_coletor_area` (1.9).

#### 1.3 Vendedor — Parcial

- Criação de usuário + grupo VENDEDOR: ok. Salvar só acrescenta o grupo, sem tirar os outros
  (2026-12-09). Criar grava `treinamento = 'N'`, como o legado (antes dava erro de NOT NULL;
  2026-12-11).
- Login em minúsculas, único sem diferenciar maiúsculas na criação e na edição; senha de 3 a 16
  caracteres (legado `vendedor-update.component.html`). Ativar/desativar copia o estado para o
  usuário (2026-12-09).
- Exclusão: o legado exclui (`VendedorService.java:78-81`); o zooloo não, por decisão, para
  preservar o histórico dos relatórios. Só desativar (2026-12-09).
- Cascade área → coletores ativos: ok.
- `observacao` instanciado e **não adicionado ao layout**.
- Diálogo "Avançado" do legado: cancelar, pagar, reimprimir e comissão estão no `VendedorForm`. Faltam
  `pode_reimprimir_sort_pago`, `pode_reimprimir_sort_pago_outro` e `pode_reimprimir_outro` (B92 em `tech-debt.md`).

#### 1.4 Extração — Parcial

| Campo | allsystem | zooloo |
|---|---|---|
| descricao, descricao_mobile, hora_limite | sim | sim (mobile até 6 caracteres) |
| premiacao_maxima | auto do CalcSorteio | manual, sem auto |
| calc_sorteio / dias da semana | sim | sim (cálculo obrigatório, padrão 1) |
| dia_sorteio_inicial | só na criação | sempre required |
| ultimo_sorteio_numero | só na criação | só na criação |
| gerar_restante / limite_palpite | sim (condicional) | **ausente** (`limite_palpite` não era lido; coluna removida em 2026-12-26) |

Trigger DB `trg_mv_cad_extracao_cria_sorteios` compartilhada (schema).

#### 1.5 Modalidade — Parcial

- Desabilitar multi/limites se `informar_valores_modalidade = N`: ok. Esses jogos (MI, MC, MCI,
  CI, MCD, CD) salvam sem multiplicador e gravam os três campos NULL, como o legado; nos demais o
  multiplicador é obrigatório (2026-12-11).
- Jogo só uma vez (`NOT IN` modalidades já criadas): ok.
- Max prêmio diário/poule e colocações 02–05: sem UI no zooloo.
- "Valor Palpite" da Milhar Moto (jogos 34/35/36) grava em `multiplicador_colocacao_01`, volta na
  edição e só aparece nesses jogos (2026-12-11).

#### 1.6 Terminal — Implementado

Campos allsystem: `serial`, `tipo` (PC/SMART/POS/MOBILE), `area`, `vendedor`, `multiploUsuario`, `ativo`.  
Zooloo: `TerminalForm`/`TerminalList` no menu (commit 22d80b1) com `serial`, `vendedor_id`, `tipo`,
`multi_usuario` e `ativo`. Não tem `area_id`; a área vem do vendedor.

#### 1.7 Grade Comissão — Removido (2026-12-09)

O legado esconde a tela (`new-menu.component.html:210-218`, comentado) e nenhuma trigger de
comissão lê a grade. Telas e models apagados; tabelas `cfg_grade_comissao`/`_itens` removidas em
2026-12-26.

#### 1.8 Vendedor Comissão Modalidade — Implementado (2026-12-09)

Configurações › Vendedor Comissão Modalidade grava `cfg_vendedor_mod_comissao` (área, modalidade e
vendedor opcionais, comissão), que `func_trg_mv_jb_sorteio_comissao` lê na venda. Ordem de
precedência em [dominio.md](../product-specs/dominio.md). Não confundir com **Área Comissão
Modalidade**, que não tem efeito.

#### 1.9 Setorista Área — Implementado (2026-12-05)

- Tabela `cfg_coletor_area`, editada no `GerenteForm` (várias áreas; área exclusiva de um gerente).
- Filtra as áreas e vendedores que o gerente vê no painel (`EscopoAcesso`) e a carteira da coleta.
- Diferença do legado: não há `outras_areas`; o gerente vê sempre as áreas dele.

#### 1.10 Modalidade Bilhetinho — Não implementado

Model `CadModalidadeBilhetinho.php` existe; sem Form/List. PK composta modalidade + colocação.

#### 1.11 Jogos instantâneos — Implementado (2026-12-05)

- **MINST (paridade):** um sorteio próprio por item vendido, feito na trigger do insert
  (`func_sorteio_milhar_instanaea`); trava da banca refaz o sorteio até sair sem prêmio quando
  passa do máximo diário ou do máximo por poule; venda liga/desliga por
  `cfg_parametros.ativo_instantaneo`.
- **CINST, DINST, GINST (além do legado):** mesmas regras, palpites de 3, 2 e 2 dígitos,
  resultado sempre em milhares. Vieram das pules em PDF da banca.
- **Desvios do legado:** quantidade de prêmios por modalidade (`qtd_premios`, 1 a 10; legado
  sorteava sempre 10); tipo de jogo próprio "Mod. Instantânea" (`int_jogo.filtro_banca` 5) nos
  relatórios por tipo; cadastro em tela própria (JB → Instantânea) em vez da Modalidade comum;
  `qtd_max_palpites` por aposta; milhar `0000` no sorteio (legado: 0001 a 9999).
- Plano: `docs/exec-plans/completed/2026-12-03-milhar-instantanea.md`.

---

## 2. Configurações

| Tela | Zooloo | Status | Lógica |
|---|---|---|---|
| **Área Extração** | `AreaExtracaoList` | **Implementado** | Toggle criar/apagar vínculo. Gap: setorista multi-área (só 1 área do gerente) |
| **Área Cotação** | `AreaCotacao*` | **Implementado** | area + modalidade + extração opcional (“TODAS”) + multiplicador; valida duplicata. Combo só com as modalidades em que a trigger aplica a cotação |
| **Área Limite** | `AreaLimite*` | **Implementado** | CRUD + bloqueio de duplicata na criação e na edição, índice único `(area_id, modalidade_id)`; combo só JB |
| **Área Comissão Modalidade** | — | **Removido** (2026-12-11) | Sem efeito: nenhuma trigger lê `cfg_area_comissao_modalidade` e o legado esconde a tela. Tela, model e `system_program` apagados; a tabela saiu em 2026-12-26 |
| **Palpite Cotado** | `PalpiteCotado*` | **Implementado** | Cotação especial por palpite, com o tamanho do jogo da modalidade (milhar 4, centena 3, dezena 2, grupo 01–25) |
| **Extração Descarga** | `ExtracaoDescarga*` | **Implementado** | Limite por extração×modalidade; combo só JB |
| **Parâmetros** | `Parametros*` | **Parcial** | Muitos flags expostos (legado esconde). Cascata sena→quadra / quina→terno do Angular **não portada** |

### Detalhamento — Configurações

#### 2.1 Área Extração

- Ativar: INSERT em `cfg_area_extracao`; desativar: DELETE.
- Zooloo lista só extrações ativas; legado lista todas.
- Filtro de área do setorista: legado multi-área; zooloo só `gerente.area_id`.

#### 2.2–2.6 Demais configs

CRUD com paridade de campos e, em vários casos, validações de duplicidade mais rígidas no PHP do que no front legado. Aplicação dos limites/cotações ocorre na venda/API/triggers, não na própria tela.

#### 2.7 Parâmetros — Parcial

Campos no model (`cfg_parametros`): nome_banca, cnpj, telefone, cidade, estado, site, email, mensagem_01..05, valor_milhar_brinde, valor_bilhetinho, ativo_bilhetinho, ativo_modalidade, qtde_num_mi/ci/mci, ativo_instantaneo, ativo_quininha/seninha/lotinha/jb, sena_inc_*, quina_inc_*, ativo_milharpremiada, valor_milharpremiada.

| Item | allsystem | zooloo |
|---|---|---|
| Flags de jogo (ativo_jb, bilhetinho…) | não editáveis no form Angular | todos expostos |
| Cascata sena/quina | `verificaSena()` / `verificaQuina()` | não implementado |
| `valor_bilhetinho` | no domain | no model e no `ParametrosSistemaForm` |

---

## 3. Resultados e jogos derivados

| Tela | Zooloo | Status | Lógica |
|---|---|---|---|
| **Resultado JB** | `ResultadoList` / `ResultadoForm` | **Parcial** | Digitar do 1º até a `premiacao_maxima` da extração (os campos acima dela ficam desabilitados), grupo/bicho, salvar/limpar/encerrar com log, só depois de data + hora e com todos os prêmios; correção de sorteio encerrado por Master e Administrador. **Faltam:** botão **Sortear** automático (`calculo_id` 2/3/6), prêmios derivados calc 4/5 |
| **Lotinha** (extr./mod./resultado) | `lotinha/*` | **Implementado** | 15 dezenas; trigger lotinha no DB |
| **Quininha** | `quininha/*` | **Implementado** | 5 dezenas; prêmios quina/quadra/terno |
| **Seninha** | `seninha/*` | **Implementado** | 6 dezenas; prêmios sena/quina/quadra |
| **Resultado instantâneo** | `ResultadoList` (extração instantânea) | **Implementado** | Sorteado na venda; no painel é só leitura (salvar, limpar e encerrar recusados) |

### Mapa: onde está a lógica

| Capacidade | PHP (zooloo) | Banco (trigger) | Faltando |
|---|---|---|---|
| Lançar números JB | ✓ | — | — |
| Validar data + hora do sorteio | ✓ | — | — |
| Encerrar/limpar sorteio | ✓ | — | — |
| Corrigir sorteio encerrado | ✓ (Master/Administrador) | ✓ (reapura) | — |
| Calcular ganhadores | — | ✓ | — |
| Sortear automático JB | — | — | ✓ |
| Prêmios derivados calc 4/5 | — | — | ✓ |
| Lot/Qui/Sen resultado | ✓ | ✓ | UX menor |

---

## 4. Operacional

| Tela allsystem | Zooloo | Status | Gaps de lógica |
|---|---|---|---|
| **Consulta Vendas (vendasjb)** | `ConsultaVendasList` | **Parcial** | Lista `vw_vendajb` com detalhe do bilhete (`onView`). Filtro de tipo (`filtro_banca`) desde 2026-12-14. **Sem:** **cancelar**, limpar impressão, valor mínimo |
| **Vendas por Sorteio** | `VendasPorSorteioList` | **Parcial** | Histórico 7 dias; alterar data do sorteio existe. Exclui bilhetes cancelados de propósito (o legado inclui; decisão de 2026-12-07). **Sem:** drill-down |
| **Premiação** | `PremiacaoList` | **Parcial** | Paga em nível `MovJbSorteio`. Legado paga **por palpite** + “pagar todos” + flags de colocação. `jogo_id` da Quininha é 25 nos dois |
| **Apuração** | `ApuracaoList` | **Implementado** | Bilhetes do dia (NSU, poule, vendedor, palpites, valor), mesma query do legado |
| **Mapa de Apostas** | `MapaApostasList` | **Parcial** | Coluna Bicho existe; filtros diferentes (sorteio vs data+extração+modalidade) |
| **Listagem de Bilhetes** | `BilheteList` | **Parcial** | Coluna poule existe; área não é obrigatória |
| **Descarrego JB** | `DescarregoList` | **OK** (2026-12-05) | Consulta 1P–10P/PP, Processar, Processar Todas, histórico, PDF, contagem até a hora limite e log. Testes em `tests/integration/descarrego.test.php` |
| **Bilhetinho** | — | **Não implementado** | Só models (`MovBilhetinho*`) |
| **Caixa Vendedor** | — | **Não implementado** | (backend legado já era frágil) |
| **Milhar Premiada** | — | **Não implementado** | Só flags em Parâmetros |

### Detalhamento — Operacional

#### 4.1 Consulta Vendas

- **allsystem:** `VendasJbService` → `VW_VENDAJB`; popup detalhe; cancelar com motivo; limpar impressão; filtros tipo/valor mín/NSU.
- **zooloo:** `SELECT * FROM vw_vendajb ... LIMIT 500`; filtros data/área/extração/vendedor/situação/NSU; detalhe do bilhete (`onView`); sem ações mutáveis.

#### 4.2 Premiação

- **allsystem:** native query em `mov_jb_sort_palpite` com `ganhou_colocacao_01..10`; pagar individual e pagar todos; grava por palpite.
- **zooloo:** `vw_vendajb` com `sorteado = 'S'`; pagar por bilhete (todos os itens premiados) via
  `PagamentoPremio`, gravando `pago_em`, `pago_usuario_id` e chave; prazo em
  `cfg_parametros.dias_prazo_premio`. App paga pelo `PremioRestService`.

#### 4.3 Descarrego (paridade em 2026-12-05)

- **allsystem:** CTE com `jogou_colocacao` / `processado_colocacao`; limite `cfg_extracao_descarga` ou modalidade; Processar / Processar Todas; PDF; grava `data_jb_sort_palpite`.
- **zooloo:** mesma consulta (detalhada 1P–10P e agrupada PP, pendentes e descarregadas) e o mesmo
  processamento. Como no legado: Processar vale para todas as áreas (o filtro de área só limita a
  consulta); botões só com o sorteio aberto, negados também no servidor; total do rodapé soma a
  consulta inteira; nenhuma linha afetada = "Erro ao processar!"; PDF com nome da banca e TOTAL;
  contagem "Xh Ym Zs para encerrar"; combo só com extrações ativas.
- **Diferenças intencionais:** o log da ação (legado `register_log`) vai para `system_change_log`
  (`operation = 'Descarrego'`, `columnname` = histórico do legado); o combo de extração também
  filtra `filtro_banca = 1` (JB); o gerente só consulta (sem botões de ação).

#### 4.4 Apuração

Mesmo conceito do legado: bilhetes do dia a partir de `mov_jb`, com NSU, poule, vendedor, data,
extração, palpites e valor. Desde 2026-12-14 o rodapé de todos os relatórios soma a consulta inteira, no SQL (`RelatorioPaginacaoHelper::fetchTotais`).

---

## 5. Relatórios

| Tela allsystem | Zooloo | Status | Observação |
|---|---|---|---|
| Geral Extração JB | `MovimentoExtracaoList` | **Parcial** | Quebra **área** vs legado **vendedor** |
| Geral Caixa JB | `GeralCaixaJbList` | **Implementado** (2026-12-26) | Filtro de área e Gerente sem erro de coluna ambígua (2026-12-11). Filtro de tipo (`filtro_banca`) e linha de total desde 2026-12-14. Desvio do legado (B34): prêmio pago na linha de quem pagou (“BANCA” se não foi vendedor), pela data do pagamento ou da venda (filtro “Prêmio pago por”), inclusive de bilhete cancelado depois; menu rotulado de forma confusa (“Movimento Geral Financeiro”) |
| Geral Financeiro | `GeralFinanceiroList` | **Implementado** (2026-12-14) | Fórmula do legado: vendas pela data da venda; prêmios pela data do pagamento (`mov_jb_sorteio.pago_em`), na linha de quem pagou (`pago_usuario_id`, “BANCA” se não foi vendedor), separando pagos e de terceiros. Agrupa por vendedor (id), não por nome. Desvio do legado (CR-12, 2026-12-21): pagamento sem `pago_em` conta no dia da venda e pagamento de bilhete cancelado depois também conta (igual a `CaixaResumo` e `Coleta`) |
| Geral Comissão | `GeralComissaoList` | **Implementado** | Modos vendedor/área; gaps de perfil |
| Vendas por Modalidade | `MovimentoVendasModalidadeList` | **Parcial** | Agrupamento **invertido** vs service Java. Filtro de vendedor e combos em ordem alfabética desde 2026-12-14 |
| Vendas por Vendedor | `MovimentoVendasVendedorList` | **Parcial** | Dimensão diferente do legado |
| Vendas por Extração | `MovimentoVendasExtracaoList` | **Parcial** | Mais métricas; filtro de vendedor existe |
| Geral Vendas Área | — | **Não implementado** | |
| — (não existe no allsystem) | `ColetaList` | **Implementado** (2026-12-26) | Saldos e lançamentos da coleta, só leitura; mesmos valores do app (`Coleta`) |
| — (não existe no allsystem) | `CobrancaPixList` | **Implementado** (2026-12-26) | Cobranças Pix da venda e fila "Pago — estornar" |
| — (não existe no allsystem) | `CircularList` (Configurações) | **Implementado** (2026-12-27) | Avisos da banca ao vendedor, por área e vigência, com contagem de leituras |
| — (não existe no allsystem) | `MeioPagamentoList` (Configurações) | **Implementado** (2026-12-26) | Bloqueio de Dinheiro e Pix por banca, área e vendedor |
| Geral Caixa (Bilhetinho) | — | **Não implementado** | Depende de bilhetinho |
| Geral Extração (Bilhetinho) | — | **Não implementado** | Depende de bilhetinho |

### Arquivos de evidência (zooloo)

| Tela | Arquivo |
|---|---|
| Consulta Vendas | `app/control/relatorio/ConsultaVendasList.php` |
| Vendas por Sorteio | `app/control/relatorio/VendasPorSorteioList.php` |
| Premiação | `app/control/premiacao/PremiacaoList.php` |
| Apuração | `app/control/relatorio/ApuracaoList.php` |
| Mapa Apostas | `app/control/relatorio/MapaApostasList.php` |
| Bilhetes | `app/control/relatorio/BilheteList.php` |
| Descarrego | `app/control/descarrego/DescarregoList.php` |
| Mov. Extração | `app/control/relatorio/MovimentoExtracaoList.php` |
| Geral Caixa JB | `app/control/relatorio/GeralCaixaJbList.php` |
| Geral Financeiro | `app/control/relatorio/GeralFinanceiroList.php` |
| Geral Comissão | `app/control/relatorio/GeralComissaoList.php` |
| Vendas Modalidade | `app/control/relatorio/MovimentoVendasModalidadeList.php` |
| Vendas Vendedor | `app/control/relatorio/MovimentoVendasVendedorList.php` |
| Vendas Extração | `app/control/relatorio/MovimentoVendasExtracaoList.php` |
| Menu | `menu.xml` |

### Services Java de referência (allsystem)

| Tela | Service | Resource |
|---|---|---|
| Vendas | `VendasJbService.java` | `VendasJbResource.java` |
| Premiação | `PremiacaoJbService.java` | `PremiacaoJbResource.java` |
| Apuração | `ApuracaoJbService.java` | `ApuracaoJbResource.java` |
| Descarrego | `DescarregojbService.java` | `DescarregojbResource.java` |
| Geral Ext. JB | `GeralExtracaoJbService.java` | `GeralExtracaoJbResource.java` |
| Geral Caixa JB | `GeralCaixaJbService.java` | `GeralCaixaJbResource.java` |
| Geral Financeiro | `GeralFinanceiroService.java` | `GeralFinanceiroResource.java` |
| Comissão | `GeralComissaoService.java` | `GeralComissaoResource.java` |

---

## 6. Gaps transversais

| Tema | allsystem | zooloo |
|---|---|---|
| Filtro tipo de jogo (`filtro_banca`) | Combo JOGOS/QUI/SEN/BIL em várias telas | Quase sempre ausente |
| Restrição por perfil (coletor/setorista) | Áreas filtradas | Gerente: combos, listas e relatórios filtrados pelas áreas dele (`EscopoAcesso`) |
| Multi-área do setorista | `cfg_coletor_area` | `GerenteForm` (área exclusiva por gerente) |
| Export PDF | Descarrego | Descarrego (Download PDF) |
| Ações mutáveis | Cancelar, pagar palpite, descarregar, alterar data | Pagar (bilhete) em Premiação, descarregar, alterar data |
| Service layer | `*Service` + native SQL no backend | SQL no próprio controller `TPage` |
| Paginação | lista completa em geral | `LIMIT 200–500` em várias telas |
| REST mobile | APIs Java | Existe REST (`VendasJb`, `Bilhete`, `Terminal`, `Resultado`…), mas telas admin ≠ API mobile |

### TODOs já conhecidos no projeto

- Ao deixar um Gerente inativo, também deixar o usuário do sistema inativo (parcial na list).

Acompanhados em `docs/exec-plans/tech-debt.md`.

---

## 7. REST no zooloo (contexto mobile / API)

Local: `app/service/rest/`

| Service | Observação |
|---|---|
| `ApplicationAuthenticationRestService` | JWT login/logout/refresh |
| `VendasJbRestService` | vendas / cancelamento (API; tela web não espelha tudo) |
| `BilheteRestService` | bilhetes |
| `TerminalRestService` | terminal (tela admin: `TerminalList`) |
| `ResultadoRestService` | resultado |
| `SorteioRestService` | sorteio |
| `VendedorRestService` | vendedor |
| `ModalidadeRestService` | modalidade |
| `CaixaRestService` | caixa |

---

## 8. Prioridade sugerida (por impacto operacional)

### Crítico

1. ~~**Descarrego**~~ (feito em 2026-12-05)
2. **Consulta Vendas** — detalhe + cancelamento + filtros
3. **Resultado JB** — sorteio automático e regras de `calcSorteio`
4. **Premiação** — pagar por palpite + “pagar todos”

### Alto

5. ~~**Terminal**~~ (Form/List no menu, commit 22d80b1)
6. ~~**Setorista Área**~~ (feito em 2026-12-05); falta `acesso_web` no Gerente
7. ~~**Vendedor Comissão Modalidade**~~ (feito em 2026-12-09)
8. ~~**Geral Financeiro**~~ — prêmio de terceiros / pagador real (feito em 2026-12-14)

### Médio

9. ~~Grade Comissão: apagar~~ (feito em 2026-12-09)
10. Extração/Modalidade — campos e validações faltantes
11. ~~Apuração~~ (já é a mesma query do legado)
12. ~~Mapa de Apostas com coluna Bicho~~ (feito)
13. Parâmetros (cascatas sena/quina)
14. ~~Senha do Gerente~~ (campo `password` corrigido)
15. ~~Corrigir bind `multiplicador_colocacao_01` na Modalidade~~ (feito em 2026-12-11)

### Stack Bilhetinho (quando for prioridade)

16. Modalidade Bilhetinho (CRUD multiplicadores)
17. Movimento/consulta Bilhetinho
18. Relatórios Geral Caixa / Geral Extração bilhetinho
19. Milhar Premiada
20. Caixa Vendedor

---

## 9. Resposta objetiva

| Pergunta | Resposta |
|---|---|
| As telas do menu do zooloo existem? | **Sim**, a maior parte do menu atual existe |
| A lógica está 1:1 com o allsystem? | **Não** |
| Cadastros básicos (Área, configs CRUD)? | **Quase** — área e configs boas; gerente/vendedor/extração/modalidade parciais |
| Operacional “de banca”? | **Incompleto** — consulta e premiação são os maiores furos |
| Apuração de prêmio (ganhadores)? | **No banco (OK)** — compartilhada via triggers |
| Bilhetinho / Terminal / Setorista multi-área? | Bilhetinho **não implementado**; Terminal implementado; setorista multi-área feito (2026-12-05) |

---

## 10. Menu atual do zooloo (`menu.xml`)

```
Cadastros
├── Área           → AreaList
├── Gerente        → GerenteList
└── Vendedor       → VendedorList

JB
├── Extração       → ExtracaoList
├── Modalidade     → ModalidadeList
└── Resultado      → ResultadoList

Lotinha / Quininha / Seninha
├── Extração
├── Modalidades
└── Resultado

Operacional
├── Consulta Vendas
├── Vendas por Sorteio
├── Premiações
├── Apuração
├── Mapa de Apostas
├── Listagem de Bilhetes
└── Descarrego

Configurações
├── Área Extração
├── Área Cotação
├── Área Limite
├── Vendedor Comissão Modalidade
├── Palpite Cotado
├── Extração Descarga
├── Parâmetros
├── Meios de pagamento          (MeioPagamentoList)
└── Avisos ao vendedor          (CircularList)

Relatórios
├── Movimento Geral Extração
├── Movimento Geral Financeiro  (GeralCaixaJbList)
├── Movimento Geral Caixa       (GeralFinanceiroList)
├── Cobranças Pix               (CobrancaPixList)
├── Coleta                      (ColetaList)
├── Geral Comissão
├── Vendas por Modalidade
├── Vendas por Vendedor
└── Vendas por Extração
```

Grade Comissão foi removida em 2026-12-09.

---

## 11. Side effects de cadastro

| Cadastro | allsystem | zooloo |
|---|---|---|
| Área | nenhum | nenhum |
| Coletor/Gerente | cria/atualiza/deleta User | cria/atualiza SystemUser + grupo GERENTE |
| Vendedor | cria/atualiza/deleta User; treinamento=false | cria/atualiza SystemUser + grupo VENDEDOR; treinamento = N na criação |
| Extração | register log; trigger sorteios | store + trigger DB; sem audit log app |
| Modalidade | ordem / jogo único | ordem auto; jogo único |
| Terminal | CRUD | CRUD |
| Grade comissão | CRUD | — (removido) |
| Vend. com. mod. | CRUD | CRUD (área do vendedor, combinação única) |
| Setorista área | INSERT/DELETE `cfg_coletor_area` | `Gerente::gravarAreas` (via `GerenteForm`) |
| Mod. bilhetinho | update multiplicador | — |

---

*Documento gerado a partir da comparação de código entre allsystem (entities Angular + services Java) e zooloo (controllers Adianti + models). Atualizar este arquivo quando gaps forem fechados.*
