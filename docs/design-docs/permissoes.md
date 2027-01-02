# Perfis e permissões do painel web

Como o painel decide **quais telas** cada usuário abre e **quais dados** ele vê. Vale para o painel
(`index.php`/`engine.php`). O REST do app tem regra própria: `RestEndpoints::MAPA` (ver
[api-contract.md](../references/api-contract.md)).

Plano que criou isto: [2026-11-29-perfis-master-admin-gerente.md](../exec-plans/completed/2026-11-29-perfis-master-admin-gerente.md).

## Perfis

| Perfil | Grupo (`system_group`) | Telas | Dados |
|---|---|---|---|
| **Master** | 1 `Master` | Todas, inclusive as do framework (Administração, Logs, mensagens, drive, wiki) | Todos |
| **Administrador** | 6 `Administrador` | Todas as de negócio, mais Configurações › Usuários. Nenhuma do framework, nem Parâmetros do Sistema | Todos |
| **Gerente** | 4 `Gerente` | Cadastros (Gerente, Vendedor, Terminal), JB/Lotinha/Quininha/Seninha (só consulta), Operacional, Relatórios | Só as áreas dele |
| **Vendedor** | 5 `Vendedor` | Usa o app, não o painel. `EscopoAcesso::TELAS_VENDEDOR` recusa o resto no servidor, mesmo que o grupo receba a tela | Escopo do REST |

`Template - Users` (2) ficou só com a tela inicial e o perfil. Usuário em mais de um grupo soma as
telas; para os dados vale o perfil mais alto (Master > Administrador > Gerente).

Constantes: `SystemGroup::MASTER_GROUP_ID`, `ADMIN_GROUP_ID`, `GERENTE_GROUP_ID`, `VENDEDOR_GROUP_ID`.

## Camada 1: telas (Adianti)

- Cada classe de tela é uma linha em `system_program` (`controller` = nome da classe). Forms e
  janelas abertos por botão também precisam estar lá.
- `system_group_program` diz quais classes cada grupo abre. O login grava a soma em sessão
  (`programs`): **mudou grupo ou programa, o usuário precisa entrar de novo**.
- Toda requisição passa por `SystemPermission::checkPermission(classe, método)`. O menu
  (`menu.xml`) esconde o item sem permissão e o botão de ação sem permissão fica desabilitado.
- Liberar a classe libera todos os métodos públicos dela. Por isso existem as regras da camada 2.

Quem dá os programas aos grupos é a migration `app/migrations/2026-11-29_perfis_acesso.sql`
(idempotente): Master recebe tudo; Administrador recebe tudo que não começa com `System`, mais as
telas básicas, menos a lista de exclusivos do Master; Gerente recebe uma lista explícita.
Telas criadas depois entram por migration própria, por exemplo Configurações › Vendedor Comissão
Modalidade (`VendedorModComissaoList`/`Form`, grupos 1 e 6) em
`2026-12-07_vendedor_mod_comissao.sql`. Comissão e cotação são só de Master e Administrador.
Relatórios › Coleta (`ColetaList`, grupos 1, 4 e 6) entrou em `2026-12-26_coleta_ponto_e_painel.sql`.
Meios de pagamento (`MeioPagamentoList`) e Cobranças Pix (`CobrancaPixList`), grupos 1 e 6, entraram em
`2026-12-26_meio_pagamento_pix.sql`. Avisos ao vendedor (`CircularList`), grupos 1 e 6, entrou em
`2026-12-27_circulares.sql`. Marcar estorno também confere o perfil no servidor (`CobrancaPix::podeEstornar`).
Site › Carteira do site (`SiteCarteiraList`), grupos 1 e 6, entrou em `2026-12-31_site_carteira.sql`. Cada ação confere o perfil no
servidor (`OperadorSite::exigir`) e só aceita o formulário aberto pela própria tela.
As outras telas do menu Site entraram em `2027-01-01_site_painel.sql`, para os mesmos grupos: Usuários (`SiteUsuarioList`/`View`),
Ajustes de saldo (`SiteAjusteList`), Suporte (`SiteSuporteList`/`View`), Saúde (`SiteSaudeView`), Parâmetros (`SiteParametroForm`) e
Auditoria (`SiteAuditoriaList`). Duas ações vão além do perfil: abrir o site ou os depósitos é só do Master (fechar, dos dois), e quem
pediu um ajuste de saldo não o aprova, nem sendo Master. Comunidade (`SiteComunidadeList`, `SitePalpiteiroView`) e Ranking da semana (`SiteRankingList`)
entraram em `2027-01-02_site_comunidade.sql`, para os mesmos grupos; prêmio em créditos nos Parâmetros também é só do Master. Jogos gráficos (`SiteJogoList`, `SiteJogoForm`) entrou em
`2027-01-04_site_jogos_graficos.sql`, para os mesmos grupos. `site-painel.test.php` percorre todas as classes de `app/control/site/`.
O alerta do site aparece em qualquer tela do painel para os dois perfis (bloco `SITE` do `layout.html`, por `RodapePorPerfil`). O aviso no
sino vai só ao Master, o único perfil que abre `SystemNotificationList`.

## Camada 2: métodos (`EscopoAcesso::metodoLiberado`)

`SystemPermission::checkPermission` também consulta `EscopoAcesso::metodoLiberado`
(`app/service/auth/EscopoAcesso.php`):

- `onInlineEdit` (herdado de `TStandardList`) é negado a todos, menos ao Master. Ele grava qualquer
  campo de qualquer registro pela URL, e nenhuma tela de negócio usa edição inline.
- Para o Gerente, `Delete`, `deleteCollection` e `onDeleteCollection` herdados são negados (eles
  excluem por `key` sem olhar a área).
- Para o Gerente, as classes de `EscopoAcesso::SOMENTE_LEITURA_GERENTE` só aceitam os métodos de
  `METODOS_LEITURA` (`onReload`, `onSearch`, `show`...). São os cadastros da banca inteira (extração,
  modalidade, resultado de cada jogo), a alteração de data do sorteio, o processamento de
  descarrego e a lista de gerentes.

- Corrigir o resultado de sorteio encerrado (`onCorrigir`/`onConfirmCorrigir` dos `*ResultadoForm`)
  é só de Master e Administrador: `ResultadoCorrecao` confere `EscopoAcesso::perfil()` no servidor,
  mesmo que o form seja liberado para outro grupo.
- Cancelar bilhete instantâneo (`ConsultaVendasList::onConfirmarCancelamento`) também:
  `CancelamentoPainel` confere o perfil no servidor.

## Camada 3: dados do Gerente (`EscopoAcesso`)

O Adianti não sabe de quem é cada registro. O escopo do Gerente é:

- **Áreas do gerente** = `cfg_coletor_area` ativas do `cad_coletor` ativo ligado ao usuário. Um
  gerente tem várias áreas; uma área tem no máximo um gerente (índice
  `uq_coletor_area_area_ativa` e `Gerente::gravarAreas`).
- **Vendedores do gerente** = vendedores dessas áreas. `cad_vendedor.coletor_id` segue o gerente
  da área.
- **Desativar gerente solta as áreas** (`Gerente::desativar`, como o legado): os vínculos ficam
  inativos, a área pode ir para outro gerente e vendedor novo nela não herda o inativo. Reativar
  (`Gerente::reativar`) devolve só as áreas que continuam livres; as outras são informadas na
  mensagem. O usuário do sistema copia o estado do cadastro.
- **Excluir gerente** (`Gerente::excluir`) só sem vendedor nem movimento; com vínculo a mensagem
  manda desativar. Apaga áreas e usuário; usuário com outro grupo (ex.: Administrador) fica e
  perde só o grupo Gerente.
- **Vendedor não é excluído**, nem pelo Administrador: o histórico alimenta os relatórios.
  `VendedorList` bloqueia `onDelete` e os `Delete` herdados; para tirar o acesso, desativar.
- **Reabrir o dia** (`VendedorList` › Reabrir dia, `FechamentoReabertura`): só Master e Administrador; o gerente
  não vê a ação e a chamada direta é recusada.
- Usuário no grupo Gerente sem `cad_coletor` ativo vê nada, nunca tudo.
- Recalculado a cada requisição (cache só da requisição): mudar as áreas vale na hora, sem relogin.
- A carteira da coleta no app (`Coleta::pontos`) usa a mesma regra.
- **Início e saldo inicial da coleta** (`VendedorForm`): só Master e Administrador. Para os outros o campo não existe no
  formulário e o POST é ignorado. `VendedorList::onInlineEdit` é bloqueado também para o Master, porque gravaria sem log.

API (`null` = sem restrição):

```php
EscopoAcesso::perfil();               // 'master' | 'admin' | 'gerente' | 'vendedor' | 'outro'
EscopoAcesso::restrito();             // true para o gerente
EscopoAcesso::areaIds();              // int[] | null
EscopoAcesso::vendedorIds();          // int[] | null
EscopoAcesso::coletorId();            // coletor do gerente logado
EscopoAcesso::condicaoArea('mb.area_id', $params);   // "mb.area_id IN (:escopo_0)" | "1 = 0" | null
EscopoAcesso::criteriaArea();         // TCriteria para TDBCombo de Area | null
EscopoAcesso::criteriaVendedor();     // idem para Vendedor
EscopoAcesso::aplicarArea($criteria); // acrescenta o filtro num TCriteria (TStandardList::setCriteria)
EscopoAcesso::exigirArea($id);        // lança "Registro fora da sua área."
EscopoAcesso::exigirVendedor($id);
```

Onde aplicar, sempre em todas as camadas:

1. **Consulta** da listagem/relatório: o filtro entra sempre no `WHERE`, qualquer que seja o filtro
   enviado (inclusive busca por NSU).
2. **Combos** de área e vendedor (só conforto: a consulta já filtra).
3. **Métodos que recebem id** (`onEdit`, `onSave`, `onView`, `onPagar`, ações por `key`):
   `exigirArea`/`exigirVendedor` antes de ler ou gravar. Na gravação, conferir também o valor
   novo (o gerente não pode mover um vendedor para área de outro).

O que cada tela do gerente faz:

| Tela | Regra |
|---|---|
| `GerenteList` / `GerenteForm` | Só o próprio cadastro; grava só login e senha (nome, ativo e áreas do POST são ignorados) |
| `VendedorList` / `VendedorForm` | Só vendedores das áreas dele; cria e edita só nas áreas dele; o gerente do vendedor é sempre o da área |
| `TerminalList` / `TerminalForm` | Só terminais de vendedores dele |
| JB (inclusive JB > Instantânea), Lotinha, Quininha, Seninha (listas) | Somente leitura |
| Operacional e Relatórios | Consulta filtrada pelas áreas; `PremiacaoList` paga só prêmio da área; `DescarregoList` e `VendasPorSorteioList` somente leitura |

## Configurações › Usuários (`UsuarioList` / `UsuarioForm`)

Tela do Administrador (o Master também abre). Regras em `GestaoUsuarios`
(`app/service/auth/GestaoUsuarios.php`):

- O Administrador não vê nem altera usuários do grupo Master (id forjado responde "Usuário não
  encontrado").
- Atribui só os perfis Administrador, Gerente e Vendedor (o Master também atribui Master). Perfil
  fora da lista no POST é recusado.
- Troca só esses grupos; os outros grupos, unidades, programas e roles ficam como estão.
- Sem excluir e sem edição inline; desativar tira o acesso.
- Login único sem diferenciar maiúsculas e gravado em minúsculas (`GestaoUsuarios::normalizarLogin`
  e `exigirLoginLivre`, índice `uq_system_users_login`), aqui e em `GerenteForm`/`VendedorForm`.
  O login do painel e do app também não diferencia maiúsculas (`SystemUser::newFromLogin`).
- Gerente e vendedor com área e carteira continuam nascendo em `GerenteForm`/`VendedorForm`.

A tela do template (Administração › Usuários, `SystemUserList`) é só do Master: ela atribui
programas soltos e qualquer grupo.

## Barra superior e rodapé

`NavbarPorPermissao` (`app/lib/util/`) esconde o sino de notificações de quem não abre a tela. Sem
isso o ícone aparecia para todos e o clique dava "Permissão negada". Mensagens, documentos, contatos,
manuais, notícias e suporte ficam no menu Administração, com a permissão de cada tela (hoje, só Master).

`RodapePorPerfil` (`app/lib/util/`) monta o rodapé: o Master vê a unidade e as ferramentas técnicas
(Trace, DB, PHP, Framework, Sistema); o Administrador, só a unidade; os demais, nada. O que o perfil
não pode ver é retirado do HTML, não escondido. Vale pelo perfil, não pelo login `admin`.

## Tutorial: criar um perfil novo (exemplo: Financeiro)

Foi assim que os perfis Administrador e Gerente foram criados. Suponha um **Financeiro** que vê
Relatórios e Premiações de todas as áreas e não mexe em cadastro.

**1. Decida o perfil.** Liste as telas (classes do `menu.xml`), se ele vê todas as áreas ou só
algumas e quais telas ele só consulta.

**2. Crie o grupo e os programas numa migration** (`app/migrations/AAAA-MM-DD_perfil_financeiro.sql`).
Use o id livre seguinte (7, por exemplo), ids por `MAX(id)+n` (as tabelas `system_*` não têm
sequence) e deixe idempotente, no molde do grupo 4 de `2026-11-29_perfis_acesso.sql`:

```sql
BEGIN;
INSERT INTO system_group (id, name)
SELECT 7, 'Financeiro' WHERE NOT EXISTS (SELECT 1 FROM system_group WHERE id = 7);

CREATE TEMP TABLE tmp_financeiro (controller text) ON COMMIT DROP;
INSERT INTO tmp_financeiro VALUES
    ('PremiacaoList'), ('GeralCaixaJbList'), ('GeralFinanceiroList'), ('GeralComissaoList'),
    ('WelcomeView'), ('SystemProfileView'), ('SystemProfileForm');

DELETE FROM system_group_program gp USING system_program p
WHERE gp.system_program_id = p.id AND gp.system_group_id = 7
  AND p.controller NOT IN (SELECT controller FROM tmp_financeiro);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id), 7, p.id
FROM system_program p
WHERE p.controller IN (SELECT controller FROM tmp_financeiro)
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp WHERE gp.system_group_id = 7 AND gp.system_program_id = p.id);
COMMIT;
```

Rode nos bancos `applications` e `teste` e registre em
[schema-banco.md](../references/schema-banco.md).

**3. Constante.** `const FINANCEIRO_GROUP_ID = 7;` em `app/model/admin/SystemGroup.php`.

**4. Escopo de dados.** Perfil que vê tudo não precisa de nada: `EscopoAcesso` só restringe o
Gerente. Se o perfil novo também for limitado por área, ensine `EscopoAcesso::calcular` a
reconhecê-lo (e onde buscar as áreas dele) e confira a precedência (Master > Administrador > ...).

**5. Somente leitura.** Se ele abre uma tela só para consultar (ex.: `PremiacaoList` sem pagar),
crie uma lista como `SOMENTE_LEITURA_GERENTE` para o perfil e trate em `metodoLiberado`. Outra
saída é restringir o método por role do Adianti (`system_program_method_role`), mas aí todo
usuário que pode executar precisa ter a role.

**6. Quem atribui o perfil.** Para o Administrador dar o perfil em Configurações › Usuários,
acrescente o id em `GestaoUsuarios::GRUPOS_ADMIN`. Sem isso, só o Master atribui (Administração ›
Usuários).

**7. Testes.** Em `tests/integration/perfis-acesso.test.php`, um teste com a lista exata de
programas do grupo (como `PA_GERENTE`). Se houver escopo ou somente leitura, testes como os de
`tests/integration/escopo-gerente.test.php` (dado de outra área não aparece nem com id forjado).

**8. Entrar de novo.** Quem já estava logado só vê as telas novas depois de sair e entrar.

Tela nova num perfil que já existe segue o checklist "Tela nova" do [ARCHITECTURE.md](../../ARCHITECTURE.md).

## Comissão visível ao vendedor (`exibe_comissao`)

A permissão vale na **saída** da API, na hora da resposta: com `exibe_comissao <> 'S'`,
`CaixaRestService::resumo`, `FechamentoDiaRestService::situacao`/`fechar` e `VendedorRestService::me`
devolvem `total_comissao`/`comissao` nulos (e o login, `vendedor.comissao`). O retrato gravado no
fechamento do dia e os totais não mudam quando a permissão troca. Gerente na lista de gerentes:
o filtro de área usa o vínculo ativo em `cfg_coletor_area` (principal ou secundária), não a área
principal de `cad_coletor`.
