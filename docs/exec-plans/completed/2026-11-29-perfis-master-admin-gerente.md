---
created: 2026-11-29
status: concluido
branch: feat/perfis-acesso
---
# Perfis de acesso: Master, Administrador, Gerente (escopo por área)

## Objetivo

Separar o acesso ao painel web em quatro perfis:

| Perfil | Telas | Dados |
|---|---|---|
| **Master** (1 usuário) | Todas, inclusive as do framework (Administração, Logs, ferramentas) | Todos |
| **Administrador** | Todas as telas de negócio. **Nenhuma** tela do framework (menu Administração, menu Logs inteiro, agendamentos, ferramentas de banco) | Todos |
| **Gerente** | Subconjunto de telas de negócio (ver decisão D3) | Só as áreas dele e os vendedores dele |
| **Vendedor** | Painel web fora de escopo aqui (uso é pelo app) | — |

Hoje o login `admin` está nos grupos `Template - Admin` + `Template - Users` + `Application - Programs`,
e todas as telas de negócio estão penduradas só em `Template - Admin`. O grupo `Gerente` só tem
`AreaExtracaoList` e nenhuma tela filtra dados pelo gerente logado.

---

## Parte 1 — Como funcionam as permissões no Adianti 8.1 (deste projeto)

### 1.1 Tabelas (banco `permission` = `applications`)

```
system_users ──< system_user_group >── system_group ──< system_group_program >── system_program
     │                                                                                  │
     ├──< system_user_program >─────────────────────────────────────────────────────────┘  (programa direto no usuário)
     ├──< system_user_role >── system_role ──< system_program_method_role >── system_program
     ├──< system_user_unit >── system_unit                                   (restrição por método)
     └──< system_user_area >── cad_area                                     (tabela NOSSA, herdada do legado, hoje vazia)
```

- **`system_program`**: uma linha por **classe PHP** (`controller` = nome da classe, ex.: `VendedorList`).
  Não é por menu nem por método; é por classe.
- **`system_group`**: perfil. Um usuário pode estar em vários grupos; as permissões **somam**
  (não existe "negar" no nível de grupo).
- **`system_group_program`**: quais classes o grupo pode abrir.
- **`system_user_program`**: classe liberada direto para um usuário, sem grupo (soma com os grupos).
- **`system_role` + `system_program_method_role`**: restrição fina **por método** (ver 1.4).
- **`system_unit`**: "unidade" (multiempresa). Cada unidade pode apontar outro banco
  (`connection_name`). O Adianti só guarda a unidade em sessão; **não filtra dados sozinho**.

### 1.2 O login monta a sessão

`ApplicationAuthenticationService::loadSessionVars()` (`app/service/auth/`) roda uma vez no login e grava:

| Chave de sessão | Conteúdo |
|---|---|
| `programs` | `['VendedorList' => true, ...]` — união dos programas de todos os grupos + programas diretos (`SystemUser::getPrograms()`) |
| `methods` | `['Classe' => ['metodo' => true/false]]` — de `system_program_method_role` × roles do usuário (`SystemUser::getMethods()`) |
| `usergroupids`, `userroleids`, `userunitids`, `userunitid` | ids de grupos, roles, unidades |
| `userid`, `login`, `username` | identidade |

Consequência importante: **mudou grupo/programa, o usuário precisa logar de novo** (a sessão é
uma foto do momento do login).

### 1.3 Toda requisição passa por `SystemPermission::checkPermission`

Em `engine.php`, o `TApplication::run()` intercepta **toda** chamada `engine.php?class=X&method=Y`
(abrir página, `onReload`, `onSave`, ajax `__adianti_ajax_exec`, `TDataGridAction`, etc.):

```
logado?
 ├─ sim: checkPermission(class, method)  → roda
 │       senão hasDefaultPermissions(class) (TStandardSeek, LoginForm, uploaders, SearchBox...) → roda
 │       senão "Permission denied"
 └─ não: class == LoginForm ou está em permission.public_classes (application.php) → roda
         senão "Permission denied"
```

`SystemPermission::checkPermission` (`app/model/admin/SystemPermission.php`):

```php
$has_program_permission = isset($programs[$class]) && $programs[$class];
$has_method_restriction = isset($methods[$class][$method]) && $methods[$class][$method] === false;
return ($has_program_permission || $is_public) && !$has_method_restriction;
```

Também é registrado como `AdiantiCoreApplication::setActionVerification(...)`, que o framework usa
ao montar ações/links.

Regras práticas que saem disso:

1. **Toda classe que o usuário abre precisa estar em `system_program`** e ligada a um grupo dele —
   inclusive as "secundárias": o `Form` aberto pelo botão da `List`, janelas
   (`VendedorAdvancedForm`), telas de detalhe. Classe não cadastrada = "Permission denied" até
   para o admin.
2. Liberou a classe, liberou **todos os métodos públicos** dela (incluindo `onDelete`, `onSave`,
   métodos estáticos chamados por ajax), salvo restrição por role (1.4).
3. A permissão é por **tela**, nunca por **registro**. O Adianti não sabe que o vendedor 10 é do
   gerente X. Quem tem `VendedorForm` pode chamar `onEdit&key=QUALQUER_ID`. Filtro de dados é
   responsabilidade nossa (Parte 3).

### 1.4 Roles (restrição por método)

`system_program_method_role (system_program_id, method_name, system_role_id)` diz: "o método
`onDelete` de `VendedorList` só pode ser executado por quem tem a role X". Se existe linha para o
método, quem **não** tem a role recebe `false` em `methods` e é bloqueado; métodos sem linha ficam
livres. Hoje a tabela está vazia (roles `Role A`/`Role B` são do template). Útil, por exemplo, para
"gerente vê `VendedorList` mas não executa `onDelete`".

Também existe `TSession::getValue('userroles')` (códigos `custom_code`) para checar role no código.

### 1.5 Menu

`menu.xml` é estático. `AdiantiMenuBuilder` chama `SystemPermission::checkPermission(<action>)`
para cada item: item sem permissão some; submenu sem nenhum filho visível some. Ou seja,
**esconder menu = tirar o programa do grupo**. Não há menu por perfil; não precisa editar o XML
para isso (só para remover lixo como "Common pages").

### 1.6 Telas de administração do Adianti

`SystemProgramForm/List` cadastra classes; `SystemGroupForm` liga grupo ↔ programas;
`SystemUserForm` liga usuário ↔ grupos/unidades/programas/roles. Quem acessa essas telas pode se
dar qualquer permissão — por isso elas são exclusivas do Master.

### 1.7 REST (`rest.php`) não usa nada disso

O roteador REST não consulta `system_program`. Com qualquer JWT válido (ou a `rest_key` Basic) ele
executa `call_user_func([$class, $method])` para **qualquer classe existente**. Ver Fase 0.

---

## Parte 2 — Desenho

### Grupos (ids fixos, constantes em `SystemGroup`)

| id | Nome | Conteúdo | Constante |
|---|---|---|---|
| 1 | `Master` (renomear `Template - Admin`) | todos os programas | `MASTER_GROUP_ID = 1` |
| 2 | `Template - Users` | básicos de usuário logado (perfil, `WelcomeView`, mensagens...) — revisar (D4) | — |
| 3 | `Application - Programs` | **remover** (só tem `AreaList/AreaForm`, redundante) | — |
| 4 | `Gerente` | telas liberadas ao gerente (D3) | `GERENTE_GROUP_ID = 4` |
| 5 | `Vendedor` | inalterado | `VENDEDOR_GROUP_ID = 5` |
| 6 | `Administrador` (novo) | todos os programas de negócio (ids 65–123 hoje + futuros) | `ADMIN_GROUP_ID = 6` |

Usuário `admin` (id 1) passa a ser o Master: grupos 1 + 2. Os administradores do cliente ficam em 6 + 2.

Programas **só do Master** (nunca em grupo 6): `System*` de administração (Dashboard, Programs,
Groups, Units, Roles, Users, Preferences, Wiki/Post management, Schedules), todo o menu Logs
(`SystemLogDashboard`, `SystemAccessLogList`, `SystemChangeLogView`, `SystemSqlLogList`,
`SystemRequestLogList/View`, `SystemScheduleLogList`, `SystemPHPErrorLogView`,
`SystemSessionVarsView`) e ferramentas (`SystemDatabaseExplorer`, `SystemTableList`,
`SystemDataBrowser`, `SystemSQLPanel`, `SystemModulesCheckView`, `SystemFilesDiff`,
`SystemInformationView`, `SystemPHPInfoView`).

Programa de negócio **só do Master**: `ParametrosSistemaForm` (Fase 1b). Como o nome não começa
com `System`, a regra da Fase 1 (passo 3) o colocaria no grupo 6; ele entra numa lista de exclusão
explícita.

### Parâmetros divididos em duas telas

`cfg_parametros` continua com uma linha só, mas a tela atual (`ParametrosForm`, menu
Configurações › Parâmetros) mistura dados da banca com chaves que ligam jogos inteiros, regras de
apuração e a versão do app. Divisão:

| Tela | Quem | Campos |
|---|---|---|
| **Configurações › Parâmetros** (`ParametrosList`/`ParametrosForm`, título "Parâmetros") | Master e Administrador | `nome_banca`, `cnpj`, `telefone`, `cidade`, `estado`, `site`, `email`, `mensagem_01` a `mensagem_05`, `valor_milhar_brinde`, `qtde_num_mi`, `qtde_num_ci`, `qtde_num_mci` |
| **Administração › Parâmetros do Sistema** (`ParametrosSistemaForm`, nova) | só Master | todo o resto da tela atual: `ativo_modalidade`, `ativo_bilhetinho`, `ativo_instantaneo`, `ativo_quininha`, `ativo_seninha`, `ativo_lotinha`, `ativo_jb`, `limite_extracao`, `sena_inc_quina`, `sena_inc_quadra`, `quina_inc_quadra`, `quina_inc_terno`, `ativo_milharpremiada`, `valor_milharpremiada`, `coleta_data_inicio`, `app_versao_minima`, `app_versao_atual`, `app_url_apk` |

`valor_bilhetinho` existe em `Parametros` mas não aparece em nenhuma tela hoje: entra na tela do
Master. `dias_prazo_premio` (pagamento de prêmio, 2026-12-04) também ficou na tela do Master. Coluna nova em `cfg_parametros` entra na tela do Master, a não ser que seja dado da banca.

### Escopo de dados do gerente

Definição única, reaproveitando a "carteira" que já existe em `Coleta::pontos()`:

- **Vendedores do gerente** = `cad_vendedor.coletor_id = gerente.coletor_id`
  **OU** (`gerente.outras_areas = 'S'` e `vendedor.area_id` em `cfg_coletor_area` ativa do gerente).
- **Áreas do gerente** = `gerente.area_id` ∪ (se `outras_areas = 'S'`) áreas ativas de `cfg_coletor_area`.
- Gerente = `cad_coletor.usuario_id = userid` e `ativo = 'S'`. Usuário no grupo Gerente sem
  `cad_coletor` ativo = escopo vazio (vê nada), nunca "vê tudo".

Nova classe `app/service/auth/EscopoAcesso.php` (sem dependência de tela, testável):

```php
EscopoAcesso::perfil(): 'master'|'admin'|'gerente'|'vendedor'
EscopoAcesso::restrito(): bool            // true para gerente
EscopoAcesso::areaIds(): ?array            // null = sem restrição
EscopoAcesso::vendedorIds(): ?array        // null = sem restrição
EscopoAcesso::coletorId(): ?int
EscopoAcesso::sqlFiltro(string $colArea, string $colVendedor, array &$params): string  // "AND ..." ou ""
EscopoAcesso::criteriaArea(): TCriteria    // para TDBCombo de área
EscopoAcesso::criteriaVendedor(): TCriteria
EscopoAcesso::exigirVendedor(int $id): void  // lança BusinessException se fora do escopo
EscopoAcesso::exigirArea(int $id): void
```

Calculado em `loadSessionVars` e gravado em sessão (`escopo_perfil`, `escopo_area_ids`,
`escopo_vendedor_ids`, `escopo_coletor_id`). Lista de vendedores em sessão fica desatualizada se o
admin mudar a carteira durante o dia — aceitável (relogin) ou recalcular a cada requisição (D5).

Regra de precedência: Master/Admin → sem restrição, mesmo que também estejam no grupo Gerente.

### Onde aplicar (defesa em camadas)

1. **Combos** (`TDBCombo` de área, gerente, vendedor): `criteriaArea()/criteriaVendedor()`.
   Só UX — não é segurança.
2. **Consultas de listagem/relatório**: o filtro de escopo entra **sempre** no `WHERE`, independente
   do que veio no formulário (o usuário pode forjar `area_id` no POST).
3. **Forms** (`onEdit`, `onSave`, `onDelete`, ações estáticas por `key`): `exigirVendedor/exigirArea`
   antes de carregar/gravar. Na gravação, o gerente não pode trocar `area_id`/`coletor_id` para
   fora do escopo.
4. **Testes** por tela: gerente A não enxerga dado do gerente B, nem forjando parâmetro.

---

## Decisões pendentes (responder antes da Fase 2)

- **D1. "Usuários" para o Administrador?** `SystemUserForm` permite atribuir grupos (inclusive
  Master). Recomendação: Administrador **sem** `SystemUserList/Form`; usuários de gerente/vendedor
  já nascem pelos forms `GerenteForm`/`VendedorForm`. Se precisar resetar senha/ativar, criar tela
  própria enxuta depois.
- **D2. Quem cria administradores?** Recomendação: só o Master (pela tela de Usuários do Adianti).
- **D3. Telas do gerente.** Proposta: Cadastros › Vendedor (só os dele; sem mudar área/gerente);
  Operacional › Consulta Vendas, Premiações, Listagem de Bilhetes, Mapa de Apostas;
  Relatórios › todos os "Movimento/Vendas por..." e Geral Comissão/Caixa/Financeiro filtrados.
  **Fora:** JB/Lotinha/Quininha/Seninha (extrações, modalidades, resultados), Configurações,
  Apuração, Descarrego, Sorteios Abertos, Terminal, Área, Gerente. Hoje o grupo tem
  `AreaExtracaoList` — manter ou tirar?
- **D4. `Template - Users`**: manter mensagens/drive/wiki/posts/notificações do template para todos
  ou enxugar para perfil + `WelcomeView`? Remover "Common pages" do `menu.xml`.
- **D5.** Escopo do gerente calculado no login (relogin após mudar carteira) ou a cada requisição?
  Recomendação: a cada requisição para `vendedorIds()` (uma query curta), evita dado velho.
- **D6.** Gerente pode cadastrar vendedor novo? Se sim, `area_id`/`coletor_id` forçados ao dele.

### Respostas (2026-12-05)

- **D1/D2:** o Administrador **tem** a tela de Usuários e cria administradores, gerentes e
  vendedores. Não vê nem altera usuários Master. O Master vê todas as telas e pode tudo.
  (Recomendações originais descartadas.) Feito com tela própria (`UsuarioList`/`UsuarioForm` +
  `GestaoUsuarios`), não com a `SystemUserForm` do template, que atribui programas soltos e
  qualquer grupo.
- **D3:** o Gerente acessa:
  - Cadastros › Gerente: só o próprio registro; não muda a área, mas muda login e senha.
  - Cadastros › Vendedor: só os vendedores dele.
  - Terminal (list e form): só os terminais dos vendedores dele.
  - JB › Extração, JB › Modalidade, JB › Resultado, e as telas de Lotinha, Quininha e Seninha:
    **somente leitura** (proposta aceita: são cadastros da banca inteira).
  - Operacional e Relatórios: só dados da área dele.
  - Configurações: não (só Administrador).
- **D4:** telas do template (mensagens, drive, wiki, posts, notificações) desativadas para os
  outros perfis; ficam só para o Master. `Template - Users` fica com tela inicial e perfil.
- **D5:** recalcular a cada requisição.
- **D6:** sim, mas só na área dele.
- **Várias áreas por gerente:** sim, com área exclusiva (no máximo um gerente por área), em
  `cfg_coletor_area`. No conflito do banco de dev (dois gerentes na área 1) ficou o
  `Helder Gerente`; a migration usa a regra geral "fica o de menor `coletor_id`".
- **Observação do usuário:** faltava a lista de Parâmetros do Sistema (`ParametrosSistemaList`).

A seção "Escopo de dados do gerente" acima é a proposta original; o que valeu está em
[permissoes.md](../../design-docs/permissoes.md) (escopo por área via `cfg_coletor_area`, sem
`outras_areas`).

---

## Critérios de aceite

- [x] Fase 0: REST não executa classes fora de uma allowlist; teste prova que JWT de vendedor não
      chama métodos estáticos de classes de tela (ex.: `AreaExtracaoList::onToggleStatus`).
- [x] Login `admin` (Master) vê todos os menus, inclusive Administração e Logs.
- [x] Usuário do grupo Administrador vê todos os menus de negócio e **não** vê Administração nem
      Logs; abrir `engine.php?class=SystemProgramList` (e cada `System*` restrito) dá "Permission denied".
- [x] Configurações › Parâmetros (Master e Administrador) mostra só dados da banca, mensagens,
      Milhar Brinde e `qtde_num_mi/ci/mci`. Administração › Parâmetros do Sistema mostra o resto e
      só o Master abre; `engine.php?class=ParametrosSistemaForm` com Administrador dá "Permission
      denied". Salvar uma tela não altera os campos da outra, nem com POST forjado.
- [x] Gerente vê só os menus de D3; telas fora de D3 dão "Permission denied" por URL.
- [x] Gerente: combos, listas e relatórios trazem só áreas/vendedores do escopo; parâmetro forjado
      (`area_id`/`vendedor_id`/`key` de outro gerente) não vaza nem altera dado — teste por tela.
- [x] Usuário no grupo Gerente sem `cad_coletor` ativo vê lista vazia.
- [x] Migration idempotente aplicada em `applications` e `teste`; registrada em `schema-banco.md`.
- [x] Toda classe nova de tela nasce cadastrada (checklist em `ARCHITECTURE.md`).
- [x] `docs/design-docs/` ganha `permissoes.md` (resumo da Parte 1 + perfis); `tech-debt.md` e
      `comparativo-allsystem-zooloo.md` (linha "Restrição por perfil") atualizados.
- [x] `composer check` verde.
- [x] Teste manual no navegador com os 3 logins (Fase 4, passo 4): coberto pelo smoke HTTP (curl); plano dado como concluído pelo usuário em 2026-12-05.

## Passos

### Fase 0 — Fechar o REST (segurança, independente do resto)

`rest.php` aceita qualquer `class`/`method` com JWT válido e chama `call_user_func([$class, $method])`.
Métodos de instância (`AdiantiRecordService::store` etc.) quebram em PHP 8 ao serem chamados
estaticamente, mas **qualquer método `public static` de qualquer classe** roda com o JWT de um
vendedor do app — ex.: `AreaExtracaoList::onToggleStatus` (liga/desliga extração da área, grava no
banco) sem passar por `system_program`. A verificar com teste antes de corrigir.

1. Allowlist explícita de classes REST em `rest.php` (os `*RestService` usados pelo app, conferir
   em `docs/references/api-contract.md`); resto → 404.
2. Remover `SystemUserRestService`/`SystemUserGroupRestService` da allowlist (ou apagar, se o app
   não usa — conferir em `../app-zooloo`).
3. Teste em `tests/rest-endpoints-contract.test.php` cobrindo a recusa.

### Fase 1 — Grupos e programas (migration)

`app/migrations/2026-11-29_perfis_acesso.sql` (idempotente):

1. `UPDATE system_group SET name='Master' WHERE id=1`.
2. `INSERT system_group (6,'Administrador')` se não existir.
3. Grupo 6 recebe todos os programas que **não** começam com `System` nem são `CommonPage` nem
   estão na lista de negócio só do Master (`ParametrosSistemaForm`)
   (`SELECT id FROM system_program WHERE controller NOT LIKE 'System%' AND controller NOT IN ('CommonPage', 'ParametrosSistemaForm')`).
   Se o programa já estiver no grupo 6 (migration rodada antes), apagar o vínculo.
4. Grupo 1 recebe **todos** os programas (garante que nada novo fica de fora).
5. Grupo 4 recebe os programas de D3 (lista explícita por `controller`).
6. Apagar grupo 3 e seus vínculos; tirar `admin` dele.
7. Cadastrar classes secundárias que faltam (`VendedorAdvancedForm`, formulários de
   lotinha/quininha/seninha que não aparecem na lista, etc. — levantar com
   `grep -rhoE "(loadPage|TAction|TDataGridAction)\(\[?'[A-Za-z]+" app/control` × `system_program`).
8. Constantes `MASTER_GROUP_ID`, `ADMIN_GROUP_ID` em `SystemGroup`.
9. Teste de integração: para cada perfil, `SystemUser::getPrograms()` contém/não contém as classes
   esperadas (sobretudo: grupo 6 sem nenhum `System*` restrito).

### Fase 1b — Parâmetros × Parâmetros do Sistema

Divisão descrita em "Parâmetros divididos em duas telas" (Parte 2). Independente das Fases 2 e 3;
depende da Fase 1 (grupos 1 e 6).

1. **Testes (falham primeiro)** em `tests/integration/parametros-form.test.php`:
   - `ParametrosForm` não tem os campos do sistema (`ativo_*`, `sena_inc_*`, `quina_inc_*`,
     `limite_extracao`, `*_milharpremiada`, `coleta_data_inicio`, `app_*`) e `ParametrosSistemaForm`
     não tem os da banca;
   - salvar a tela da banca não muda nenhuma coluna do sistema, e vice-versa (gravar valores
     conhecidos, salvar a outra tela, reler a linha);
   - as validações atuais continuam cada uma na sua tela: `qtde_num_*` de 4/3/4 a 10 na banca;
     versão mínima ≤ atual e numéricas na do sistema;
   - nenhuma das duas cria uma segunda linha em `cfg_parametros`.
2. **`ParametrosForm`**: título "Parâmetros" (hoje é "Parâmetros do Sistema", que passa a ser o da tela nova), só os campos da banca, validação de
   `qtde_num_*` mantida. `ParametrosList` já mostra só campos da banca; não muda.
3. **`ParametrosSistemaForm`** (nova, `app/control/parametros/`): mesmo padrão de
   `ParametrosForm` (`BootstrapFormBuilder`, painel lateral, `onEdit` carrega a única linha),
   campos do sistema agrupados (Jogos ligados, Quininha/Seninha, Milhar Premiada, Coleta, App) e
   as validações de versão do app que hoje estão no `ParametrosForm`. Abre direto no `onEdit`, sem
   lista (`ParametrosSistemaForm#method=onEdit` no menu). Se não existir linha em
   `cfg_parametros`, avisa "Cadastre os Parâmetros primeiro (Configurações › Parâmetros)." e não cria (a banca é que
   cria a linha, com `nome_banca` obrigatório).
4. **Gravação parcial nas duas telas**: carregar a linha existente (`new Parametros($id)`),
   copiar só os campos da própria tela (lista de campos em constante da classe) e dar `store()`.
   Nunca `fromArray` do POST inteiro: um campo forjado no POST da tela da banca não pode mudar
   `ativo_jb` nem `app_versao_minima`.
5. **Menu** (`menu.xml`, dentro de `_t{Administration}`, depois de `_t{Preferences}`):

   ```xml
              <menuitem label='Parâmetros do Sistema'>
                  <icon>fas:cogs fa-fw</icon>
                  <action>ParametrosSistemaForm#method=onEdit</action>
              </menuitem>
   ```

6. **Permissão**: na migration da Fase 1 (ou em `2026-11-29_perfis_acesso.sql`, se ainda não
   aplicada), cadastrar `ParametrosSistemaForm` em `system_program` e ligar só ao grupo 1. Teste
   da Fase 1 (passo 9) ganha: grupo 6 não contém `ParametrosSistemaForm`; grupo 1 contém.
7. **Docs**: `schema-banco.md` (nota em `cfg_parametros`: quais colunas cada tela edita) e o
   checklist do `ARCHITECTURE.md` ("coluna nova em `cfg_parametros`: decidir a tela").

### Fase 2 — `EscopoAcesso`

1. TDD: testes unitários (banco `teste`) para gerente com/sem `outras_areas`, gerente inativo,
   usuário em Admin+Gerente (Admin vence), usuário sem cadastro.
2. Implementar e chamar em `loadSessionVars` (e no fluxo JWT, se o painel um dia usar).
3. Extrair a query de carteira de `Coleta::pontos()` para reaproveitar (uma fonte só).

### Fase 3 — Aplicar escopo nas telas de D3

Uma tela por vez, cada uma com teste de vazamento:

- `VendedorList` / `VendedorForm` / `VendedorAdvancedForm` (`exigirVendedor` em edit/save;
  gerente não altera `area_id`/`coletor_id` fora do escopo).
- `ConsultaVendasList`, `PremiacaoList`, `BilheteList`, `MapaApostasList`.
- `MovimentoVendasModalidadeList`, `MovimentoVendasVendedorList`, `MovimentoVendasExtracaoList`,
  `MovimentoExtracaoList`, `GeralComissaoList`, `GeralCaixaJbList`, `GeralFinanceiroList`.
- Métodos estáticos/ajax dessas classes que recebem id (detalhe de bilhete, pagar prêmio etc.).

### Fase 4 — Limpeza e docs

1. `menu.xml`: remover "Common pages".
2. `docs/design-docs/permissoes.md`, link no `AGENTS.md`, checklist "tela nova = cadastrar em
   `system_program` + grupo 1 e 6 (+4 se for de gerente)" no `ARCHITECTURE.md`.
3. Atualizar `comparativo-allsystem-zooloo.md`, `tech-debt.md`.
4. Teste manual com os 3 logins (Master, Administrador, Gerente) no navegador.

## Riscos

- Classe esquecida no `system_program` = "Permission denied" para Administrador em produção.
  Mitigação: passo 1.7 + teste que compara classes referenciadas no `menu.xml` com os programas
  do grupo 6.
- Sessões abertas mantêm permissões antigas até relogin; avisar os usuários no deploy.
- `system_user_area` (legado) segue sem uso; não misturar com `cfg_coletor_area`. Decidir se apaga
  (registrar em `tech-debt.md`).

## Log de progresso

- 2026-11-29: análise do mecanismo de permissão e plano criado. Achado de segurança no REST
  (Fase 0).
- 2026-12-03: Fase 1b acrescentada. A tela de Parâmetros fica com os dados da banca
  (identificação, mensagens, Milhar Brinde e quantidades de MI/CI/MCI). Os outros campos (jogos
  ligados, regras de Quininha/Seninha, Milhar Premiada, coleta e versão do app) vão para
  Administração › Parâmetros do Sistema, só do Master.
- 2026-12-05: **Fase 0 concluída.** `RestEndpoints::MAPA` (`app/service/rest/RestEndpoints.php`)
  é a allowlist classe/método do `rest.php`; o resto responde 404. Ficaram de fora
  `SystemUser*RestService`, `VendasJbRestService` (vazamento já listado no tech-debt),
  `ApplicationAuthenticationRestService::getToken` e helpers públicos
  (`ModalidadeRestService::jogoDesligado`). Os `SystemUser*RestService` não foram apagados (tech-debt).
- 2026-12-05: **Fase 1 (sem o passo 5) concluída.** `2026-11-29_perfis_acesso.sql` aplicada em
  `applications` e `teste`; constantes `MASTER_GROUP_ID`/`ADMIN_GROUP_ID`; teste
  `tests/integration/perfis-acesso.test.php` (inclui toda ação do `menu.xml` nos grupos certos).
  Extra: `AreaList`/`AreaForm` saíram do `Template - Users` (davam tela de negócio a qualquer
  logado do grupo 2). Passo 5 (programas do Gerente) aguarda D3. Passo 7: nenhuma classe
  secundária faltando de fato; `VendedorAdvancedForm` não existe e `GradeComissao*` são órfãs (tech-debt).
- 2026-12-05: **Fase 1b concluída.** `ParametrosSistemaForm` nova (menu Administração, só Master);
  `ParametrosForm` só com dados da banca. Gravação parcial por `Parametros::gravarCampos` (só as
  colunas de `CAMPOS`, sempre na linha existente; id do POST ignorado). Teste
  `tests/integration/parametros-form.test.php`. Para rodar os testes, foram aplicadas nos bancos
  locais as migrations `2026-12-02_cfg_parametros_app_versao` e `2026-12-04_pagamento_premio`, que
  estavam pendentes, e reaplicada `2026-12-01_modalidade_qtd_dezenas_grade` no `teste` (Lotinha
  tinha voltado a 80).
- 2026-12-05: **Decisões D1–D6 respondidas** (ver "Respostas") e **Fases 1 (passo 5), 2, 3 e 4
  (menos o teste manual no navegador) concluídas.**
  - Grupo Gerente com a lista de D3; `Template - Users` só com tela inicial e perfil; Administrador
    ganha tela inicial, perfil e Configurações › Usuários (`UsuarioList`/`UsuarioForm`,
    `GestaoUsuarios`): não vê nem altera usuário Master, atribui só Administrador/Gerente/Vendedor.
  - `ParametrosSistemaList` (pedido do usuário); o menu abre a lista.
  - Várias áreas por gerente com área exclusiva: migration `2026-12-05_gerente_areas.sql`,
    `Gerente::gravarAreas`, campo Áreas no `GerenteForm`. A carteira da coleta
    (`Coleta::pontos`) passa a ser "vendedores das áreas do gerente"; `outras_areas` saiu de uso.
  - `EscopoAcesso` (por requisição) aplicado em Gerente, Vendedor, Terminal, nas 7 telas do
    Operacional e nos 7 relatórios (consulta, combos e métodos por id). JB/Lotinha/Quininha/
    Seninha, Sorteios Abertos e Descarrego ficam somente leitura para o gerente.
  - Achado de segurança: `TStandardList` herda `onInlineEdit` e `Delete` públicos (gravar qualquer
    campo/excluir qualquer registro pela URL). Agora `onInlineEdit` só para o Master e as exclusões
    herdadas são negadas ao gerente (`EscopoAcesso::metodoLiberado`, chamado por
    `SystemPermission`); `UsuarioList`, `ParametrosList` e `ParametrosSistemaList` sobrescrevem
    `Delete`.
  - `NavbarPorPermissao` esconde os atalhos do template que o perfil não abre.
  - Menu: "Common pages" removido; Configurações › Usuários.
  - Testes: `tests/integration/escopo-gerente.test.php`, `usuarios-admin.test.php`,
    `perfis-acesso.test.php` (listas exatas por grupo) e `coleta.test.php` (carteira por área).
    Smoke HTTP com três usuários temporários (Master, Administrador, Gerente) no banco de dev:
    menus certos, telas fora do perfil e métodos de escrita negados com "Permissão negada".
  - Doc: `docs/design-docs/permissoes.md` (com tutorial para criar um perfil novo).

- 2026-12-05: Plano marcado como concluído a pedido do usuário. O teste manual no navegador ficou
  coberto pelo smoke HTTP com os três perfis.
