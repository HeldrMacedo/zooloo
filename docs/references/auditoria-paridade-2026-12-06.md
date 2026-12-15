# Auditoria de paridade de regras de negócio: zooloo × allsystem

**Data:** 2026-12-06
**Escopo:** as 59 telas de negócio em `app/control/`: cadastros, configurações, JB, Lotinha, Quininha, Seninha, instantânea, descarrego e relatórios. Ficaram de fora as telas de admin, log e comunicação do Adianti.
**Método:** leitura somente do código PHP do zooloo e do Java/Angular do legado (`../jballsystem/allsystem/src/main`). As funções SQL foram extraídas com `pg_get_functiondef` dos bancos `jb` (legado) e `applications` (zooloo) e comparadas por diff. Os itens marcados com ✔ foram reconferidos diretamente no código ou no banco.

> **Revisão de 2026-12-07:** corrigida a conclusão sobre `premiacao_maxima` (é a quantidade de
> prêmios e está em uso), o item de Resultado sobre a quantidade de prêmios e o nome do
> `int_jogo` 40 no `jb`. Os bancos `applications` e `teste` estavam sem a migration
> `2026-12-05_jogos_instantaneos.sql` (`int_jogo` termina em 37), então as exceções
> CINST/DINST/GINST da conclusão valem pelo código da migration e devem ser reconferidas num banco
> com ela aplicada. As correções da seção "Correções para o comparativo" foram aplicadas.

## Conclusão

- **O cálculo de prêmio está em paridade.** As triggers de apuração, prêmio, comissão, previsão e descarrego são idênticas ao legado, linha a linha. As exceções são intencionais e estão documentadas: CINST/DINST/GINST, desempate por `modalidade_id` (migration 2026-11-29), Lotinha no `atualiza_palpites` e `func_jogo_instantaneo`.
- **As divergências estão nas telas do painel:** validações que faltam, campos que não gravam, relatórios com total errado e configurações que não têm efeito.
- **`premiacao_maxima` é a quantidade de prêmios do sorteio** (1º, 1º ao 5º, 1º ao 10º) e está em
  uso nos dois sistemas: a apuração (`func_trg_mv_sorteio_regular`, `generate_series(1, varpremax)`)
  só confere colocações até ela, o `ResultadoForm` desabilita os prêmios acima dela
  (`ResultadoForm.php:293-297`) e a venda limita a colocação por ela
  (`validarColocacaoDaExtracao`, desde o plano `2026-12-07-app-venda-validacoes`). Não é teto de valor de prêmio. O que falta é só exigir o mínimo
  ao encerrar (veja Resultado, em MÉDIA).

## ALTA: regra, dinheiro ou funcionamento errado

| # | Problema | Evidência zooloo | Legado | Correção |
|---|---|---|---|---|
| 1 ✔ | **Resultado JB compara só a hora, sem a data.** Às 15h de hoje é possível lançar o sorteio de amanhã das 14h. O sorteio continua vendável e as apostas feitas depois do lançamento nunca são apuradas. A mesma falha existe em Quininha, Seninha e Lotinha (`*ResultadoForm.php:108-114`). | `ResultadoForm.php:384` | `resultadojb.componet.ts:213-230` | Comparar `data_sorteio + hora_sorteio` com o horário atual de America/Sao_Paulo. **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)) |
| 2 ✔ | **O "Valor Palpite" da Milhar Moto (jogos 34/35/36) nunca é gravado nem carregado.** O campo se chama `multiplicadorColocacao01` e o atributo é `multiplicador_colocacao_01`, então o `fromArray` descarta o valor. O app recebe 0. | `ModalidadeForm.php:50,131,151`; `Modalidade.php:32` | `modalidade-cadastro.component.html:33-36` | Renomear o campo e chamar o show/hide no `onReload`. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)) |
| 3 ✔ | **Criar vendedor pelo painel provavelmente falha.** `cad_vendedor.treinamento` é NOT NULL sem default, o campo está comentado no form e nenhum teste cobre a criação com sucesso. | `VendedorForm.php:82,326` | `VendedorService.java:46` (`setTreinamento(false)`) | Gravar `'N'` na criação e criar teste de criação. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)) |
| 4 ✔ | **O total do rodapé soma só a página (10 linhas)** em 11 relatórios: Apuração, Bilhete, ConsultaVendas, GeralComissão, GeralFinanceiro, MapaApostas, MovimentoExtração, MovimentoVendas Extração/Modalidade/Vendedor e VendasPorSorteio. Só o Descarrego foi corrigido. | `RelatorioPaginacaoHelper.php:11` e o `setTotalFunction` de cada List | Os componentes do legado somam a consulta inteira | `SUM` da consulta sem LIMIT, como no `DescarregoList`. **Corrigido em 2026-12-14** (`fetchTotais`; também `PremiacaoList` e `GeralCaixaJbList`) |
| 5 ✔ | **`GeralCaixaJbList` dá `column reference "area_id" is ambiguous`** quando há filtro de área, e sempre para o Gerente. | `GeralCaixaJbList.php:127,131` | `GeralCaixaJbService.java:57` (`p.area_id`) | Qualificar com `p.` (também `cancelado` e `data_hora`). **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)) |
| 6 ✔ | **`GeralFinanceiroList` ("Movimento Geral Caixa") usa outra fórmula.** Ele copia o Geral Caixa JB. O legado faz um UNION entre as vendas por data e os prêmios pagos pela data do pagamento e pelo pagador, separando "pagos" de "terceiros". A diferença é líquido − (pagos + terceiros). | `GeralFinanceiroList.php:192-212` | `GeralFinanceiroService.java:38-82` | Reescrever com `mov_jb_sorteio.pago_em` e `pago_usuario_id`. **Corrigido em 2026-12-14** ([plano](../exec-plans/completed/2026-12-07-auditoria-relatorios.md)) |
| 7 ✔ | **"Área Comissão Modalidade" está no menu e não tem efeito.** Nenhuma trigger, view ou PHP lê `cfg_area_comissao_modalidade`, e o legado escondeu a tela. | `menu.xml:147` | `new-menu.component.html:185-191` (comentado) | Remover do menu e do `system_program`. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)): tela, model e programas apagados; a tabela fica (`tech-debt.md`). |
| 8 ✔ | **Não existe tela para `cfg_vendedor_mod_comissao`**, a única configuração de comissão que `func_trg_mv_jb_sorteio_comissao` lê. Na prática a comissão é sempre `cad_vendedor.comissao`. | — | `new-menu.component.html:193-200` | Criar a tela "Vendedor Comissão Modalidade" |
| 9 ✔ | **Palpite Cotado exige exatamente 4 dígitos.** Não dá para cotar centena, dezena ou grupo, que são pagos com prêmio cheio. | `PalpiteCotadoForm.php:61-63,103-106` | `papilte-cotado-update.component.html:22-23` | Validar pelo `int_jogo.tamanho_max` da modalidade |
| 10 ✔ | **O resultado de Quininha, Seninha e Lotinha aceita dezena repetida e fora da faixa.** Com `05,05,10,20,30`, uma cartela com 4 acertos ganha a quina, porque `@>` ignora duplicatas. O legado tem o mesmo defeito. | `QuininhaResultadoForm.php:90-103` (idem Sen/Lot) | Só a máscara | Recusar repetidas e exigir valores entre 01 e `qtd_dezenas_grade`. **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)) |
| 11 ✔ | **Sorteio encerrado não pode ser corrigido por ninguém**, em nenhum jogo. Um resultado errado e encerrado deixa ganhadores errados, que só se corrigem por SQL. | `ResultadoForm.php:378,453`; `QuininhaResultadoForm.php:185,223` | `PERM_ALTERAR_SORTEIO_FECHADO` (`resultadojb.componet.ts:139-147`); tela "Avançado" de Qui/Sen/Lot | Ação de correção só para Master e Administrador, com log (decisão de 2026-12-07). **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)) |

## MÉDIA: validação faltando ou dado inconsistente

### Resultado
- O limite superior de prêmios já é respeitado: os campos acima de `premiacao_maxima` ficam
  desabilitados e a apuração ignora as posições a mais. Falta o mínimo: nem `onSave` nem
  `onConfirmCloseDraw` (que só recusa resultado vazio) conferem a quantidade, então uma extração de
  5 prêmios pode ser encerrada com 3, e quem apostou no 4º ou no 5º nunca é apurado
  (`ResultadoForm.php:389-404,508`; legado `permitirBotaoSalvar` em
  `resultadojb.componet.ts:395-404`). **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)): salvar e encerrar
  exigem todos os prêmios.
- O texto livre do resultado não é validado:
  - `12345` vira `2345` em silêncio;
  - `1234;5678` vira um único prêmio;
  - letras geram erro SQL cru.

  Evidência: `ResultadoForm.php:85-87,389`. Correção: `^\d{4}$` por item. **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)).
- `QuininhaResultadoForm::onSave` não chama `assertExtracaoQuininha`, enquanto Seninha chama em `:183`. Um POST forjado grava dezenas num sorteio de JB. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)).

### Modalidade, extração e descarga
- O multiplicador é obrigatório também nos jogos com `informar_valores_modalidade='N'` (MI, MC, MCI, CI, MCD, CD). Como o campo fica readonly e vazio, essas modalidades não podem ser cadastradas (`ModalidadeForm.php:57,137-140,160`). **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)): a obrigatoriedade depende do jogo e os jogos 'N' gravam NULL, como o legado.
- `Modalidade::validarCartela` aceita uma quantidade maior ou igual à grade (sempre ganha) ou menor que as dezenas sorteadas (nunca ganha) (`Modalidade.php:48-64`). **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)): recusa a cartela inteira e menos dezenas que o menor acerto premiado (QUI 3, SEN 4, LOT 15).
- ExtracaoDescarga recusa limite 0. No legado, 0 desliga o descarrego daquela extração (`ExtracaoDescargaForm.php:100-104`; `DescarregojbService.java:53,85`). **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)): o form aceita 0 e grava com `Dinheiro`; o `DescarregoList` já ignorava 0.
- Falta o campo "Número do Último Sorteio" na criação da extração, então uma extração migrada recomeça a numeração em 1 (`ExtracaoForm.php`; legado `extracao-update.component.html:119-123`). **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)).
- (incerto) `limite_palpite` da extração está comentado e o parâmetro `limite_extracao` não tem efeito (`ExtracaoForm.php:58,118`). **Verificado em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)): ninguém lê nos dois sistemas (só a tela do legado grava); remoção em `tech-debt.md`.

### Configurações por área
- O REST `/modalidades/disponiveis` duplica a modalidade quando há uma cotação TODAS e outra específica, e não segue a precedência da trigger (`ModalidadeRestService.php:268-274`). Correção: `LATERAL ... ORDER BY extracao_id NULLS FIRST LIMIT 1`. **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md)).
- Área Limite e Área Comissão checam duplicidade só no insert, e não há índice único (`AreaLimiteForm.php:81`, `AreaComissaoModalidadeForm.php:83`). **Área Limite corrigida em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md)): checa também na edição e tem `uq_area_limite`. Área Comissão saiu do sistema em 2026-12-11.
- O combo de Área Cotação oferece modalidades em que a trigger ignora a cotação: Qui, Sen, Lot, Bilhetinho e modalidades sem multiplicador (`AreaCotacaoForm.php:53-56`). **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md)); também ficam fora os compostos MI/CI/MC/MCI/MCD/CD, que usam a cotação da Milhar/Centena/Dezena.

### Cadastros
- Gerente inativo continua dono das áreas. Um vendedor novo herda esse gerente e a única área dele não pode ser transferida (`Gerente.php:57-71,84-86,129-137`; legado filtra `ativo='S'` em `ColetorService.java:89-91`). **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- Excluir gerente sempre dá erro de FK cru e não remove o usuário (`GerenteList.php:140-145`; legado `ColetorService.java:77-81`). **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- Trocar o login do vendedor não checa duplicidade, e `system_users.login` não tem índice único (`VendedorForm.php:294-301`). **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- `VendedorList::onDelete` está sem botão, mas continua público e o Gerente alcança pela URL (`VendedorList.php:218,405`; `EscopoAcesso.php:52`). **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)): exclusão bloqueada para todos os perfis; vendedor só é desativado.
- O usuário administrativo não tem restrição por área (já registrado em `tech-debt.md`).

### Relatórios
Corrigidos em 2026-12-14 ([plano](../exec-plans/completed/2026-12-07-auditoria-relatorios.md)):
- ~~Falta o filtro de tipo (`filtro_banca`) em ConsultaVendas e GeralCaixaJb.~~
- ~~GeralCaixaJb não tem linha de total.~~
- ~~Vendas por Modalidade não tem filtro de vendedor nem ordenação.~~ Ordem alfabética nos combos, como o legado.
- ~~Vendas por Sorteio exclui cancelados e o legado inclui.~~ Mantido e documentado no comparativo: o zooloo está certo do ponto de vista do negócio.

## BAIXA

- Não há log de auditoria de lançar, limpar e encerrar resultado, em nenhum jogo. **Corrigido em 2026-12-15** ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)): `system_change_log`.
- As telas de Qui/Sen/Lot abrem mesmo com `ativo_*` desligado. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)): avisam ao abrir e o `onSave` recusa.
- O botão Excluir da extração chama um `onDelete` vazio. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)): botão e método removidos (a FK de `mov_sorteio` impede excluir extração com sorteio, também no legado).
- O rótulo de `'U'` em `exibe_premiacao` é "Último"; no legado é "NSU". **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)); o filtro da `VendedorList` usava valores inexistentes e passou a S/N/U.
- Salvar vendedor executa `clearParts()` e remove os outros grupos do usuário. **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- Ativar/desativar gerente e vendedor inverte `user->active` em vez de copiar o estado, e quebra se `usuario_id` for nulo. **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- Login não é convertido para minúsculas e a senha não tem o limite de 3 a 16 caracteres. **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
- A cascata Sena/Quina não foi portada (o campo não tem efeito).
- Lotinha: o prêmio fica congelado na venda, enquanto o legado usa a cotação vigente na apuração. O valor é o mesmo se a cotação não mudar, mas o desvio não está documentado. **Documentado em 2026-12-11** em `dominio.md`.
- `func_trg_mv_sorteio_lotinha` e `func_trg_mv_sorteio_qui_sen` não têm migration versionada; só existem no banco. **Corrigido em 2026-12-11**: `2026-12-07_triggers_loterias.sql`.
- Os combos de modalidade (ExtracaoDescarga, AreaLimite, PalpiteCotado) e a ordenação de modalidades não filtram `filtro_banca` do JB. **Corrigido em 2026-12-09** ([plano](../exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md)).
- A extração não limita `descricao_mobile` a 6 caracteres e não avisa quando "ativo sem dias" faz a trigger inativá-la. **Corrigido em 2026-12-11** ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)).

## Iguais ao legado, mas suspeitos (confirmar com o negócio)

Cotação, comissão e calc 2 a 6 estão em `tech-debt.md` ("Decisões pendentes do negócio").

- **Cotação:** com `nulls first`, a cotação TODAS vence a cotação da extração específica.
- **Comissão:** a configuração por vendedor só vale se não houver nenhuma configuração por área.
- **`int_jogo` 40:** é TREVO DA SORTE no `jb` e GINST no zooloo. A migration `2026-12-05_jogos_instantaneos.sql` aborta se o banco de produção vier de dados do legado. Decisão de 2026-12-07: as migrations mandam, então 40 continua GINST e a trava da migration fica como está.
- **`int_calculo_sorteio`:** só tem o calc 1 nos dois bancos. Os gaps de calc 2 a 6 só importam se produção usar esses cálculos.

## Correções para `comparativo-allsystem-zooloo.md` (aplicadas em 2026-12-07)

- **Já está resolvido, mas o doc ainda aponta como pendente:**
  - tela de Terminal;
  - campo `password ` do Gerente;
  - `valor_bilhetinho`;
  - poule em Bilhetes;
  - coluna Bicho no Mapa;
  - detalhe em ConsultaVendas;
  - filtro de vendedor em Vendas por Extração;
  - Apuração (já é a mesma query do legado).
- **Erros factuais:**
  - "Quininha 25 vs 32": é 25 nos dois;
  - "informar_valores N ok": não está ok;
  - Grade Comissão "pôr no menu": o legado também a esconde e ela não entra em cálculo, então a recomendação deve ser apagar.
- **Ausentes no doc:** todos os itens ALTA acima.

## Próximos passos sugeridos

Cada passo virou um plano em `docs/exec-plans/active/` (2026-12-07):

1. Correções rápidas: itens 2, 3, 5 e 7, mais o assert da Quininha ([plano](../exec-plans/completed/2026-12-07-auditoria-correcoes-rapidas.md)).
2. Resultado: hora com data, mínimo de prêmios ao encerrar, validação do texto livre, dezenas repetidas e correção de sorteio encerrado por Master e Administrador ([plano](../exec-plans/completed/2026-12-07-auditoria-resultado.md)).
3. Relatórios: total da consulta inteira num helper comum e reescrita do GeralFinanceiro ([plano](../exec-plans/completed/2026-12-07-auditoria-relatorios.md)).
4. Comissão e cotação: tela "Vendedor Comissão Modalidade" e Palpite Cotado pelo tamanho do jogo ([plano](../exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md), concluído em 2026-12-09).
5. Cadastros de gerente, vendedor e usuário ([plano](../exec-plans/completed/2026-12-07-auditoria-cadastros.md)).
6. Extração, modalidade, loterias, triggers versionadas e `tech-debt.md` com as decisões pendentes do negócio ([plano](../exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md)).
