# Auditoria de paridade de regras de negócio: zooloo × allsystem

**Data:** 2026-12-06
**Escopo:** as 59 telas de negócio em `app/control/`: cadastros, configurações, JB, Lotinha, Quininha, Seninha, instantânea, descarrego e relatórios. Ficaram de fora as telas de admin, log e comunicação do Adianti.
**Método:** leitura somente do código PHP do zooloo e do Java/Angular do legado (`../jballsystem/allsystem/src/main`). As funções SQL foram extraídas com `pg_get_functiondef` dos bancos `jb` (legado) e `applications` (zooloo) e comparadas por diff. Os itens marcados com ✔ foram reconferidos diretamente no código ou no banco.

## Conclusão

- **O cálculo de prêmio está em paridade.** As triggers de apuração, prêmio, comissão, previsão e descarrego são idênticas ao legado, linha a linha. As exceções são intencionais e estão documentadas: CINST/DINST/GINST, desempate por `modalidade_id` (migration 2026-11-29), Lotinha no `atualiza_palpites` e `func_jogo_instantaneo`.
- **As divergências estão nas telas do painel:** validações que faltam, campos que não gravam, relatórios com total errado e configurações que não têm efeito.
- **Não existe teto de prêmio em nenhum dos dois sistemas:** `premiacao_maxima` é lida e nunca usada.

## ALTA: regra, dinheiro ou funcionamento errado

| # | Problema | Evidência zooloo | Legado | Correção |
|---|---|---|---|---|
| 1 ✔ | **Resultado JB compara só a hora, sem a data.** Às 15h de hoje é possível lançar o sorteio de amanhã das 14h. O sorteio continua vendável e as apostas feitas depois do lançamento nunca são apuradas. A mesma falha existe em Quininha, Seninha e Lotinha (`*ResultadoForm.php:108-114`). | `ResultadoForm.php:384` | `resultadojb.componet.ts:213-230` | Comparar `data_sorteio + hora_sorteio` com o horário atual de America/Sao_Paulo |
| 2 ✔ | **O "Valor Palpite" da Milhar Moto (jogos 34/35/36) nunca é gravado nem carregado.** O campo se chama `multiplicadorColocacao01` e o atributo é `multiplicador_colocacao_01`, então o `fromArray` descarta o valor. O app recebe 0. | `ModalidadeForm.php:50,131,151`; `Modalidade.php:32` | `modalidade-cadastro.component.html:33-36` | Renomear o campo e chamar o show/hide no `onReload` |
| 3 ✔ | **Criar vendedor pelo painel provavelmente falha.** `cad_vendedor.treinamento` é NOT NULL sem default, o campo está comentado no form e nenhum teste cobre a criação com sucesso. | `VendedorForm.php:82,326` | `VendedorService.java:46` (`setTreinamento(false)`) | Gravar `'N'` na criação e criar teste de criação |
| 4 ✔ | **O total do rodapé soma só a página (10 linhas)** em 11 relatórios: Apuração, Bilhete, ConsultaVendas, GeralComissão, GeralFinanceiro, MapaApostas, MovimentoExtração, MovimentoVendas Extração/Modalidade/Vendedor e VendasPorSorteio. Só o Descarrego foi corrigido. | `RelatorioPaginacaoHelper.php:11` e o `setTotalFunction` de cada List | Os componentes do legado somam a consulta inteira | `SUM` da consulta sem LIMIT, como no `DescarregoList` |
| 5 ✔ | **`GeralCaixaJbList` dá `column reference "area_id" is ambiguous`** quando há filtro de área, e sempre para o Gerente. | `GeralCaixaJbList.php:127,131` | `GeralCaixaJbService.java:57` (`p.area_id`) | Qualificar com `p.` (também `cancelado` e `data_hora`) |
| 6 | **`GeralFinanceiroList` ("Movimento Geral Caixa") usa outra fórmula.** Ele copia o Geral Caixa JB. O legado faz um UNION entre as vendas por data e os prêmios pagos pela data do pagamento e pelo pagador, separando "pagos" de "terceiros". A diferença é líquido − (pagos + terceiros). | `GeralFinanceiroList.php:192-212` | `GeralFinanceiroService.java:38-82` | Reescrever com `mov_jb_sorteio.pago_em` e `pago_usuario_id` |
| 7 ✔ | **"Área Comissão Modalidade" está no menu e não tem efeito.** Nenhuma trigger, view ou PHP lê `cfg_area_comissao_modalidade`, e o legado escondeu a tela. | `menu.xml:147` | `new-menu.component.html:185-191` (comentado) | Remover do menu e do `system_program` |
| 8 | **Não existe tela para `cfg_vendedor_mod_comissao`**, a única configuração de comissão que `func_trg_mv_jb_sorteio_comissao` lê. Na prática a comissão é sempre `cad_vendedor.comissao`. | — | `new-menu.component.html:193-200` | Criar a tela "Vendedor Comissão Modalidade" |
| 9 ✔ | **Palpite Cotado exige exatamente 4 dígitos.** Não dá para cotar centena, dezena ou grupo, que são pagos com prêmio cheio. | `PalpiteCotadoForm.php:61-63,103-106` | `papilte-cotado-update.component.html:22-23` | Validar pelo `int_jogo.tamanho_max` da modalidade |
| 10 ✔ | **O resultado de Quininha, Seninha e Lotinha aceita dezena repetida e fora da faixa.** Com `05,05,10,20,30`, uma cartela com 4 acertos ganha a quina, porque `@>` ignora duplicatas. O legado tem o mesmo defeito. | `QuininhaResultadoForm.php:90-103` (idem Sen/Lot) | Só a máscara | Recusar repetidas e exigir valores entre 01 e `qtd_dezenas_grade` |
| 11 | **Sorteio encerrado não pode ser corrigido por ninguém**, em nenhum jogo. Um resultado errado e encerrado deixa ganhadores errados, que só se corrigem por SQL. | `ResultadoForm.php:378,453`; `QuininhaResultadoForm.php:185,223` | `PERM_ALTERAR_SORTEIO_FECHADO` (`resultadojb.componet.ts:139-147`); tela "Avançado" de Qui/Sen/Lot | Ação de correção só para o Master, com log |

## MÉDIA: validação faltando ou dado inconsistente

### Resultado
- O servidor não exige os `premiacao_maxima` prêmios. Uma extração de 5 prêmios pode ser encerrada com 3 (`ResultadoForm.php:389-404,505`; legado `permitirBotaoSalvar` em `resultadojb.componet.ts:395-404`).
- O texto livre do resultado não é validado:
  - `12345` vira `2345` em silêncio;
  - `1234;5678` vira um único prêmio;
  - letras geram erro SQL cru.

  Evidência: `ResultadoForm.php:85-87,389`. Correção: `^\d{4}$` por item e quantidade igual a `premiacao_maxima`.
- `QuininhaResultadoForm::onSave` não chama `assertExtracaoQuininha`, enquanto Seninha chama em `:183`. Um POST forjado grava dezenas num sorteio de JB.

### Modalidade, extração e descarga
- O multiplicador é obrigatório também nos jogos com `informar_valores_modalidade='N'` (MI, MC, MCI, CI, MCD, CD). Como o campo fica readonly e vazio, essas modalidades não podem ser cadastradas (`ModalidadeForm.php:57,137-140,160`).
- `Modalidade::validarCartela` aceita uma quantidade maior ou igual à grade (sempre ganha) ou menor que as dezenas sorteadas (nunca ganha) (`Modalidade.php:48-64`).
- ExtracaoDescarga recusa limite 0. No legado, 0 desliga o descarrego daquela extração (`ExtracaoDescargaForm.php:100-104`; `DescarregojbService.java:53,85`).
- Falta o campo "Número do Último Sorteio" na criação da extração, então uma extração migrada recomeça a numeração em 1 (`ExtracaoForm.php`; legado `extracao-update.component.html:119-123`).
- (incerto) `limite_palpite` da extração está comentado e o parâmetro `limite_extracao` não tem efeito (`ExtracaoForm.php:58,118`).

### Configurações por área
- O REST `/modalidades/disponiveis` duplica a modalidade quando há uma cotação TODAS e outra específica, e não segue a precedência da trigger (`ModalidadeRestService.php:268-274`). Correção: `LATERAL ... ORDER BY extracao_id NULLS FIRST LIMIT 1`.
- Área Limite e Área Comissão checam duplicidade só no insert, e não há índice único (`AreaLimiteForm.php:81`, `AreaComissaoModalidadeForm.php:83`).
- O combo de Área Cotação oferece modalidades em que a trigger ignora a cotação: Qui, Sen, Lot, Bilhetinho e modalidades sem multiplicador (`AreaCotacaoForm.php:53-56`).

### Cadastros
- Gerente inativo continua dono das áreas. Um vendedor novo herda esse gerente e a única área dele não pode ser transferida (`Gerente.php:57-71,84-86,129-137`; legado filtra `ativo='S'` em `ColetorService.java:89-91`).
- Excluir gerente sempre dá erro de FK cru e não remove o usuário (`GerenteList.php:140-145`; legado `ColetorService.java:77-81`).
- Trocar o login do vendedor não checa duplicidade, e `system_users.login` não tem índice único (`VendedorForm.php:294-301`).
- `VendedorList::onDelete` está sem botão, mas continua público e o Gerente alcança pela URL (`VendedorList.php:218,405`; `EscopoAcesso.php:52`).
- O usuário administrativo não tem restrição por área (já registrado em `tech-debt.md`).

### Relatórios
- Falta o filtro de tipo (`filtro_banca`) em ConsultaVendas e GeralCaixaJb.
- GeralCaixaJb não tem linha de total.
- Vendas por Modalidade não tem filtro de vendedor nem ordenação.
- Vendas por Sorteio exclui cancelados e o legado inclui. O zooloo está certo do ponto de vista do negócio, mas a divergência não está documentada.

## BAIXA

- Não há log de auditoria de lançar, limpar e encerrar resultado, em nenhum jogo.
- As telas de Qui/Sen/Lot abrem mesmo com `ativo_*` desligado.
- O botão Excluir da extração chama um `onDelete` vazio.
- O rótulo de `'U'` em `exibe_premiacao` é "Último"; no legado é "NSU".
- Salvar vendedor executa `clearParts()` e remove os outros grupos do usuário.
- Ativar/desativar gerente e vendedor inverte `user->active` em vez de copiar o estado, e quebra se `usuario_id` for nulo.
- Login não é convertido para minúsculas e a senha não tem o limite de 3 a 16 caracteres.
- A cascata Sena/Quina não foi portada (o campo não tem efeito).
- Lotinha: o prêmio fica congelado na venda, enquanto o legado usa a cotação vigente na apuração. O valor é o mesmo se a cotação não mudar, mas o desvio não está documentado.
- `func_trg_mv_sorteio_lotinha` e `func_trg_mv_sorteio_qui_sen` não têm migration versionada; só existem no banco.
- Os combos de modalidade (ExtracaoDescarga, AreaLimite, PalpiteCotado) e a ordenação de modalidades não filtram `filtro_banca` do JB.
- A extração não limita `descricao_mobile` a 6 caracteres e não avisa quando "ativo sem dias" faz a trigger inativá-la.

## Iguais ao legado, mas suspeitos (confirmar com o negócio)

- **Cotação:** com `nulls first`, a cotação TODAS vence a cotação da extração específica.
- **Comissão:** a configuração por vendedor só vale se não houver nenhuma configuração por área.
- **`int_jogo` 40:** é Milhar no `jb` e GINST no zooloo. A migration `2026-12-05_jogos_instantaneos.sql` aborta se o banco de produção vier de dados do legado.
- **`int_calculo_sorteio`:** só tem o calc 1 nos dois bancos. Os gaps de calc 2 a 6 só importam se produção usar esses cálculos.

## Correções para `comparativo-allsystem-zooloo.md`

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

1. Correções rápidas: itens 2, 3, 5 e 7, mais o assert da Quininha.
2. Resultado: hora com data, quantidade exata de prêmios, validação do texto livre, dezenas repetidas e correção de sorteio encerrado pelo Master.
3. Relatórios: total da consulta inteira num helper comum e reescrita do GeralFinanceiro.
4. Comissão e cotação: tela "Vendedor Comissão Modalidade" e Palpite Cotado pelo tamanho do jogo.
5. Atualizar `comparativo-allsystem-zooloo.md` e `tech-debt.md` com os pontos acima.
