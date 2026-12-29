# Tema `zoo` para Adianti Framework 8.1

Data: 2026-11-28 · Status: aprovado (2026-11-28) · Repo: `zooloo`

> Paleta e fonte substituídas pela [identidade visual de 2026-12-28](2026-12-28-identidade-visual.md), a aplicar pelo plano ativo.

## Intenção

Criar um novo tema Adianti 8.1 chamado `zoo` em `app/templates/zoo/` inspirado na identidade visual e nos padrões de layout definidos em `PADROES_LAYOUT_TELAS.md` e `_eco-layout.scss` (do projeto `eco_gestao_novo-main`), substituindo todos os prefixos `eco` por `zoo` (`--zoo-*`, `.zoo-*`).

O tema deve adotar uma abordagem **híbrida** e **light-first**:
1. **Reestilizar automaticamente** o shell global (sidebar, navbar, footer, login) e os componentes padrão do Adianti / Bootstrap 5 (`BootstrapFormBuilder`, `TPanelGroup`, `BootstrapDatagridWrapper`, `TDataGrid`, `TPageNavigation`, `TWindow`, `Select2`, `SweetAlert2`, abas) para que todas as telas atuais do Zooloo herdem o novo visual sem alteração de código PHP.
2. **Disponibilizar o sistema de classes `.zoo-*` e tokens `--zoo-*`** completo, adaptado dos seletores PrimeNG originais para HTML/Bootstrap 5/Adianti, permitindo construir telas novas ou refatoradas seguindo exatamente a anatomia do padrão.
3. **Preservar compatibilidade opcional com o modo escuro do Adianti**, usando o visual claro (`#f4f6fb` / `#ffffff` / `#0066ff`) como padrão inicial (`data-bs-theme="light"`, `data-menu-theme="light"`), sem quebrar os switches de tema quando habilitados.

## Não-objetivos

- Não refatorar os controllers existentes em `app/control/` para usar `.zoo-*` nesta entrega (o ganho imediato nas telas atuais vem dos overrides globais de Bootstrap 5 / Adianti).
- Não remover nem alterar `app/templates/adminbs5/` (mantido intacto como fallback).
- Não introduzir pipeline Node/Sass no projeto PHP; o tema será entregue em CSS nativo puro.

## Arquitetura do Tema (`app/templates/zoo/`)

### Estrutura de arquivos

- `app/templates/zoo/layout.html` — shell principal autenticado (sidebar, navbar, `<main>`, footer, offcanvas trace)
- `app/templates/zoo/layout-basic.html` — layout simplificado autenticado
- `app/templates/zoo/public.html` — layout público
- `app/templates/zoo/login.html` — tela de login centralizada sobre `--zoo-canvas`
- `app/templates/zoo/iframe.html` — wrapper para conteúdo em iframe
- `app/templates/zoo/libraries.html` — bibliotecas base Adianti/Bootstrap 5/jQuery (espelho compatível de `adminbs5/libraries.html`)
- `app/templates/zoo/js/theme.js` — controle do sidebar, switches de tema claro/escuro (com default `light`), dropdowns e SweetAlert2 estilizado
- `app/templates/zoo/css/zoo-tokens.css` — fonte Inter, tokens `:root` (`--zoo-*`), mapeamento para variáveis Bootstrap 5 (`--bs-*`, `--ad-*`) e ajustes `[data-bs-theme=dark]`
- `app/templates/zoo/css/zoo-adianti.css` — overrides para shell e componentes nativos do Adianti/Bootstrap 5 (cards, formulários, select2, botões, datagrids, paginação, janelas `.ui-dialog`, modais, abas, SweetAlert2)
- `app/templates/zoo/css/zoo-layout.css` — port completo do sistema `.zoo-*` (cards, seções, grids, campos, botões, tabelas, barra de totais, estado vazio, badges, dots, filter-badges, alertas, formulário embutido, timeline, opções, foto, abas, segmented, modais)
- `app/templates/zoo/theme.css` — base estrutural compatível com Adianti 8.1 (herança limpa de `adminbs5/theme.css` com imports/camadas organizadas para `zoo-tokens.css`, `zoo-adianti.css` e `zoo-layout.css`)
- `app/templates/zoo/custom.css` — arquivo vazio reservado para customizações pontuais locais (carregado nos templates HTML após `theme.css`)

### Tokens e Cores (`zoo-tokens.css`)

Prefixo obrigatório `--zoo-` em todos os tokens:

- **Marca (azul):**
  - `--zoo-brand-50: #eff6ff`
  - `--zoo-brand-100: #dbeafe`
  - `--zoo-brand-500: #3b82f6`
  - `--zoo-brand-600: #0066ff`
  - `--zoo-brand-700: #0052cc`
- **Neutros (slate):**
  - `--zoo-canvas: #f4f6fb`
  - `--zoo-surface: #ffffff`
  - `--zoo-slate-50: #f8fafc`
  - `--zoo-slate-100: #f1f5f9`
  - `--zoo-slate-200: #e2e8f0`
  - `--zoo-slate-300: #cbd5e1`
  - `--zoo-slate-400: #94a3b8`
  - `--zoo-slate-500: #64748b`
  - `--zoo-slate-600: #475569`
  - `--zoo-slate-700: #334155`
  - `--zoo-slate-800: #1e293b`
  - `--zoo-slate-900: #0f172a`
- **Semânticas:**
  - `--zoo-danger: #f43f5e`, `--zoo-danger-strong: #e11d48`, `--zoo-danger-soft: #fff1f2`
  - `--zoo-success: #10b981`, `--zoo-success-strong: #047857`, `--zoo-success-soft: #ecfdf5`
  - `--zoo-warning: #f59e0b`, `--zoo-warning-strong: #b45309`, `--zoo-warning-soft: #fffbeb`
- **Raios e sombras:**
  - `--zoo-radius-sm: 8px`, `--zoo-radius: 12px`, `--zoo-radius-lg: 16px`, `--zoo-radius-pill: 9999px`
  - `--zoo-shadow-card: 0 2px 12px 0 rgba(0, 0, 0, 0.04)`
  - `--zoo-shadow-soft: 0 4px 20px -2px rgba(18, 38, 63, 0.05)`
  - `--zoo-shadow-primary: 0 4px 6px -1px rgba(0, 102, 255, 0.2)`
  - `--zoo-shadow-modal: 0 25px 50px -12px rgba(0, 0, 0, 0.25)`
  - `--zoo-focus-ring: 0 0 0 3px rgba(0, 102, 255, 0.15)`
- **Tipografia:** `--zoo-font: Inter, "Segoe UI", Arial, sans-serif`, com `-webkit-font-smoothing: antialiased`.
- **Dark mode (`[data-bs-theme=dark]`):** sobrescreve tokens semânticos de superfície (`--zoo-canvas`, `--zoo-surface`, `--zoo-slate-*`) e variáveis Bootstrap (`--bs-body-bg`, `--bs-body-color`, `--bs-border-color`) mantendo legibilidade e o azul `--zoo-brand-600`/`--zoo-brand-500` para ações.

### Shell Global e Menu

- `app/lib/menu/AdiantiMenuBuilder.php`: incluir `case 'zoo':` junto de `case 'adminbs5':` no `switch ($theme)` para gerar a árvore de menu Bootstrap 5 (`sidebar-nav`, `sidebar-item`, `sidebar-link`, `sidebar-dropdown`).
- `app/config/application.php`:
  - `'theme' => 'zoo'`
  - `'template' => ['theme' => ['menu_dark_color' => '#0f172a', 'menu_mode' => 'light', 'main_mode' => 'light'], ...]`
- **Sidebar clara (padrão):** fundo `--zoo-surface`, borda direita `1px solid var(--zoo-slate-100)`, links em `--zoo-slate-600`, hover em `--zoo-slate-50`, item ativo com fundo `--zoo-brand-600` e texto branco (ou `--zoo-brand-50` / `--zoo-brand-700` com `--zoo-shadow-primary` nos links folha).
- **Navbar e Footer:** navbar branca (`--zoo-surface`) com borda `1px solid var(--zoo-slate-100)`; footer compacto e discreto sobre `--zoo-surface`/`--zoo-canvas`.
- **Login:** card branco (`--zoo-radius-lg`, `--zoo-shadow-modal`), fundo da página em `--zoo-canvas`, botão principal `--zoo-brand-600`.

### Mapeamento de Seletores PrimeNG → Adianti/BS5 em `zoo-layout.css`

- `.eco-*` → `.zoo-*` (100% das classes do `_eco-layout.scss`).
- `.ui-inputtext`, `.ui-dropdown`, `.ui-calendar`, `.ui-multiselect`, `p-inputnumber` → equivalentes `.zoo-input`, `.form-control.zoo-input`, `.tfield.zoo-input`, `.select2-container`, `.tdate-group`.
- `.ui-table` (`.zoo-table`, `.zoo-card-table`) → suporta tanto tabelas nativas `.zoo-table > table` quanto `table.tdatagrid_table` / `.table` dentro de `.zoo-table` + `.pagination` dentro do wrapper.
- `.ui-tabview` (`.zoo-tabs`, `.zoo-subtabs`) → suporta `.nav-tabs.zoo-tabs` / `.nav-pills.zoo-subtabs` e `TNotebook` (`ul.nav.nav-tabs` dentro de `.zoo-tabs` / `.zoo-subtabs`).
- `.ui-dialog` (`.zoo-dialog`) → suporta `.modal.zoo-dialog .modal-content` e jQuery UI `.ui-dialog.zoo-dialog` do `TWindow`.
- `.ui-chkbox`, `.ui-radiobutton`, `.ui-inputswitch`, `.ui-selectbutton` → suporta `.form-check-input`, `.btn-group` segmentado e `.zoo-segmented`.

### Documentação e Testes

- **Documentação:** `docs/references/padrao-layout-zoo.md` documentando cores `--zoo-*`, tipografia, espaçamentos, classes `.zoo-*`, equivalência com componentes Adianti (`BootstrapFormBuilder`, `BootstrapDatagridWrapper`, `TPanelGroup`, `TNotebook`, `TWindow`, `TMessage`/`TSweetAlert`) e checklist.
- **Testes automatizados:** `tests/zoo-theme.test.php` validando:
  - Existência de todos os arquivos HTML/CSS/JS esperados em `app/templates/zoo/`.
  - Presença de `case 'zoo':` em `AdiantiMenuBuilder::parse()` gerando HTML válido do menu.
  - Configuração `application.php` apontando para `'theme' => 'zoo'`.
  - Ausência de referências residuais `--eco-` ou `.eco-` dentro de `app/templates/zoo/` e `docs/references/padrao-layout-zoo.md`.
- **Verificação:** `composer check` (`lint`, `coverage`, `docs:check`) verde e conferência HTTP/curl ou renderização no container `applications_www`.
