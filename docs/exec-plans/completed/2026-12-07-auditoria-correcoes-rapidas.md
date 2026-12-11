---
created: 2026-12-07
status: concluido
branch: fix/auditoria-correcoes-rapidas
---

# Auditoria de paridade: correções rápidas

## Objetivo

Corrigir os achados pontuais da [auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md)
que cabem em um ou dois arquivos cada: ALTA 2, 3, 5 e 7, o multiplicador obrigatório nos jogos
`informar_valores_modalidade = 'N'` (MÉDIA, mesma tela do item 2) e o assert de extração que falta
no `QuininhaResultadoForm::onSave` (MÉDIA, Resultado).

Cada tarefa é independente e tem teste próprio. Ordem sugerida: a da lista.

## Critérios de aceite

- [x] Milhar Moto (jogos 34/35/36): o "Valor Palpite" grava em
      `cad_modalidade.multiplicador_colocacao_01`, volta preenchido na edição e o campo só aparece
      para esses três jogos.
- [x] Modalidade de jogo com `informar_valores_modalidade = 'N'` (MI, MC, MCI, CI, MCD, CD) salva
      sem multiplicador; jogo com `'S'` continua recusando multiplicador vazio.
- [x] Criar vendedor pelo painel grava `cad_vendedor.treinamento = 'N'` e não dá erro de NOT NULL.
- [x] `GeralCaixaJbList` filtra por área (e roda como Gerente) sem `column reference "area_id" is ambiguous`.
- [x] "Área Comissão Modalidade" sai do menu, do `system_program` e do código.
- [x] `QuininhaResultadoForm::onSave` recusa sorteio de extração que não é Quininha.
- [x] `comparativo-allsystem-zooloo.md` e a auditoria marcam os itens como resolvidos.
- [x] `composer check` verde e `composer test:integration` sem falhas novas.

## Tarefas

### 1. Valor Palpite da Milhar Moto (ALTA 2)

**Arquivos:** `app/control/modalidade/ModalidadeForm.php:50,74,131,151`;
teste em `tests/integration/modalidade-form.test.php`.

O campo se chama `multiplicadorColocacao01` e o atributo do `Modalidade` é
`multiplicador_colocacao_01`; o `fromArray` descarta o valor e o `setData` da edição não preenche.

- [x] Teste (falha hoje): dentro de `mf_com_modalidade`, pôr a modalidade no jogo 34 por SQL
      (`UPDATE cad_modalidade SET jogo_id = 34`; o `finally` do helper já devolve o jogo original;
      acrescentar `multiplicador_colocacao_01` ao `UPDATE` de restauração), salvar com
      `mf_salvar([... 'multiplicador_colocacao_01' => '2,50'])` e conferir no banco `2.50`. Depois
      `mf_editar` e conferir `$form->getField('multiplicador_colocacao_01')->getValue()`.
- [x] Renomear o campo para `multiplicador_colocacao_01` nas três ocorrências (`new TNumeric`,
      `showField`, `hideField`).
- [x] `onChangeJogo`: esconder o campo também quando o jogo escolhido não for Milhar Moto (hoje só
      esconde com `$param` vazio). Ficar assim:

      ```php
      $moto = in_array((int) ($param['jogo_id'] ?? 0),
          [Modalidade::MILHAR_MOTO_01, Modalidade::MILHAR_MOTO_02, Modalidade::MILHAR_MOTO_03], true);
      $moto ? TQuickForm::showField('form_modalidade', 'multiplicador_colocacao_01')
            : TQuickForm::hideField('form_modalidade', 'multiplicador_colocacao_01');
      if (empty($param['jogo_id'])) {
          return;
      }
      ```

- [x] `onReload`: depois do `setData`, chamar `self::onChangeJogo(['jogo_id' => $object->jogo_id])`
      para mostrar o campo na edição da Milhar Moto e aplicar o readonly dos jogos `'N'`.
- [x] Rodar o teste e a suíte de integração do form.

### 2. Multiplicador opcional nos jogos `informar_valores_modalidade = 'N'` (MÉDIA)

**Arquivos:** `ModalidadeForm.php:57,79,137-140,155-195`; teste em
`tests/integration/modalidade-form.test.php`.

O campo fica readonly e vazio nesses jogos, mas o `TRequiredValidator` continua valendo. A coluna
`cad_modalidade.multiplicador` aceita NULL.

- [x] Teste: escolher por SQL um jogo com `informar_valores_modalidade = 'N'` e sem modalidade
      (`NOT IN (SELECT jogo_id FROM cad_modalidade)`); salvar nova modalidade sem multiplicador e
      conferir que a linha existe com `multiplicador IS NULL`; apagar a linha no `finally`. Segundo
      teste: jogo `'S'` sem multiplicador continua recusado com "Multiplicador é obrigatório".
- [x] Tirar o `addValidation` do multiplicador (linha 57) e o asterisco fixo do rótulo (linha 79).
- [x] Em `onSave`, depois do bloqueio dos instantâneos, validar pelo jogo:

      ```php
      $jogo = IntJogo::find($jogo_conferido);
      if ($jogo->informar_valores_modalidade === 'N') {
          $data->multiplicador = null;
          $data->limite_descarga = null;
          $data->limite_palpite = null;
      } elseif ($data->multiplicador === null || $data->multiplicador === '') {
          throw new BusinessException('Multiplicador é obrigatório.');
      }
      ```

- [x] Confirmar no legado (`modalidade-cadastro.component.ts`) o que ele grava nesses campos para
      jogos `'N'`; se gravar outro valor que não NULL, seguir o legado.

### 3. Criar vendedor grava `treinamento` (ALTA 3)

**Arquivos:** `app/control/vendedor/VendedorForm.php:82,326`; teste novo
`tests/integration/vendedor-form.test.php`.

`cad_vendedor.treinamento` é `character(1)` NOT NULL sem default. O legado grava falso
(`VendedorService.java:46`).

- [x] Teste (falha hoje): POST no `VendedorForm::onSave` como Master (usar o padrão `eg_como`/`eg_post`
      de `tests/integration/escopo-gerente.test.php`) com nome, login único (`'int_' . uniqid()`),
      senha, `repassword` e uma área com gerente. Conferir a linha em `cad_vendedor` com
      `treinamento = 'N'` e o usuário em `system_users`. Limpar vendedor, `system_user_group` e
      usuário no `finally`.
- [x] Em `onSave`, no ramo de criação (`empty($data->vendedor_id)`), gravar
      `$object->treinamento = 'N';` antes do `store()`. Na edição, não mexer. Apagar as duas linhas
      comentadas do campo (`:82` e `:326`).

### 4. `GeralCaixaJbList` com filtro de área (ALTA 5)

**Arquivos:** `app/control/relatorio/GeralCaixaJbList.php:115-132`; teste em
`tests/integration/escopo-gerente.test.php`.

O `WHERE` usa `cancelado`, `data_hora` e `area_id` sem alias, e o `JOIN` com `cad_area` e
`cad_vendedor` deixa `area_id` ambíguo. O legado qualifica com `p.` (`GeralCaixaJbService.java:57`).

- [x] Teste (falha hoje): como Gerente da fixture, gravar o filtro em
      `TSession::setValue('GeralCaixaJbList_filter', ['data_ini' => fx_hoje(), 'data_fim' => fx_hoje(), 'area_id' => <área do gerente>])`,
      chamar `onReload` e conferir que a saída não contém `ambiguous` nem `TMessage` de erro. Repetir
      como Master com `area_id`.
- [x] Trocar para `p.cancelado = 'N'`, `DATE(p.data_hora)`, `EscopoAcesso::condicaoArea('p.area_id', $params)`
      e `p.area_id = :area_id`.

### 5. Remover "Área Comissão Modalidade" (ALTA 7)

**Arquivos:** `menu.xml:145-148`; `app/control/AreaComissaoModalidade/` (lista e form);
`app/model/entities/AreaComissaoModalidade.php`; migration nova
`app/migrations/2026-12-07_remove_area_comissao_modalidade.sql`.

Nenhuma trigger, view ou PHP lê `cfg_area_comissao_modalidade` e o legado esconde a tela
(`new-menu.component.html:185-191`). A tabela está vazia em `jb` e `applications`.

- [x] `grep -rn AreaComissaoModalidade app tests docs menu.xml` para achar todas as referências
      (inclusive migrations de perfis e testes de permissão).
- [x] Migration idempotente: `DELETE FROM system_group_program` dos programas com `controller IN
      ('AreaComissaoModalidadeList', 'AreaComissaoModalidadeForm')` e depois `DELETE FROM
      system_program` desses controllers. A tabela fica (produção pode ter linhas); registrar em
      `tech-debt.md` que ela pode ser apagada depois de conferir produção.
- [x] Remover a entrada do `menu.xml`, os dois controllers e o model.
- [x] Aplicar a migration em `applications` e `teste`; registrar em `schema-banco.md`.
- [x] Rodar `composer test` e `composer test:integration` (testes de menu e permissão).

### 6. Assert da Quininha no `onSave` (MÉDIA, Resultado)

**Arquivos:** `app/control/quininha/QuininhaResultadoForm.php:173-200`; teste novo
`tests/integration/resultado-loterias.test.php`.

Seninha (`:183`) e Lotinha (`:182`) já chamam o assert no `onSave`; a Quininha não, e um POST
forjado grava dezenas num sorteio de JB.

- [x] Teste (falha hoje): `fx_criar_extracao($pdo, ['filtro_banca' => 1])`, pegar o sorteio aberto
      (`fx_abertos`), POST no `QuininhaResultadoForm::onSave` com `sorteio_id` e
      `numeros_sorteados = '01,02,03,04,05'`; conferir que a saída tem "não pertence à Quininha" e
      que `numeros_sorteados` continua vazio. `fx_limpar_extracao` no `finally`.
- [x] Acrescentar `self::assertExtracaoQuininha($sorteio->extracao_id);` logo depois de
      `$sorteio = new MovSorteio($data->sorteio_id);`.

### 7. Docs

- [x] `comparativo-allsystem-zooloo.md`: marcar Modalidade (bind e multiplicador), Vendedor,
      Geral Caixa JB e Área Comissão Modalidade como corrigidos.
- [x] Auditoria: riscar ALTA 2, 3, 5, 7 e os dois itens MÉDIA, com a data.
- [x] `composer check` no container; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
- 2026-12-11: tarefas 1 a 7 feitas na branch `fix/auditoria-correcoes-rapidas`. Decisões:
  - Tarefa 1: na edição o `TNumeric` devolve o valor formatado (`2,50`), e é isso que o teste confere.
  - Tarefa 2: o legado (`modalidade-cadastro.component.ts`) só desabilita os campos e o backend
    não mexe neles; no `jb` todas as modalidades `'N'` têm os três campos NULL. Seguido o plano
    (NULL na criação e na edição).
  - Tarefa 3: além das linhas `:82` e `:326`, saíram as outras duas linhas comentadas do campo
    `treinamento` (`addItems` e `setValue`).
  - Tarefa 5: a migration também apaga `system_user_program` e `system_program_method_role` dos dois
    programas (FKs para `system_program`), para não abortar em produção. O seed
    `applications.sql` ainda traz os programas 80/81 (`tech-debt.md`).
  - Tarefa 6: a extração do teste tem todos os dias marcados (sem dia não há sorteio aberto) e
    `hora_limite` 00:00:00, para só o assert barrar o POST.
  - `composer test:integration` passa de 300 s e o Composer corta pelo `process-timeout`; a suíte
    roda direto com `php tests/integration/run.php`.
