# Identidade visual Zooloo (painel e app)

Data: 2026-12-28 · Status: aprovado pelo dono do produto (2026-12-28), implementado (2026-12-29) · Repos: `zooloo` e `app-zooloo`

Fonte única das cores, fontes, medidas e decisões. Os planos só dizem onde e em que ordem aplicar:

- Painel: [2026-12-28-identidade-visual.md](../exec-plans/completed/2026-12-28-identidade-visual.md)
- App: `../app-zooloo/docs/exec-plans/completed/2026-12-28-identidade-visual.md`

Pranchas: <https://claude.ai/artifact/XkRhCyw3hCwaDthMb3ijN9> (artefato privado, versão `1798503306-6009`). São 16 arquivos
`project/*.dc.html`; a primeira tarefa do plano do painel os copia para `docs/references/identidade-visual/`. Onde a prancha e as
[decisões](#decisões-do-dono-do-produto) divergem, valem as decisões. Substitui a paleta e a fonte do
[tema zoo de 2026-11-28](2026-11-28-tema-zoo-design.md); a estrutura daquele tema continua.

## Cores

| Papel | Claro | Escuro | Token no painel | Token no app |
|---|---|---|---|---|
| Fundo da tela | `#F5F1EB` | `#0B1D2C` | `--zoo-canvas` | `fundo` |
| Card, campo, barra de abas | `#FAF7F2` | `#132B3E` | `--zoo-surface` | `superficie` |
| Fundo de apoio (ícone, cabeçalho de tabela) | `#EFEAE1` | `#18344B` | `--zoo-slate-100` | `superficieApoio` |
| Borda de card, divisória | `#E6DFD3` | `#1E3D56` | `--zoo-slate-200` | `borda` |
| Borda de campo | `#3C849C` | `#3C849C` | `--zoo-borda-campo` | `bordaCampo` |
| Texto | `#16324A` | `#F1F5F9` | `--zoo-slate-800` | `texto` |
| Texto de apoio, placeholder | `#5A6874` | `#94A3B8` | `--zoo-slate-500` | `textoApoio` |
| Botão principal, item escolhido | `#16324A` | `#C7D8E2` | `--zoo-brand-600` | `botao` |
| Texto do botão principal | `#FFFFFF` | `#0E2231` | `--zoo-on-brand` | `botaoTexto` |
| Bloco de marca (card JB, topo do login) | `#16324A` | card `#18344B`, topo `#132B3E` | — | `marca`, `marcaTopo` |
| Casa sobre bloco de marca | `#2A506F` | `#2A506F` | — | `casa` |
| Destaque (uma coisa por bloco) | `#E59934` | `#E59934` | `--zoo-destaque` | `destaque` |
| Texto sobre destaque | `#0E2231` | `#0E2231` | `--zoo-on-destaque` | `destaqueTexto` |
| Link | `#2D6E85` | `#C7D8E2` | `--bs-link-color` | `link` |
| Aba ativa do app: fundo / texto | `#C7D8E2` / `#16324A` | `#18344B` / `#C7D8E2` | — | `abaAtiva` / `abaAtivaTexto` |
| Sucesso: texto / fundo | `#18744C` / `#DFE7DE` | `#80ED99` / `#22464B` | `--zoo-success-strong` / `-soft` | `sucesso` / `sucessoFundo` |
| Alerta: texto / fundo | `#0E2231` / `#E59934` | `#0E2231` / `#E59934` | `--zoo-warning-strong` / `-soft` | `alerta` / `alertaFundo` |
| Erro: texto / fundo | `#AD4621` / `#F2E5DD` | `#EA8461` / `#283442` | `--zoo-danger-strong` / `-soft` | `erro` / `erroFundo` |
| Texto sobre botão de perigo | `#FFFFFF` | `#0E2231` | `--zoo-on-danger` | `erroTexto` |
| Barra de gráfico | `#78A5B0` | `#3C849C` | `--zoo-grafico` | — |
| Menu lateral: fundo | `#16324A` | `#0E2231` | `--zoo-menu` | — |
| Menu lateral: item ativo (fundo / texto) | `#FAF7F2` / `#16324A` | `#C7D8E2` / `#0E2231` | `--zoo-menu-ativo` / `-texto` | — |

- `#94A3B8` nunca é texto no claro (contraste insuficiente): ali o apoio é `#5A6874`.
- `#BC4E26` (Terracotta) só como texto laranja sobre `#FAF7F2`; sobre `#F5F1EB` dá 4,39:1 e reprova em texto comum.
- Texto comum tem contraste mínimo de 4,5:1; borda de campo, 3:1.
- As cores da carta de revelação (floresta, moldura) e do cupom não mudam com o tema.

## Tipografia

| Uso | Fonte e peso | Tamanho / linha |
|---|---|---|
| Destaque (número sorteado) | Lexend 600 | 40 / 44 |
| Título de tela | Lexend 600 | 28 / 34 |
| Título de seção | Lexend 600 | 20 / 26 |
| Valor em dinheiro | Onest 600, algarismos tabulares | 24 / 30 |
| Texto | Onest 400 | 16 / 24 |
| Rótulo e botão | Onest 600 | 15 / 20 |
| Apoio | Onest 400 | 14 / 20 |

Mínimo de 14 px no painel e no app. Exceções: o cupom (fonte monoespaçada própria), as cartas pequenas da revelação e os
estilos de impressão/PDF. As fontes vão embutidas (licença OFL), sem chamada ao Google Fonts.

## Formas

- Card: raio 20 px no painel; 24 px no app (28 px no card JB e no bloco do terminal). Borda de 1 px no painel, sem sombra.
- Campo: 44 px de altura e raio 10 px no painel; 54 px e raio 14 px no app e nos dois logins. Borda de 1,5 px.
- Botão: pílula. 44 px no painel, 54 px no app e nos logins. Secundário: contorno de 2 px na cor `texto`.
- Item de menu lateral: pílula de 46 px. Menu com 236 px de largura.
- Toque mínimo no app: 44 px.

## Marca

- Logotipo: o Z com quatro furos já é a primeira letra; não repetir o símbolo ao lado. O último "o" e o furo de baixo, à direita,
  são laranja. Mínimo de 96 px de largura. Sem sombra, contorno ou bicho encostado.
- Símbolo com furos a partir de 32 px; em 16 e 24 px, o Z cheio.
- Ícone do app: símbolo a 44% da arte sobre `#16324A`; ícone temático do Android em uma cor.
- Vinte ícones próprios (prancha `Tipografia`): início, bilhetes, ajustes, menu, bicho, cartela, instantânea, caixa, cadastros,
  relatórios, ler QR, imprimir, compartilhar, repetir, voltar, sair, fechar, sucesso, alerta e erro. Os outros ícones continuam
  nas bibliotecas atuais, em peso cheio.
- Bicho só em jogo (revelação e resultados do app). Nunca em gestão, alerta, erro, ícone ou logotipo.

## Decisões do dono do produto

| # | Decisão |
|---|---|
| Q1 | Todas as telas do app entram. As desenhadas seguem a prancha; as demais recebem o mesmo sistema, sem mudar o fluxo |
| Q2, Q14 | App em claro e escuro. Escolha em Ajustes: Automático (padrão, segue o aparelho), Claro ou Escuro |
| Q3 | A Visão geral mantém todos os filtros, o indicador do gráfico, os valores por dia e o histórico; a primeira dobra segue a prancha |
| Q4 | Barra superior fina, sem borda: busca, notificações, modo escuro e usuário. Mensagens, documentos, contatos, wiki, notícias e suporte vão para o menu Administração, com a permissão de hoje (Master) |
| Q5 | Login do painel sem idioma, fixo em português |
| Q6, Q13 | Card principal da Home: "JB Zooloo", o Z da logo (branco, furo laranja, sem círculo atrás) no lugar do bicho e a data do aparelho em quatro casas, `DDMM` (28/12 vira 2 8 1 2), sem espaço entre dia e mês e com a última casa em laranja. Atualiza ao abrir a tela. É decorativa: venda e sorteio seguem a data do servidor |
| Q7 | Grade de bichos para escolher palpite fica fora (dívida A80 do app) |
| Q8 | Revelação: só o visual da carta e dos botões. Tempos, sons e modo leve ficam iguais |
| Q9 | Impressão térmica não muda. Só a tela em volta do cupom |
| Q10 | Nome exibido "Zooloo" no app e no painel. O pacote `com.anonymous.appzooloo` não muda |
| Q11 | Entra antes da rodada R3 da homologação de campo |
| Q12 | "JB Zooloo" em todo o app, trocado na origem (`ModalidadeRestService`). Apps já instalados também passam a mostrar. O painel continua com "Jogo do Bicho" |
| Q15, Q18 | Rodapé do painel só para Master e Administrador. O Administrador vê só o nome da unidade; Trace, DB, PHP, Framework e Sistema ficam para todo Master |
| Q16 | Uma branch por repo, um commit por fase, publicação só no fim e com ok do dono |
| Q17 | O dono aprova o visual ao fim das fases 1 e 4, antes de espalhar para o resto |

Menu lateral do painel sempre escuro, sem chave própria. O painel abre no claro.

## Fora do escopo

Regra de negócio, banco, payload REST (muda só o texto do nome do jogo), tema `adminbs5`, `lib/` do framework, estilos de
impressão/PDF, logotipo na térmica e grade de bichos no palpite.
