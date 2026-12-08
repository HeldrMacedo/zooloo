---
created: 2026-12-07
status: em-andamento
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
[2026-12-07-auditoria-correcoes-rapidas](2026-12-07-auditoria-correcoes-rapidas.md). O usuário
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
4. **Exclusão de vendedor sai do código.** A ação já está sem botão; o método público continua
   alcançável pela URL, inclusive pelo Gerente. Apagar o `onDelete` (o legado não exclui
   vendedor; confirmar em `VendedorService.java`).

## Critérios de aceite

- [ ] Gerente desativado não aparece como dono da área: vendedor novo da área não herda ele, e a
      área pode ser dada a outro gerente. Reativar devolve só as áreas livres.
- [ ] Excluir gerente nunca mostra erro de FK; sem vínculo apaga também o usuário.
- [ ] Criar ou editar vendedor/gerente com login já usado (inclusive com outra caixa) é recusado;
      `system_users` tem índice único em `lower(login)`.
- [ ] `VendedorList::onDelete` não existe; a URL devolve erro de método.
- [ ] Salvar vendedor preserva os outros grupos do usuário.
- [ ] Ativar/desativar gerente e vendedor copia o estado do cadastro para `system_users.active` e não
      quebra com `usuario_id` nulo.
- [ ] Login gravado em minúsculas; senha de 3 a 16 caracteres nos forms de vendedor e gerente.
- [ ] `tech-debt.md` sem os itens resolvidos (`clearParts`); `composer check` verde.

## Tarefas

### 1. Gerente inativo solta as áreas (MÉDIA)

**Arquivos:** `app/control/gerente/GerenteList.php:269-293` (`onTurnOnOff`),
`app/model/entities/Gerente.php` (método novo); teste em
`tests/integration/escopo-gerente.test.php` (reusar `eg_com_fixture`).

- [ ] Teste (falha hoje): desativar o gerente da fixture; conferir `Gerente::daArea(<área dele>)`
      nulo e que `Gerente::gravarAreas(<outro gerente>, [<área>])` passa. Reativar o primeiro e
      conferir que ele não recupera a área já dada.
- [ ] `Gerente::desativar(int $coletor_id)`: `UPDATE cad_coletor SET ativo = 'N'` e
      `UPDATE cfg_coletor_area SET ativo = false WHERE coletor_id = ?`.
- [ ] `Gerente::reativar(int $coletor_id): array`: `ativo = 'S'` e reativa só as linhas cuja área
      não tem outro gerente ativo (mesma condição de `areasDisponiveis`); devolve as áreas que
      ficaram de fora para a mensagem. Atualizar `cad_coletor.area_id` se a principal saiu.
- [ ] `onTurnOnOff` usa os dois métodos (tarefa 5 cuida do `user->active`).

### 2. Excluir gerente (MÉDIA)

**Arquivos:** `GerenteList.php` (o `onDelete` herdado; sobrescrever), `Gerente.php`.

- [ ] Ler `ColetorService.java:70-95` e registrar no log deste plano o que o legado faz.
- [ ] Teste: gerente sem vendedor é excluído com usuário e áreas; gerente com vendedor recebe a
      mensagem de negócio e nada muda.
- [ ] Implementar `onDelete`/`Delete` próprio: checar `cad_vendedor.coletor_id` e `mov_jb.coletor_id`;
      sem vínculo, apagar `cfg_coletor_area`, `cad_coletor`, `system_user_group` e `system_users`
      na mesma transação.

### 3. Login único e normalizado (MÉDIA e BAIXA)

**Arquivos:** `VendedorForm.php:294-301`, `GerenteForm.php` (mesmo trecho), migration
`app/migrations/2026-12-07_system_users_login_unico.sql`.

- [ ] Migration: abortar com a lista se houver `lower(login)` duplicado; senão
      `CREATE UNIQUE INDEX IF NOT EXISTS uq_system_users_login ON system_users (lower(login))`.
      Aplicar em `applications` e `teste`; registrar em `schema-banco.md`.
- [ ] Teste: editar o vendedor A com o login do vendedor B (em maiúsculas) é recusado com "Já
      existe um usuário com este login"; criar com `'Fulano'` grava `'fulano'`.
- [ ] Nos dois forms: `$data->login = mb_strtolower(trim($data->login))`; checar duplicidade na
      criação e na edição (`WHERE lower(login) = :l AND id <> :id`); senha nova com
      `mb_strlen` entre 3 e 16.
- [ ] Conferir se o login do app (`ApplicationAuthenticationRestService`) compara login sem caixa;
      se comparar exato, normalizar lá também e avisar o app
      (`../app-zooloo/docs/references/backend-zooloo.md`).

### 4. Vendedor: `onDelete` e grupos (MÉDIA e BAIXA)

**Arquivos:** `app/control/vendedor/VendedorList.php:218,404-430`, `VendedorForm.php:333-335`.

- [ ] Confirmar no legado que vendedor não é excluído; apagar `VendedorList::onDelete` (e o
      `Delete` herdado, se existir, com o padrão de `EscopoAcesso::METODOS_EXCLUSAO_HERDADOS`).
- [ ] Teste: usuário com grupos Vendedor e outro grupo; salvar o vendedor mantém os dois.
- [ ] Trocar `clearParts()` + `addSystemUserGroup` pelo padrão do `GerenteForm` (só acrescenta o
      grupo Vendedor se faltar). Tirar o item de `tech-debt.md`.

### 5. Ativar/desativar copia o estado (BAIXA)

**Arquivos:** `GerenteList.php:279-281`, `VendedorList.php` (`onTurnOnOff`).

- [ ] Teste: com `system_users.active = 'Y'` e cadastro `'S'` divergentes por SQL, desativar deixa
      os dois em `'N'`; com `usuario_id` nulo, desativar não quebra.
- [ ] Trocar a inversão por cópia: `$user->active = $cadastro->ativo === 'S' ? 'Y' : 'N'`, só se
      `usuario_id` não for nulo.

### 6. Docs

- [ ] `docs/design-docs/permissoes.md`: desativar gerente solta as áreas.
- [ ] Comparativo e auditoria: marcar os itens de Cadastros e os BAIXA de usuário.
- [ ] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
