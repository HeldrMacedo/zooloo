---
created: 2026-12-07
status: concluido
branch: fix/auditoria-cadastros
---

# Auditoria de paridade: cadastro de gerente, vendedor e usuário

## Objetivo

Corrigir os itens de Cadastros (MÉDIA) e os de usuário (BAIXA) da
[auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md): gerente inativo que
continua dono das áreas, exclusão de gerente, login duplicado, `VendedorList::onDelete` público,
`clearParts()` no vendedor, ativar/desativar que inverte em vez de copiar e login/senha sem a regra
do legado.

A criação de vendedor (`treinamento`) está no plano
[2026-12-07-auditoria-correcoes-rapidas](../active/2026-12-07-auditoria-correcoes-rapidas.md). O usuário
administrativo sem restrição por área continua em `tech-debt.md`.

## Decisões

1. **Desativar gerente solta as áreas.** Igual ao legado (`ColetorService.java:89-91` filtra
   `ativo = 'S'`): ao desativar, `cfg_coletor_area.ativo = false` nas áreas dele. Ao reativar, ele
   volta só para as áreas que continuam sem gerente; as outras são informadas na mensagem.
2. **Excluir gerente segue o legado** (`ColetorService.java:77-81`): ler o legado antes de
   implementar. Sem vendedor nem movimento ligado: apaga o gerente, as áreas e o usuário. Com
   vínculo: mensagem de negócio ("Gerente tem vendedores; desative em vez de excluir"), nunca o
   erro de FK.
3. **Login é único sem diferenciar maiúsculas** e gravado em minúsculas, de 3 a 16 caracteres na
   senha, como o legado. Índice único em `lower(login)`, com a migration abortando se já houver
   duplicata.
4. **Vendedor não é excluído.** A ação já está sem botão; o método público continuava
   alcançável pela URL, inclusive pelo Gerente. O legado exclui (`VendedorService.java:78-81`),
   mas decidimos (2026-12-09) não excluir, para preservar o histórico dos relatórios: só
   desativar. `onDelete` e os `Delete` herdados ficam bloqueados para todos os perfis.

## Critérios de aceite

- [x] Gerente desativado não aparece como dono da área: vendedor novo da área não herda ele, e a
      área pode ser dada a outro gerente. Reativar devolve só as áreas livres.
- [x] Excluir gerente nunca mostra erro de FK; sem vínculo apaga também o usuário.
- [x] Criar ou editar vendedor/gerente com login já usado (inclusive com outra caixa) é recusado;
      `system_users` tem índice único em `lower(login)`.
- [x] `VendedorList` não exclui vendedor: `onDelete` e os `Delete` herdados, mesmo pela URL, só
      mandam desativar.
- [x] Salvar vendedor preserva os outros grupos do usuário.
- [x] Ativar/desativar gerente e vendedor copia o estado do cadastro para `system_users.active` e não
      quebra com `usuario_id` nulo.
- [x] Login gravado em minúsculas; senha de 3 a 16 caracteres nos forms de vendedor e gerente.
- [x] `tech-debt.md` sem os itens resolvidos (`clearParts`); `composer check` verde.

## Tarefas

### 1. Gerente inativo solta as áreas (MÉDIA)

**Arquivos:** `app/control/gerente/GerenteList.php:269-293` (`onTurnOnOff`),
`app/model/entities/Gerente.php` (método novo); teste em
`tests/integration/escopo-gerente.test.php` (reusar `eg_com_fixture`).

- [x] Teste (falha hoje): desativar o gerente da fixture; conferir `Gerente::daArea(<área dele>)`
      nulo e que `Gerente::gravarAreas(<outro gerente>, [<área>])` passa. Reativar o primeiro e
      conferir que ele não recupera a área já dada.
- [x] `Gerente::desativar(int $coletor_id)`: `UPDATE cad_coletor SET ativo = 'N'` e
      `UPDATE cfg_coletor_area SET ativo = false WHERE coletor_id = ?`.
- [x] `Gerente::reativar(int $coletor_id): array`: `ativo = 'S'` e reativa só as linhas cuja área
      não tem outro gerente ativo (mesma condição de `areasDisponiveis`); devolve as áreas que
      ficaram de fora para a mensagem. Atualizar `cad_coletor.area_id` se a principal saiu.
- [x] `onTurnOnOff` usa os dois métodos (tarefa 5 cuida do `user->active`).

### 2. Excluir gerente (MÉDIA)

**Arquivos:** `GerenteList.php` (o `onDelete` herdado; sobrescrever), `Gerente.php`.

- [x] Ler `ColetorService.java:70-95` e registrar no log deste plano o que o legado faz.
- [x] Teste: gerente sem vendedor é excluído com usuário e áreas; gerente com vendedor recebe a
      mensagem de negócio e nada muda.
- [x] Implementar `onDelete`/`Delete` próprio: checar `cad_vendedor.coletor_id` e `mov_jb.coletor_id`;
      sem vínculo, apagar `cfg_coletor_area`, `cad_coletor`, `system_user_group` e `system_users`
      na mesma transação.

### 3. Login único e normalizado (MÉDIA e BAIXA)

**Arquivos:** `VendedorForm.php:294-301`, `GerenteForm.php` (mesmo trecho), migration
`app/migrations/2026-12-07_system_users_login_unico.sql`.

- [x] Migration: abortar com a lista se houver `lower(login)` duplicado; senão
      `CREATE UNIQUE INDEX IF NOT EXISTS uq_system_users_login ON system_users (lower(login))`.
      Aplicar em `applications` e `teste`; registrar em `schema-banco.md`.
- [x] Teste: editar o vendedor A com o login do vendedor B (em maiúsculas) é recusado com "Já
      existe um usuário com este login"; criar com `'Fulano'` grava `'fulano'`.
- [x] Nos dois forms: `$data->login = mb_strtolower(trim($data->login))`; checar duplicidade na
      criação e na edição (`WHERE lower(login) = :l AND id <> :id`); senha nova com
      `mb_strlen` entre 3 e 16.
- [x] Conferir se o login do app (`ApplicationAuthenticationRestService`) compara login sem caixa;
      se comparar exato, normalizar lá também e avisar o app
      (`../app-zooloo/docs/references/backend-zooloo.md`).

### 4. Vendedor: `onDelete` e grupos (MÉDIA e BAIXA)

**Arquivos:** `app/control/vendedor/VendedorList.php:218,404-430`, `VendedorForm.php:333-335`.

- [x] Legado conferido (exclui). Por decisão, `VendedorList` bloqueia `onDelete`, `Delete`,
      `onDeleteCollection` e `deleteCollection` (padrão do `UsuarioList`); teste em
      `cadastros.test.php`.
- [x] Teste: usuário com grupos Vendedor e outro grupo; salvar o vendedor mantém os dois.
- [x] Trocar `clearParts()` + `addSystemUserGroup` pelo padrão do `GerenteForm` (só acrescenta o
      grupo Vendedor se faltar). Tirar o item de `tech-debt.md`.

### 5. Ativar/desativar copia o estado (BAIXA)

**Arquivos:** `GerenteList.php:279-281`, `VendedorList.php` (`onTurnOnOff`).

- [x] Teste: com `system_users.active = 'Y'` e cadastro `'S'` divergentes por SQL, desativar deixa
      os dois em `'N'`; com `usuario_id` nulo, desativar não quebra.
- [x] Trocar a inversão por cópia: `$user->active = $cadastro->ativo === 'S' ? 'Y' : 'N'`, só se
      `usuario_id` não for nulo.

### 6. Docs

- [x] `docs/design-docs/permissoes.md`: desativar gerente solta as áreas.
- [x] Comparativo e auditoria: marcar os itens de Cadastros e os BAIXA de usuário.
- [x] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
- 2026-12-09: legado lido. `ColetorService.delete` (77-81) apaga o usuário e o coletor, sem checar
  vínculo (o erro de FK subia cru). `VendedorService.delete` (78-81) faz o mesmo, e a lista do
  legado **mostra** o botão Excluir do vendedor (`vendedor.component.html:91-98`): a premissa da
  decisão 4 ("o legado não exclui vendedor") não se confirmou. Senha: o form do legado usa
  `minlength="3" maxlength="16"` (`ManagedUserVM` tem 4..100, mas só vale na conta própria).
- 2026-12-09: tarefas 1, 2, 3, 5 e o `clearParts` da 4 feitos, com testes em
  `tests/integration/cadastros.test.php`. Exclusão de gerente checa as FKs pelo catálogo
  (`Gerente::referencias`), para tabela nova não voltar a dar erro cru; usuário com outro grupo
  fica e perde só o grupo Gerente. Login sem caixa centralizado em `SystemUser::newFromLogin` e
  `GestaoUsuarios` (também no `UsuarioForm`, que bateria no índice novo); REST normaliza antes do
  rate limit. Migration aplicada em `applications` e `teste`. Gerente inativo salvo pelo form
  também solta as áreas (pode ficar sem nenhuma).
- 2026-12-09: criar vendedor pelo painel ainda quebra (`treinamento` NOT NULL): é do plano de
  correções rápidas; o teste de login usa edição.
- 2026-12-09: `composer check` verde (unit 204/204, integração 309/309, cobertura ok). Numa rodada
  anterior o teste concorrente de `bilhete-idempotencia` falhou uma vez com `pk_mov_jb` duplicada e
  passou nas seguintes: intermitente, sem relação com este plano. Falta decidir a tarefa 4
  (`VendedorList::onDelete`), já que o legado exclui vendedor.
- 2026-12-09: tarefa 4 decidida: vendedor não é excluído (histórico dos relatórios), só
  desativado. `VendedorList` bloqueia as exclusões. Plano concluído.
