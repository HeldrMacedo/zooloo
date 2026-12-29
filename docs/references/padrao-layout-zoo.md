# Padrão de layout de telas — Tema `zoo` (Adianti 8.1)

Guia visual do tema **`zoo`** ([app/templates/zoo/](../../app/templates/zoo/)) para o painel web do Zooloo. Define tokens `--zoo-*`, tipografia, espaçamentos, cards, campos, botões, tabelas, estados vazios, modais e classes utilitárias `.zoo-*` sobre Bootstrap 5 e Adianti Framework 8.1.

O tema trabalha em modelo **híbrido**:
1. Componentes padrão do Adianti (`BootstrapFormBuilder`, `TPanelGroup`, `BootstrapDatagridWrapper`, `TDataGrid`, `TPageNavigation`, `TWindow`, `Select2`, `SweetAlert2`) recebem o visual automaticamente via `css/zoo-adianti.css`.
2. Telas novas ou refatoradas podem usar diretamente as classes utilitárias `.zoo-*` (`css/zoo-layout.css`) e variáveis `--zoo-*` (`css/zoo-tokens.css`).

---

## 1. Princípios

Os valores (cores, fontes, medidas) moram em dois lugares e não são repetidos aqui: a especificação da
[identidade visual](../design-docs/2026-12-28-identidade-visual.md) diz o que cada um é, e
[zoo-tokens.css](../../app/templates/zoo/css/zoo-tokens.css) declara as variáveis.

- **Fundo creme, conteúdo em cards sem sombra.** A página usa `--zoo-canvas`; cada bloco é um card em `--zoo-surface` com borda fina.
  Só janela e painel lateral têm sombra.
- **Azul-marinho para a ação principal.** `--zoo-brand-600` com texto em `--zoo-on-brand`, um botão cheio por bloco. Os outros são de contorno.
- **Laranja é destaque, não ação.** `--zoo-destaque` marca um valor por tela (saldo, maior dia do gráfico), com texto em `--zoo-on-destaque`.
- **O menu é escuro nos dois modos.** Usa `--zoo-menu`, não os tons da página.
- **Texto com pelo menos 14 px e contraste de 4,5:1**, no claro e no escuro.

---

## 2. Cores

- Use sempre a variável. Cor escrita à mão em `css/zoo-layout.css` ou `css/zoo-adianti.css` reprova `tests/zoo-theme.test.php`.
- Em PHP não use `style` com cor, fundo ou tamanho de letra, nem o segundo parâmetro de cor do `TLabel`: não acompanham o modo escuro.
  Use as classes que o tema já pinta.

| Preciso de | Use |
|---|---|
| Asterisco de campo obrigatório | `<span class="text-danger">*</span>` no texto do `TLabel` |
| Ícone colorido | `fas:nome blue`, `green`, `red` ou `orange` |
| Selo de situação | `badge bg-success`, `bg-danger`, `bg-warning` ou `bg-info` |
| Texto de apoio | `<small class="text-muted">` |
| Quadro com texto ou números | `zoo-note`; para palpites, `zoo-note zoo-palpites` |

- Texto sobre fundo de destaque usa o par próprio: `--zoo-on-brand`, `--zoo-on-destaque`, `--zoo-on-danger`. Branco fixo some no escuro.
- PDF e impressão não usam o tema: os estilos deles ficam em `app/resources/styles-print*` e no HTML de cada relatório.

---

## 3. Fontes, raios e sombras

- **Fontes:** `--zoo-font` (Onest) no texto e `--zoo-font-titulo` (Lexend) em título e número de destaque. Os arquivos ficam em
  `app/templates/zoo/fonts/`; nada vem de servidor externo.
- **Raios:** `--zoo-radius-sm` em campos, `--zoo-radius` em quadros e alertas, `--zoo-radius-lg` em cards e janelas, `--zoo-radius-pill`
  em botões e selos.
- **Sombras:** `--zoo-shadow-modal` em janelas; o foco usa `--zoo-focus-ring`.
- **Valor em dinheiro** em listagem: coluna alinhada à direita. No celular e a partir de 1600 px o tema impede a quebra entre o "R$" e o número.

---

## 4. Classes `.zoo-*` disponíveis

| Classe | Onde vai |
|---|---|
| `zoo-page` > `zoo-page-content` | Raiz da tela e contêiner principal |
| `zoo-page-header`, `zoo-page-title`, `zoo-page-icon`, `zoo-actions` | Cabeçalho da página |
| `zoo-page-footer` | Rodapé de ações da página |
| `zoo-card`, `zoo-subcard`, `zoo-section-header`, `zoo-section-title`, `zoo-section-icon` | Cards e cabeçalhos de seção |
| `zoo-subsection-title` | Subtítulo em maiúsculas dentro do card |
| `zoo-form-grid`, `zoo-form-grid-3`, `zoo-form-grid-4`, `zoo-col-full`, `zoo-col-2`, `zoo-stack` | Grids de formulário e espaçamento vertical |
| `zoo-aside-layout`, `zoo-aside-end`, `zoo-aside`, `zoo-aside-sticky`, `zoo-photo-layout` | Coluna lateral e layout de foto |
| `zoo-filter-grid`, `zoo-filter-actions` | Barra de filtros de listagem |
| `zoo-field`, `zoo-required`, `zoo-field-help`, `zoo-field-value`, `zoo-label-row`, `zoo-field-error` | Estrutura e validação de campo |
| `zoo-input-group`, `zoo-input-addon`, `zoo-field-row`, `zoo-field-aside`, `zoo-input`, `zoo-search`, `zoo-input-file` | Inputs e grupos de entrada |
| `zoo-btn` + `zoo-btn-primary`/`-secondary`/`-outline`/`-danger`, `zoo-btn-field`, `zoo-btn-square` | Botões de ação |
| `zoo-btn-icon` + `zoo-btn-icon-danger`/`-primary`/`-warning`, `zoo-btn-close`, `zoo-btn-link` | Botões de ícone e links |
| `zoo-table`, `zoo-table-wrapper`, `zoo-cell-main`, `zoo-cell-muted`, `zoo-cell-hint`, `zoo-cell-strong`, `zoo-row-link` | Tabelas e células |
| `zoo-total-bar`, `zoo-total-label`, `zoo-total-value` | Barra de totais abaixo da tabela |
| `zoo-empty`, `zoo-empty-icon`, `zoo-empty-title`, `zoo-empty-help`, `zoo-empty-action` | Estado vazio |
| `zoo-card-table`, `zoo-card-grid` | Grade de cartões responsiva |
| `zoo-badge` + `-primary`/`-success`/`-warning`/`-danger`, `zoo-dot` + `-primary`/`-success`/`-warning`/`-danger` | Selos de status e pontos indicadores |
| `zoo-filter-badges`, `zoo-filter-badge` + `-primary`/`-success`/`-warning`/`-danger`, `.ativo` | Contadores clicáveis de filtro |
| `zoo-alert` + `zoo-alert-warning`/`-danger`, `zoo-alert-title` | Alertas de estado |
| `zoo-inline-form`, `zoo-inline-form-actions` | Formulário embutido em card |
| `zoo-scroll-area`, `zoo-timeline`, `zoo-timeline-item`, `zoo-timeline-meta`, `zoo-timeline-title`, `zoo-timeline-body`, `zoo-note`, `zoo-palpites` | Histórico, linha do tempo e quadro de texto |
| `zoo-choice-grid`, `zoo-choice-group`, `zoo-choice-title`, `zoo-choice-list`, `zoo-choice`, `zoo-choice-other`, `zoo-check-list`, `zoo-check-inline` | Grupos de opções |
| `zoo-photo`, `zoo-photo-frame`, `zoo-photo-actions` | Foto de cadastro |
| `zoo-tabs`, `zoo-subtabs`, `zoo-segmented`, `zoo-segment` | Abas e controle segmentado |
| `zoo-dialog`, `zoo-dialog-header`, `zoo-dialog-body`, `zoo-dialog-footer` | Modais |

---

## 5. Integração no Adianti 8.1

- Tema selecionado em [application.php](../../app/config/application.php) (`'theme' => 'zoo'`).
- Menu gerado em [AdiantiMenuBuilder.php](../../app/lib/menu/AdiantiMenuBuilder.php) (`case 'zoo':`).
- Modo claro ou escuro: botão da barra superior, `Template.toggleGlobalTheme()`. A escolha fica no navegador.
