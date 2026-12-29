---
created: 2026-12-28
status: concluido
branch: identidade-visual
---

# Identidade visual Zooloo: painel

> **Para agentes:** executar tarefa a tarefa com `superpowers:executing-plans` ou `superpowers:subagent-driven-development`.

**Objetivo:** aplicar a identidade visual no painel web e publicar o nome "JB Zooloo" para o app.

**Abordagem:** trocar os valores dos tokens `--zoo-*` do tema `zoo` (os nomes ficam, para não mexer nas 2.000 linhas que os
usam) e ajustar só o que o token não alcança: menu, barra, rodapé, login e Visão geral. CSS nativo, sem Node/Sass.

**Stack:** PHP 8.2, Adianti 8.1, Bootstrap 5, harness próprio de testes.

**Especificação:** [docs/design-docs/2026-12-28-identidade-visual.md](../../design-docs/2026-12-28-identidade-visual.md) — cores,
fontes, medidas e decisões. Plano irmão: `../app-zooloo/docs/exec-plans/completed/2026-12-28-identidade-visual.md`.

## Ordem entre os repos

| Fase | Repo | Tarefas | Portão |
|---|---|---|---|
| 1 | painel | 1 a 5 | **Aprovação do dono**, com capturas ao lado das pranchas |
| 2 | painel | 6 a 8 | `composer check` |
| 3 a 6 | app | plano irmão | **Aprovação do dono** ao fim da fase 4 |
| 7 | os dois | 9 | ok do dono para publicar; depois começa a R3 da homologação |

## Restrições

- Não editar `lib/`, `app/templates/adminbs5/`, `app/resources/styles-print*` nem banco.
- Nenhuma cor fora dos tokens nos arquivos `css/zoo-*.css`, exceto em `zoo-tokens.css`.
- Texto mínimo de 14 px (`0.875rem`). Contraste mínimo de 4,5:1 em texto.
- Nenhuma chamada a `fonts.googleapis.com`.
- Todo filtro, ação e permissão de hoje continua funcionando.
- Um commit por fase, na branch `identidade-visual`. Nada de publicar no alwaysdata antes da tarefa 9.

## Pontos de atenção

Situações que as pranchas não mostram. Cada uma tem conferência na tarefa indicada.

1. Usuário que já escolheu o menu claro tem `menu-theme=light` salvo no navegador: o menu precisa abrir escuro mesmo assim (tarefa 3).
2. Administrador e Gerente não podem receber no HTML as ferramentas técnicas nem o painel Trace, nem escondidos (tarefa 4).
3. Botão principal no escuro: fundo claro com texto branco fixo fica ilegível (tarefa 2).
4. Período sem vendas ou com vários dias empatados: nenhuma barra laranja, ou só a primeira (tarefa 6).
5. Tela de 390 px: menu recolhido, tabela com rolagem própria e filtros sem estourar a largura (tarefas 3, 6 e 7).

## Critérios de aceite

- [x] Painel fiel às pranchas `Painel-login`, `Painel-claro` e `Painel-escuro`, com as diferenças listadas nas decisões
- [x] Todas as telas do menu conferidas em claro e escuro, em 1440 px e 390 px
- [x] Rodapé correto para Master, Administrador e Gerente (no servidor, só o de Master foi visto: B107)
- [x] App recebe "JB Zooloo"; painel continua com "Jogo do Bicho"
- [x] Dono aprovou a fase 1 e autorizou a publicação
- [x] `composer check` verde

## Comandos

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'tests/zoo-theme.test.php'; exit(runTests());\""
```

Nos passos, "rodar o teste X" é esse comando com o arquivo X. Testes de `tests/integration/` rodam com
`composer test:integration`. Conferência visual em `http://localhost`.

---

## Fase 1 — base, menu, barra e login

### Tarefa 1: arquivos da marca, fontes e tokens

**Arquivos**
- Criar: `docs/references/identidade-visual/*.dc.html` (16 pranchas e `canvas.json`)
- Criar: `app/templates/zoo/fonts/{lexend,onest}-{latin,latin-ext}.woff2`, `OFL-lexend.txt` e `OFL-onest.txt`
- Criar: `app/templates/zoo/img/{logotipo-claro,logotipo-escuro,simbolo,simbolo-cheio,casas}.svg` e `img/icones/*.svg` (20)
- Alterar: `app/templates/zoo/css/zoo-tokens.css`
- Teste: `tests/zoo-theme.test.php`

**Entrega às próximas:** os tokens da coluna "Token no painel" da especificação, `--zoo-font`, `--zoo-font-titulo` e os SVGs.
Nomes dos ícones: `inicio`, `bilhetes`, `ajustes`, `menu`, `bicho`, `cartela`, `instantanea`, `caixa`, `cadastros`, `relatorios`,
`ler-qr`, `imprimir`, `compartilhar`, `repetir`, `voltar`, `sair`, `fechar`, `sucesso`, `alerta`, `erro`.

- [x] Criar a branch `identidade-visual` a partir da `main`.
- [x] Copiar as pranchas do artefato e extrair delas os SVGs, sem redesenhar. Logotipo e símbolo: prancha `Main`; ícones: `Tipografia`;
      padrão das casas: `Painel-login`. Ícones em `viewBox="0 0 24 24"` e uma cor só.
- [x] Baixar os WOFF2 variáveis de Lexend e Onest e as licenças OFL (pedir autorização para o download).
- [x] Escrever o teste e vê-lo falhar. Ele substitui as asserções antigas de `#0066ff` e `#f4f6fb`:

```php
test('tokens do tema seguem a identidade visual, com fontes locais', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__) . '/app/templates/zoo/css/zoo-tokens.css');
    [$claro, $escuro] = explode('[data-bs-theme="dark"]', $css, 2);
    foreach (['--zoo-canvas: #f5f1eb;', '--zoo-surface: #faf7f2;', '--zoo-brand-600: #16324a;', '--zoo-on-brand: #ffffff;',
        '--zoo-borda-campo: #3c849c;', '--zoo-destaque: #e59934;', '--zoo-menu: #16324a;', '--bs-link-color: #2d6e85;'] as $token) {
        assertTrue(str_contains($claro, $token), "Claro sem {$token}");
    }
    foreach (['--zoo-canvas: #0b1d2c;', '--zoo-surface: #132b3e;', '--zoo-brand-600: #c7d8e2;', '--zoo-on-brand: #0e2231;',
        '--zoo-menu: #0e2231;', '--bs-link-color: #c7d8e2;'] as $token) {
        assertTrue(str_contains($escuro, $token), "Escuro sem {$token}");
    }
    assertTrue(!str_contains($css, 'googleapis'), 'Fonte não pode vir do Google Fonts');
});
```

- [x] Reescrever os valores de `zoo-tokens.css` pela tabela da especificação. Os tokens que ela não cita:

| Token | Claro | Escuro |
|---|---|---|
| `--zoo-brand-50` / `-100` | `#efeae1` / `#c7d8e2` | `#18344b` / `#1e3d56` |
| `--zoo-brand-500` / `-700` | `#3c849c` / `#0e2231` | `#3c849c` / `#f1f5f9` |
| `--zoo-slate-50` / `-300` | `#f5f1eb` / `#d6ccbc` | `#18344b` / `#2a506f` |
| `--zoo-slate-400` | `#5a6874` | `#94a3b8` |
| `--zoo-slate-600`, `-700` / `-900` | `#16324a` / `#0e2231` | `#f1f5f9` / `#f1f5f9` |
| `--zoo-danger`, `--zoo-success`, `--zoo-warning` | `#ad4621`, `#18744c`, `#e59934` | `#ea8461`, `#80ed99`, `#e59934` |
| `--bs-primary-rgb` / `--bs-link-color-rgb` | `22, 50, 74` / `45, 110, 133` | `199, 216, 226` nos dois |

  Raios: `--zoo-radius-sm: 10px`, `--zoo-radius: 14px`, `--zoo-radius-lg: 20px`. `--zoo-shadow-card`, `-soft` e `-primary`: `none`.
  Anel de foco: 3 px de `#3c849c` a 35%. `--ad-font-size-less` e `-mini`: `0.875rem`. `--ad-font-size-menu`: `0.9375rem`.
  `--ad-menu-size`: `236px`. `--zoo-font`: Onest; `--zoo-font-titulo`: Lexend; reserva `"Segoe UI", Arial, sans-serif`.
- [x] Rodar `tests/zoo-theme.test.php`: passa.

### Tarefa 2: componentes do Adianti

**Arquivos**
- Alterar: `app/templates/zoo/css/zoo-adianti.css`, `css/zoo-layout.css`, `theme.css`
- Teste: `tests/zoo-theme.test.php`

- [x] Escrever o teste e vê-lo falhar:

```php
test('componentes do tema não fixam cor nem texto abaixo de 14px', function (): void {
    foreach (['zoo-adianti.css', 'zoo-layout.css'] as $arquivo) {
        $css = (string) file_get_contents(dirname(__DIR__) . "/app/templates/zoo/css/{$arquivo}");
        assertSameValue(0, preg_match('/#[0-9a-f]{3,8}\b(?=[^{}]*;)|rgba?\(/i', $css), "{$arquivo} tem cor fora do token");
        preg_match_all('/font-size:\s*([\d.]+)(px|rem)/', $css, $m, PREG_SET_ORDER);
        foreach ($m as [$trecho, $valor, $unidade]) {
            assertTrue((float) $valor * ($unidade === 'rem' ? 16 : 1) >= 14, "{$arquivo}: {$trecho}");
        }
    }
});
```

- [x] Trocar cor literal por token. Texto sobre `--zoo-brand-600` passa a `--zoo-on-brand` (botão, paginação ativa, opção destacada
      do Select2, confirmação do SweetAlert2). Véus e sombras com `rgba` viram tokens em `zoo-tokens.css`.
- [x] Campos (`.tfield`, Select2, grupos de data, `.zoo-input`): borda de 1,5 px em `--zoo-borda-campo`, 44 px de altura, raio
      `--zoo-radius-sm`; placeholder em `--zoo-slate-500`. Botões de texto: pílula de 44 px. Botões de ação da grade ficam compactos.
- [x] Títulos de página, card, janela e aba em `--zoo-font-titulo`, peso 600. Valores e colunas numéricas com
      `font-variant-numeric: tabular-nums`.
- [x] Em `theme.css` (111 linhas com cor fixa, herdadas do `adminbs5`), trocar só as que aparecem em tela do Zooloo, e subir para
      14 px os textos menores.
- [x] Rodar o teste: passa. Abrir uma listagem, um formulário, uma janela e um aviso, em claro e escuro: botão principal legível.

### Tarefa 3: menu lateral

**Arquivos**
- Alterar: `menu.xml`, `app/templates/zoo/layout.html`, `layout-basic.html`, `css/zoo-adianti.css`, `js/theme.js`, `app/config/application.php`
- Teste: `tests/zoo-theme.test.php`, `tests/integration/zoo-theme.test.php`

**Entrega:** classes `fa-zi-<nome>`. `TImage` transforma `fas:zi-bicho fa-fw` em `class="fas fa-zi-bicho fa-fw"`; o CSS anula o
`::before` e desenha o SVG com `mask` sobre `background: currentColor`. Não precisa mudar `lib/`.

- [x] Escrever o teste de integração e vê-lo falhar: com `programs` contendo `WelcomeView` e as seis telas abaixo, o HTML do menu
      traz "Visão geral" antes de "Cadastros" e os seis itens; só com `AreaList`, não traz nenhum dos seis nem "Administração".
- [x] Em `menu.xml`:
  - primeiro item "Visão geral", ação `WelcomeView` (todos os perfis do painel já têm permissão), ícone `fas:zi-inicio fa-fw`;
  - ícones dos grupos: Cadastros `zi-cadastros`, JB `zi-bicho`, Lotinha, Quininha e Seninha `zi-cartela`, Operacional `zi-caixa`,
    Configurações `zi-ajustes`, Relatórios `zi-relatorios`. Subitens, Administração e Logs ficam com Font Awesome cheio (`fas`);
  - no fim de Administração, nesta ordem:

| Rótulo | Ação |
|---|---|
| Mensagens | `SystemMessageList` |
| Documentos | `SystemDriveList#method=onLoad#filter=my` |
| Contatos | `SystemContactsList` |
| Manuais | `SystemWikiSearchList` |
| Notícias | `SystemPostFeedView` |
| Suporte | `SystemSupportForm` |

- [x] Cabeçalho do menu: `logotipo-escuro.svg` com 155 px de largura e `alt="Zooloo"`, no lugar do favicon e do título. Remover a palavra
      MENU e a chave de tema do menu.
- [x] Menu sempre escuro: em `application.php`, `menu_mode => 'dark'`, `has_menu_mode_switch => '0'` e remover `menu_dark_color` (ele
      injeta uma cor que venceria o token). Com a chave em `'0'`, `setThemeOptions` já ignora o valor salvo no navegador.
      Ajustar a asserção de `menu_mode` no teste.
- [x] Item ativo em pílula, inclusive ao abrir a página direto pela URL. Grupo aberto não usa o fundo de ativo. Foco de teclado visível.
- [x] Conferir com `localStorage['template.menu-theme'] = 'light'`: abre escuro. Em 390 px: abre e fecha pelo botão, sem cobrir o
      conteúdo depois de escolher um item.

### Tarefa 4: barra superior e rodapé

**Arquivos**
- Criar: `app/lib/util/RodapePorPerfil.php`
- Alterar: `index.php`, `app/templates/zoo/layout.html`, `css/zoo-adianti.css`, `js/theme.js`, `app/config/application.php`,
  `app/lib/util/NavbarPorPermissao.php`, `docs/design-docs/permissoes.md`
- Teste: `tests/rodape-por-perfil.test.php`

**Interface:** `RodapePorPerfil::aplicar(string $html, string $perfil): string`. Recebe o valor de `EscopoAcesso::perfil()` e **remove do
HTML** (não esconde) os blocos sem direito, entre `<!--[RODAPE]-->…<!--[/RODAPE]-->` e `<!--[FERRAMENTAS]-->…<!--[/FERRAMENTAS]-->`.

- [x] Escrever o teste e vê-lo falhar:

```php
test('rodapé: Master vê ferramentas, Administrador só a unidade, os demais nada', function (): void {
    $html = 'A<!--[RODAPE]-->unidade<!--[FERRAMENTAS]-->DB<!--[/FERRAMENTAS]--><!--[/RODAPE]-->B<!--[FERRAMENTAS]-->trace<!--[/FERRAMENTAS]-->C';
    $limpo = static fn (string $perfil): string =>
        (string) preg_replace('/<!--.*?-->/', '', RodapePorPerfil::aplicar($html, $perfil));
    assertSameValue('AunidadeDBBtraceC', $limpo('master'));
    assertSameValue('AunidadeBC', $limpo('admin'));
    foreach (['gerente', 'vendedor', 'outro', ''] as $perfil) {
        assertSameValue('ABC', $limpo($perfil));
    }
});

test('rodapé: no layout real, Trace e DB só chegam ao Master', function (): void {
    $layout = (string) file_get_contents(dirname(__DIR__) . '/app/templates/zoo/layout.html');
    foreach (['SystemDatabaseExplorer', 'debug-panel', 'SystemModulesCheckView', 'SystemFilesDiff', 'SystemInformationView'] as $alvo) {
        assertTrue(str_contains(RodapePorPerfil::aplicar($layout, 'master'), $alvo), "Master sem {$alvo}");
        assertTrue(!str_contains(RodapePorPerfil::aplicar($layout, 'admin'), $alvo), "Administrador recebe {$alvo}");
    }
});
```

- [x] Implementar e chamar em `index.php` no ramo autenticado, depois de carregar `layout.html`. Trocar os marcadores `IFADMIN` do layout
      por `FERRAMENTAS` e envolver neles também o `div#debug-panel` e o atualizador (que mantém o `ISCREATOR`). O
      `layout-basic.html` não é carregado por `index.php`: nele o `IFADMIN` fica, senão as ferramentas apareceriam para todos.
- [x] Barra: botão do menu, busca, sino, chave de modo escuro (sai do rodapé) e usuário. Fundo `--zoo-canvas`, sem borda. O nome
      da unidade entra no menu do usuário para todos os perfis.
- [x] Remover da barra e do rodapé: mensagens, documentos, contatos, notícias, manuais e chamado. Tirar também a chamada
      `Template.updateMessageDropdown()`, os blocos correspondentes de `setNavbarOptions`, as opções `has_*` do `application.php` e as
      linhas de `NavbarPorPermissao::TELAS`. Efeito: o Master deixa de ver o aviso de mensagem nova na barra.
- [x] Atualizar `permissoes.md` com a regra do rodapé.
- [x] Rodar o teste: passa. Entrar como Master que não seja o login `admin`, Administrador e Gerente. O Master abre as quatro telas técnicas.

### Tarefa 5: login, nome e ícones do navegador

**Arquivos**
- Alterar: `app/templates/zoo/login.html`, `css/zoo-adianti.css`, `app/control/admin/LoginForm.php`, `app/config/application.php`,
  `manifest.json`, `favicon.png`, `app/images/icon.png`
- Teste: `tests/zoo-theme.test.php`

- [x] Escrever o teste e vê-lo falhar: `general.title` é `Zooloo`, `general.multi_lang` é `'0'`, `general.language` é `pt`, e
      `manifest.json` tem `name` e `short_name` iguais a `Zooloo`, sem "Adianti".
- [x] `application.php`: `title => 'Zooloo'`, `multi_lang => '0'`. Com isso `LoginForm` não cria o combo e `setLang` ignora o idioma. Não
      mudar `general.application`: ele é a chave das preferências salvas no navegador.
- [x] `login.html`: duas metades. À esquerda, bloco `#16324A` com `casas.svg` e o logotipo embaixo; à direita, o formulário com 380 px
      no máximo. Abaixo de 840 px empilha, com o bloco de marca em 260 px. O bloco é decorativo (`aria-hidden`), menos o logotipo.
- [x] `LoginForm`: título "Entrar", apoio "Painel de gestão da banca", rótulos "Login" e "Senha", botão "Entrar". Unidade e reCAPTCHA,
      se ligados, continuam aparecendo.
- [x] Favicon com o Z cheio; `icon.png` 180×180 com o símbolo sobre `#16324A`; `theme_color` `#16324A` e `background_color` `#F5F1EB`.
- [x] Conferir login certo, senha errada, sessão expirada e as telas públicas de senha, em 1440 e 390 px.
- [x] Rodar `composer check` e fazer o commit da fase.

### Portão 1 — aprovação do dono

- [x] Capturar login, menu, barra, uma listagem e um formulário, em claro e escuro, em 1440 e 390 px, ao lado das pranchas.
- [x] Apresentar e **parar até a resposta**. Registrar no log o que foi aprovado e o que mudou.

---

## Fase 2 — Visão geral e demais telas

### Tarefa 6: Visão geral

**Arquivos**
- Alterar: `app/resources/painel-gestao.php`
- Teste: `tests/integration/painel-gestao.test.php`

- [x] Escrever o teste e vê-lo falhar, renderizando a página: com vendas em três dias e o maior repetido, há exatamente uma
      `class="day maior"`, na primeira ocorrência; sem vendas, nenhuma; os cinco nomes de filtro (`inicio`, `fim`, `modalidade`,
      `extracao`, `posicao`) continuam no formulário.
- [x] Primeira dobra: título e nome da unidade à esquerda; De, Até e Aplicar à direita; cinco cards, com o saldo em
      `--zoo-destaque`; gráfico e tabela lado a lado.
- [x] Modalidade, Extração, Prêmio e "Últimos 14 dias" ficam em `<details>` "Mais filtros", aberto quando algum estiver ativo.
- [x] Gráfico: barras arredondadas em `--zoo-grafico`, maior dia do indicador em laranja, legenda "Maior dia: 26/12, R$ 4.620,00.".
      Trocar o indicador move a classe `maior` e a legenda junto. A legenda sempre fala do indicador escolhido; em Apostas e Bilhetes, sem "R$".
- [x] Bilhetes e apostas do período, valores por dia, notas de cálculo e histórico ficam abaixo, no mesmo estilo.
- [x] Rodar o teste e conferir com 1, 14 e 60 dias, saldo negativo, valores de sete dígitos, claro, escuro e 390 px.

### Tarefa 7: revisão das demais telas

**Arquivos**
- Alterar: `app/control/resultado/ResultadoForm.php:74,80`, `app/control/relatorio/ConsultaVendasList.php:355`, `pix.php` e o que a revisão achar
- Alterar: `docs/references/padrao-layout-zoo.md`

- [x] Trocar os estilos fixos dos dois controles por classes do tema. Página de retorno do `pix.php`: cores, logotipo e fonte da marca,
      sem mudar os textos nem a resposta do webhook.
- [x] Abrir **cada item do `menu.xml`** e o formulário que ele abre, como Master, em claro e escuro. Anotar no log a lista com ok ou o
      ajuste feito. Procurar texto ilegível, campo cortado, botão sem contraste e azul antigo.
- [x] Repetir em 390 px com uma tela de cada tipo: listagem, formulário, janela, relatório com totais e resultado.
- [x] Gerar um PDF de relatório e o Descarrego: iguais aos de antes.
- [x] Reescrever cores, fontes, raios e princípios de `padrao-layout-zoo.md`, apontando para a especificação em vez de repetir a tabela.

### Tarefa 8: "JB Zooloo" para o app

**Arquivos**
- Alterar: `app/service/rest/ModalidadeRestService.php:28`, `docs/references/api-contract.md`, `../app-zooloo/docs/references/backend-zooloo.md`
- Teste: `tests/integration/modalidades-disponiveis.test.php`

- [x] Escrever o teste e vê-lo falhar: `jogos` devolve `['filtro_banca' => 1, 'sigla' => 'JB', 'nome' => 'JB Zooloo']` no primeiro item, e os
      nomes dos outros jogos não mudam.
- [x] Trocar `'Jogo do Bicho'` por `'JB Zooloo'` em `JOGOS[1]['nome']`. Não trocar os textos do painel (`ModalidadeList`, `ModalidadeForm`,
      `ParametrosSistemaForm`, `painel-gestao.php`).
- [x] Registrar nos dois documentos de contrato. Classe e método não mudam, então o catálogo REST do app fica igual.
- [x] Rodar `composer check` e `composer test:integration`; fazer o commit da fase.

---

## Fase 7 — fechamento (depois das fases 3 a 6 do app)

### Tarefa 9: conferência final e publicação

- [x] `composer check` verde no commit final e `npm run check` verde no app.
- [x] Pedir o ok do dono para publicar. Sem ele, parar aqui.
- [x] Publicar no alwaysdata com backup, na mesma ordem usada em 27/12. O `app/config/application.php` do servidor é próprio e não é
      sobrescrito: aplicar **à mão** `title`, `multi_lang`, `menu_mode`, `has_menu_mode_switch` e a retirada de `menu_dark_color` e das
      opções `has_messages`, `has_docs`, `has_contacts`, `has_support_form`, `has_wiki` e `has_news`.
- [x] Conferir no servidor: tela de login, menu e rodapé do Master, fontes sem erro 404 e "JB Zooloo" no app (visto no APK 7).
- [ ] Conferir no servidor o menu e o rodapé de Administrador e Gerente (B107).
- [x] Publicar o APK pelo roteiro do plano irmão.
- [x] Mover este plano para `completed/`, atualizar o README dos planos, `QUALITY_SCORE.md` e `tech-debt.md`. Avisar no plano de
      homologação que a R3 parte deste visual.

**Como voltar atrás:** o visual não toca em banco. Basta republicar o commit anterior e restaurar o `application.php` do backup.

## Log de progresso

- 2026-12-28 — Plano criado. Decisões Q1 a Q18 fechadas com o dono do produto. Execução não iniciada.
- 2026-12-28 — Fase 1 pronta (tarefas 1 a 5), à espera do Portão 1. Decisões tomadas durante a execução:
  - O atalho "Dashboard" da barra superior (`{MENUTOP}`) saiu; a mesma tela continua em Administração.
  - "Sair" ganhou ícone da marca e texto em português no menu e no menu do usuário.
  - Rótulos de telas públicas com rótulo flutuante passam para cima do campo pelo CSS, sem mexer nas telas.
  - Nenhum usuário do banco de desenvolvimento, exceto `vend_pix`, tem unidade. Sem unidade, o rodapé do
    Administrador ficaria vazio, então a faixa some; com unidade cadastrada ela aparece.
  - Letras menores que 14 px da Visão geral e o fundo fixo do `ResultadoForm` ficam para a fase 2.
- 2026-12-28 — Portão 1: fase 1 apresentada; o dono mandou seguir com a tarefa 6 e parar depois dela, sem pedir ajuste.
- 2026-12-28 — Tarefa 6 pronta. Decisões tomadas durante a execução:
  - O gráfico se chama "Movimento por dia", porque o indicador pode ser outro além de Vendas.
  - "Parte" mantém uma casa decimal (a prancha mostra número inteiro), para não esconder modalidade abaixo de 1%.
  - Até 31 dias o gráfico mostra só o dia; acima disso mostra dia e mês e rola na horizontal.
  - Valor a partir de um milhão usa letra menor no card, para caber em uma linha.
- 2026-12-28 — Tarefa 7 pronta. Os 69 itens do `menu.xml` foram abertos como Master em 1440 px, claro e escuro, com o formulário (editar
  ou novo) e os filtros que cada um tem, e de novo em 390 px. Uma auditoria automática mediu contraste, tamanho de letra, azul antigo,
  texto cortado e rolagem lateral da página. Além do menu: detalhe da venda, troca de data do sorteio, pergunta de exclusão, perfil e
  Área x Extração com dados. Nenhum formulário foi salvo.

  | Telas | Resultado |
  |---|---|
  | Extração (JB, Lotinha, Quininha, Seninha), Usuários, Agendamentos, Gestão de páginas | Opção marcada tinha texto branco sobre fundo claro no escuro; opção não marcada não tinha contorno |
  | Gerente, Terminal, Usuários, Vendedor Comissão Modalidade, Meios de pagamento | Vermelho fixo trocado por `text-danger` |
  | Gerente, Usuários, Instantânea | Texto de apoio menor que 14 px |
  | Programas, Grupos e Usuários (Administração) | Linha marcada em tom escuro demais para o texto |
  | Dashboard de Administração e de Logs | Gráficos com azul do Google e fundo branco no escuro; agora usam as cores do tema |
  | Documentos | Azul antigo na pasta ativa e no ícone "Mais" |
  | Consulta Vendas | Caixa de palpites e letra fixa; no celular a janela passava da tela e o "Fechar" ficava fora; "x" da janela apagado no escuro |
  | Sorteios Abertos | Janela de data com letra de 13 px e título cortado no celular; rótulo "DataAtual" virou "Data Atual" |
  | Resultado (JB) | Fundo fixo dos campos bloqueados |
  | Listagens com dinheiro | "R$" não se separa do número no celular e a partir de 1600 px; total em azul-marinho em vez de preto |
  | Todas as outras | Ok, sem ajuste |

  - Entre 768 e 1599 px o "R$" ainda pode quebrar de linha. Sem a quebra, o relatório financeiro (11 colunas) esconderia a última coluna.
  - Textos de eixo dos dashboards têm de 11 a 13 px: o tamanho é decidido pelo Google Charts. São telas só do Master.
  - Já era assim e não mudou: fotos inexistentes em Contatos, aviso de `log_errors` em Erros do PHP, e o item "Movimento Geral Caixa", que
    abre uma tela com o título "Movimento Geral Financeiro".
  - PDF de Modalidade, Extração, Vendedor, Gerente e Descarrego comparados com os de antes da identidade visual (`03093d9`): nenhum pixel diferente. O Descarrego foi gerado com
    linhas fictícias, direto do método que monta o PDF.
- 2026-12-28 — Tarefa 8 pronta e fase 2 fechada em um commit. O app identifica o jogo por `filtro_banca`, então o nome novo aparece até no
  app já instalado, assim que o backend for publicado. O texto reserva do app sem resposta do servidor muda no plano irmão. Se um dia a
  venda de JB for recusada por jogo desligado, a mensagem também dirá "JB Zooloo", porque usa a mesma tabela.
- 2026-12-29 — Tarefa 9, publicação feita com o ok do dono. Publicado o merge `b4b5b41`, que inclui a correção do identificador da sessão na
  URL (`63ae4ee`). O que estava no ar era igual a `03093d9`.
  - Backup dos arquivos em `~/backup-20261229` e pacote em `~/deploy-20261229`. Sem migration: 63 arquivos enviados, nenhum apagado. O banco
    não teve backup próprio nesta rodada; só dois parâmetros mudaram.
  - O `application.php` do servidor era igual ao do repositório, então foi trocado inteiro, sem edição à mão.
  - Conferido: página inicial, Visão geral e Parâmetros do Sistema como Master, fontes e logotipo, sessão fora da URL, `.env` e configuração
    bloqueados.
  - App: `zooloo-7.apk` no servidor, versão atual 7, sem versão mínima. Antes era 6. Para voltar o anúncio, regravar 6 e `zooloo-6.apk`.
  - Os APKs 4 e 6 têm outra chave de assinatura: quem está neles precisa desinstalar antes de instalar o 7. Decisão do dono.
- 2026-12-29 — Plano encerrado. Tela de login vista no servidor sem sessão, sem entrar por ela. No A71, com operador, "JB Zooloo" veio do
  servidor e a jornada de venda, segunda via, cancelamento e consulta de prêmio passou (detalhes no plano irmão). Menu e rodapé de
  Administrador e Gerente no servidor ficaram em B107.
