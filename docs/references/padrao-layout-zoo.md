# Padrão de layout de telas — Tema `zoo` (Adianti 8.1)

Guia visual do tema **`zoo`** ([app/templates/zoo/](../../app/templates/zoo/)) para o painel web do Zooloo. Define tokens `--zoo-*`, tipografia, espaçamentos, cards, campos, botões, tabelas, estados vazios, modais e classes utilitárias `.zoo-*` sobre Bootstrap 5 e Adianti Framework 8.1.

O tema trabalha em modelo **híbrido**:
1. Componentes padrão do Adianti (`BootstrapFormBuilder`, `TPanelGroup`, `BootstrapDatagridWrapper`, `TDataGrid`, `TPageNavigation`, `TWindow`, `Select2`, `SweetAlert2`) recebem o visual automaticamente via `css/zoo-adianti.css`.
2. Telas novas ou refatoradas podem usar diretamente as classes utilitárias `.zoo-*` (`css/zoo-layout.css`) e variáveis `--zoo-*` (`css/zoo-tokens.css`).

---

## 1. Princípios

- **Página clara, conteúdo em cards brancos.** Fundo `--zoo-canvas` (`#f4f6fb`); cada bloco lógico é um card com borda fina e sombra suave.
- **Hierarquia pelo peso da fonte, não pelo tamanho.** Título em `700`, rótulo em `600`, corpo em `400`.
- **Um azul só para ação.** `--zoo-brand-600` (`#0066ff`) aparece no botão principal, foco dos campos, ícones de seção e totais em destaque. O restante usa escala `slate`.
- **Cantos arredondados generosos.** `12px` em campos e botões, `16px` em cards e modais, `8px` em ícones de seção e botões de tabela.
- **Cada seção se explica.** Título curto + frase de apoio.

---

## 2. Cores (`--zoo-*`)

Declaradas em [zoo-tokens.css](../../app/templates/zoo/css/zoo-tokens.css). Use sempre a variável CSS, evitando hex solto.

### Marca (azul)

| Variável | Hex | Uso |
|---|---|---|
| `--zoo-brand-50` | `#eff6ff` | Fundo do ícone de seção, hover de botão outline, item ativo sutil |
| `--zoo-brand-100` | `#dbeafe` | Borda do ícone de título, seleção de texto |
| `--zoo-brand-500` | `#3b82f6` | Destaque secundário / borda de foco |
| `--zoo-brand-600` | `#0066ff` | **Cor primária**: botão principal, foco, ícones, totais, menu ativo |
| `--zoo-brand-700` | `#0052cc` | Hover do botão principal, texto sobre `brand-50` |

### Neutros (slate)

| Variável | Hex | Uso |
|---|---|---|
| `--zoo-canvas` | `#f4f6fb` | Fundo do `body` / `.main` |
| `--zoo-surface` | `#ffffff` | Cards, modais, campos, navbar, sidebar clara |
| `--zoo-slate-50` | `#f8fafc` | Cabeçalho de tabela, barra de totais, hover de linha, campo em modal |
| `--zoo-slate-100` | `#f1f5f9` | Bordas de card, divisórias, campo desabilitado |
| `--zoo-slate-200` | `#e2e8f0` | Borda de campo e de botão secundário |
| `--zoo-slate-300` | `#cbd5e1` | Placeholder, ícone de estado vazio, borda de checkbox |
| `--zoo-slate-400` | `#94a3b8` | Texto de apoio, ícones inativos, rótulos em maiúsculas |
| `--zoo-slate-500` | `#64748b` | Subtítulo da página, cabeçalho de tabela |
| `--zoo-slate-600` | `#475569` | Rótulo de campo, texto de botão secundário, corpo de tabela |
| `--zoo-slate-700` | `#334155` | Valor digitado no campo |
| `--zoo-slate-800` | `#1e293b` | Títulos, texto padrão do corpo |
| `--zoo-slate-900` | `#0f172a` | Valores de destaque na tabela, sidebar escura |

### Semânticas

| Variável | Hex | Uso |
|---|---|---|
| `--zoo-danger` / `-strong` / `-soft` | `#f43f5e` / `#e11d48` / `#fff1f2` | Obrigatório, erro, exclusão |
| `--zoo-success` / `-strong` / `-soft` | `#10b981` / `#047857` / `#ecfdf5` | Sucesso, ativo, concluído |
| `--zoo-warning` / `-strong` / `-soft` | `#f59e0b` / `#b45309` / `#fffbeb` | Alerta, pendente |

---

## 3. Tipografia, Espaçamento, Raios e Sombras

- **Fonte:** `Inter` (`400, 500, 600, 700`), fallback `"Segoe UI", Arial, sans-serif`, `-webkit-font-smoothing: antialiased`.
- **Raios:** `--zoo-radius-sm` (`8px`), `--zoo-radius` (`12px`), `--zoo-radius-lg` (`16px`), `--zoo-radius-pill` (`9999px`).
- **Sombras:** `--zoo-shadow-card`, `--zoo-shadow-soft`, `--zoo-shadow-primary`, `--zoo-shadow-modal`, `--zoo-focus-ring`.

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
| `zoo-scroll-area`, `zoo-timeline`, `zoo-timeline-item`, `zoo-timeline-meta`, `zoo-timeline-title`, `zoo-timeline-body`, `zoo-note` | Histórico / linha do tempo |
| `zoo-choice-grid`, `zoo-choice-group`, `zoo-choice-title`, `zoo-choice-list`, `zoo-choice`, `zoo-choice-other`, `zoo-check-list`, `zoo-check-inline` | Grupos de opções |
| `zoo-photo`, `zoo-photo-frame`, `zoo-photo-actions` | Foto de cadastro |
| `zoo-tabs`, `zoo-subtabs`, `zoo-segmented`, `zoo-segment` | Abas e controle segmentado |
| `zoo-dialog`, `zoo-dialog-header`, `zoo-dialog-body`, `zoo-dialog-footer` | Modais |

---

## 5. Integração no Adianti 8.1

- Tema selecionado em [application.php](../../app/config/application.php) (`'theme' => 'zoo'`).
- Menu gerado em [AdiantiMenuBuilder.php](../../app/lib/menu/AdiantiMenuBuilder.php) (`case 'zoo':`).
- Suporte opcional aos switches de modo claro/escuro mantido via `Template.toggleGlobalTheme()` e `Template.toggleMenuTheme()`.
