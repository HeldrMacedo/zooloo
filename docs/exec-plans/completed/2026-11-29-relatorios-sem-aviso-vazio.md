---
created: 2026-11-29
status: concluido
branch: fix/relatorios-sem-aviso-vazio
---
# Remover aviso modal de resultado vazio nos relatórios

## Objetivo
Ao abrir os relatórios (ou consultar sem registros), não exibir janela `TMessage('info', 'Não existe resultado ...')` nem `'Selecione uma extração!'` no carregamento inicial do `DescarregoList`; manter apenas a indicação `"Nenhum registro encontrado"` na paginação/tabela.

## Critérios de aceite
- [x] Nenhum relatório exibe `Não existe resultado para esta data/período/consulta!` ao entrar ou ao retornar 0 registros.
- [x] `DescarregoList` não exibe `Selecione uma extração!` ao abrir a tela inicialmente sem filtro salvo, mantendo a validação ao clicar em Buscar sem extração selecionada.
- [x] Todos os relatórios exibem `"Nenhum registro encontrado"` na paginação/tabela quando vazios.
- [x] Testes de integração cobrem abertura inicial e consulta vazia.
- [x] `composer check` e `composer test:integration` verdes.

## Passos
1. Criar branch `fix/relatorios-sem-aviso-vazio` a partir de `main`.
2. Remover os alertas `TMessage('info', 'Não existe resultado ...')` nos controladores de relatório e ajustar carregamento inicial de `DescarregoList`.
3. Adicionar testes de integração em `tests/integration/relatorios-paginacao-total.test.php`.
4. Rodar `composer check` e `composer test:integration` e mover este plano para `completed/`.

## Log de progresso
- Branch `fix/relatorios-sem-aviso-vazio` criada a partir de `main`.
- Removido `TMessage('info', 'Não existe resultado ...')` de 11 controladores (`ApuracaoList`, `BilheteList`, `DescarregoList`, `MovimentoExtracaoList`, `GeralFinanceiroList`, `GeralComissaoList`, `MovimentoVendasModalidadeList`, `MovimentoVendasExtracaoList`, `MovimentoVendasVendedorList`, `MapaApostasList`, `GeralCaixaJbList`).
- Ajustado `DescarregoList` para não disparar `'Selecione uma extração!'` no carregamento inicial sem filtro salvo, mantendo o aviso apenas ao acionar `onSearch` sem extração.
- Adicionado teste de integração cobrindo abertura inicial e busca vazia em todas as 11 telas.
