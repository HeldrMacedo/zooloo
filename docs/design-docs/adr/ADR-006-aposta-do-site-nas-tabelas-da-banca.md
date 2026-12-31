# ADR-006: aposta do site nas tabelas da banca

- **Status:** aceita
- **Data:** 2026-12-30
- **Responsável:** dono do produto (aprovação do plano)
- **Plano:** plano 11 do `site-zooloo` (`2026-12-30-11-tabelas-da-banca.md`)

## Contexto

O site gravava as apostas de Jogo do Bicho, Quininha, Seninha e Lotinha em cópias de `mov_jb` e das triggers, no schema `site`.
Eram duas versões da mesma regra: a banca não via essas apostas no descarrego nem nos relatórios, e apagava o sorteio só com aposta do site.

## Decisão

- A aposta do site é um bilhete em `public.mov_jb`, da área, do gerente, do vendedor e do terminal SITE. Comissão 0, pela linha da área SITE em
  `cfg_vendedor_mod_comissao`. As triggers da banca apuram. Só os jogos gráficos ficarão no schema `site`.
- `meio_pagamento = 'SALDO'` identifica o bilhete do site em qualquer consulta. É gravado na venda e não muda, ao contrário do
  parâmetro com o vendedor. Não está em `MeioPagamento::NOMES`: o app não o oferece.
- `site.aposta_usuario` diz de quem é o bilhete. `nome_cliente` fica vazio, para não guardar o nome depois da exclusão da conta.
- O prêmio é crédito na carteira (`SiteApuracao`), que marca o item como pago sem usuário pagador. O painel não paga bilhete do site, e
  prêmio do site creditado não impede corrigir o resultado: o site lança a diferença.
- Só o site cancela o bilhete do site, porque só ele devolve o valor ao saldo. O vendedor SITE não tem usuário, e o painel não o edita.
- `site.sorteio_apurado` guarda com quais números cada sorteio foi creditado. É o que separa "encerrado" de "creditado".
- O papel `zooloo_site` insere nas três tabelas do bilhete e altera poucas colunas. Segurança por linha (RLS): só bilhete do vendedor SITE
  com `SALDO`, e só liga pessoa ou prêmio a esses bilhetes. A banca, que conecta com outro papel, passa pela política `banca` e não muda.

## Consequências

- Uma regra só: mudança em trigger, cotação ou modalidade vale para o app e para o site.
- Vendas do site aparecem no painel, no descarrego e nos relatórios, na área SITE. O dinheiro delas fica na coluna "Pix e saldo" e não
  entra em caixa nem em coleta.
- Para fechar os jogos do site, desativar o vendedor SITE. Trocar `aposta_vendedor` esconderia do site os bilhetes já feitos.
- Papel novo no banco que precise ler `mov_jb` não pode ser membro de `zooloo_site`.

## Alternativas consideradas

- **Manter a cópia com teste de paridade:** duas estruturas para a mesma regra, e a banca sem ver a venda.
- **Coluna nova em `mov_jb` com o usuário do site:** mistura pessoa do site com a tabela que todo relatório lê.
