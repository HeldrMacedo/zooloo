---
created: 2026-12-07
status: concluido
branch: fix/auditoria-comissao-cotacao
---

# Auditoria de paridade: comissão, cotação e limites por área

## Objetivo

Fazer as configurações de comissão e cotação terem efeito e não gravarem lixo, conforme a
[auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md): tela "Vendedor Comissão
Modalidade" (ALTA 8), Palpite Cotado pelo tamanho do jogo (ALTA 9), os itens MÉDIA de
Configurações por área e os combos sem `filtro_banca` (BAIXA). Inclui apagar a Grade Comissão
(prioridade 9 do comparativo).

A remoção de "Área Comissão Modalidade" está no plano
[2026-12-07-auditoria-correcoes-rapidas](../active/2026-12-07-auditoria-correcoes-rapidas.md) (tarefa 5).

## Decisões

1. **A tela nova grava só combinações que a trigger lê.** `func_trg_mv_jb_sorteio_comissao` procura,
   nesta ordem: (área), (área + modalidade), (modalidade), (área + vendedor),
   (área + modalidade + vendedor) e por fim `cad_vendedor.comissao`. Vendedor sem área, ou nenhum
   dos três campos, nunca é lido, então o form recusa. Com vendedor, a área é a do vendedor.
2. **A precedência fica como no legado** (configuração por área vence a do vendedor; item "Iguais
   ao legado, mas suspeitos" da auditoria). A tela mostra a ordem num aviso para quem cadastra.
   Mudar a ordem é decisão do negócio, fora deste plano.
3. **Comissão e cotação só para Master e Administrador** (grupos 1 e 6), como as outras telas de
   configuração.
4. **Grade Comissão é apagada:** o legado esconde a tela, nenhuma trigger lê
   `cfg_grade_comissao`/`_itens` e as tabelas estão vazias em `jb` e `applications`. As tabelas
   ficam até conferir produção.

## Critérios de aceite

- [x] Tela "Vendedor Comissão Modalidade" no menu Configurações, com lista e form, gravando em
      `cfg_vendedor_mod_comissao`; venda nova usa a comissão cadastrada (teste de integração com
      as cinco combinações e a ordem da trigger).
- [x] Índice único que impede duas linhas para a mesma combinação.
- [x] Palpite Cotado aceita centena (3 dígitos), dezena (2) e grupo (01 a 25), conforme o jogo da
      modalidade; o combo só oferece modalidades de JB em que a cotação se aplica.
- [x] `/modalidades/disponiveis` devolve uma linha por modalidade, com a cotação que a trigger usa.
- [x] Área Limite recusa duplicidade também na edição e tem índice único `(area_id, modalidade_id)`.
- [x] Os combos de Área Cotação, ExtracaoDescarga, AreaLimite, PalpiteCotado e a ordenação de
      modalidades listam só modalidades de JB (`filtro_banca = 1`) em que a configuração tem efeito.
- [x] Grade Comissão removida do código e do `system_program`.
- [x] Docs e `api-contract.md` atualizados; `composer check` verde.

## Tarefas

### 1. Tela "Vendedor Comissão Modalidade" (ALTA 8)

**Arquivos:** criar `app/model/entities/VendedorModComissao.php`,
`app/control/vendedor-mod-comissao/VendedorModComissaoList.php` e `VendedorModComissaoForm.php`
(copiar a estrutura de `app/control/AreaComissaoModalidade/` antes de ela ser apagada, ou de
`app/control/area-limite/`); migration `app/migrations/2026-12-07_vendedor_mod_comissao.sql`;
`menu.xml`; teste `tests/integration/vendedor-mod-comissao.test.php`.

- [x] Migration idempotente:
      - programas `VendedorModComissaoList` e `VendedorModComissaoForm` para os grupos 1 e 6 (copiar
        o padrão de `2026-12-05_instantanea_programas.sql`);
      - índice único da combinação:
        `CREATE UNIQUE INDEX IF NOT EXISTS uq_vendedor_mod_comissao ON cfg_vendedor_mod_comissao (COALESCE(area_id, 0), COALESCE(modalidade_id, 0), COALESCE(vendedor_id, 0));`
      Aplicar em `applications` e `teste`; registrar em `schema-banco.md`.
- [x] Model `VendedorModComissao` (`TABLENAME = 'cfg_vendedor_mod_comissao'`,
      `PRIMARYKEY = 'vendedor_mod_comissao_id'`, `IDPOLICY = 'serial'` se a sequence existir,
      atributos `area_id`, `modalidade_id`, `vendedor_id`, `comissao`; getters de área, modalidade e
      vendedor como no `AreaComissaoModalidade`).
- [x] Teste de integração (escrever antes do form), com a área, o vendedor e a modalidade (Milhar
      Brinde) que o `fx_aposta` usa (`fx_vendedor`); a aposta vale 1,00, então 5% dá 0,05. Para cada
      combinação, gravar pelo
      `VendedorModComissaoForm::onSave`, vender com `fx_aposta` e conferir
      `mov_jb_sorteio.comissao_sorteio = total_sorteio * comissao / 100`. Conferir também a ordem:
      com (área) = 5% e (área + vendedor) = 8%, vale 5%. Recusas: vendedor sem área, todos vazios,
      comissão fora de 0 a 100, combinação repetida. Limpar as linhas no `finally`.
- [x] Form: combos Área (opcional), Modalidade (opcional, `filtro_banca = 1`) e Vendedor
      (opcional); comissão `TNumeric` obrigatória. No `onSave`:
      - nenhum preenchido, ou só vendedor: recusar com "Informe a área ou a modalidade";
      - com vendedor: `area_id` = área do vendedor (ignorar o POST);
      - duplicidade pela combinação (na criação e na edição, excluindo o próprio id);
      - aviso fixo no topo com a ordem da decisão 1.
- [x] Lista com área, modalidade, vendedor (vazio = "Todas"/"Todos"), comissão, editar e excluir.
- [x] Item no `menu.xml` em Configurações, no lugar de "Área Comissão Modalidade".

### 2. Palpite Cotado pelo tamanho do jogo (ALTA 9)

**Arquivos:** `app/control/palpite-cotado/PalpiteCotadoForm.php:55-110`; teste
`tests/integration/palpite-cotado-form.test.php`.

A trigger (`func_trg_mv_jb_sorteio_atualiza_palpites`) compara `mov_jb_sort_palpite.palpite` com
`cfg_palpite_cotado.palpite` como texto, na modalidade do palpite. No `jb`, milhar tem 4 dígitos,
centena 3, dezena e grupo 2 (grupo de `01` a `25`). Jogos compostos (duque, terno) gravam
`01x14`, `01x02x03`: não entram no Palpite Cotado.

- [x] Teste (falha hoje): salvar cotação de centena `'123'` numa modalidade de Centena grava `'123'`;
      `'1234'` na Centena é recusado; grupo `'05'` grava e `'26'` é recusado; dezena `'7'` é
      recusada (precisa de 2 dígitos).
- [x] Combo de modalidade: só `filtro_banca = 1` e jogos de palpite simples (abreviação `M`, `C`,
      `D`, `G`; conferir em `int_jogo` se MI/CI e as instantâneas entram, e decidir pelo que a trigger
      compara).
- [x] Tirar `setMask('9999')` e o `TMaxLengthValidator` fixo; no `onSave`, carregar o jogo da
      modalidade e validar `preg_match('/^\d{' . $jogo->tamanho_max . '}$/')`; para grupo, também
      `1 <= (int) palpite <= 25`. Mensagem: "Palpite de CENTENA tem 3 dígitos".

### 3. `/modalidades/disponiveis` sem duplicar (MÉDIA)

**Arquivos:** `app/service/rest/ModalidadeRestService.php:266-274`; teste em
`tests/integration/sorteio-rest.test.php` ou arquivo próprio.

- [x] Teste (falha hoje): área com cotação TODAS (`extracao_id IS NULL`) = 10 e cotação da extração
      = 20 para a mesma modalidade; a resposta tem a modalidade uma vez, com multiplicador 10 (a
      trigger usa `ORDER BY extracao_id NULLS FIRST`).
- [x] Trocar o `LEFT JOIN cfg_area_cotacao` por:

      ```sql
      LEFT JOIN LATERAL (
          SELECT c.multiplicador FROM cfg_area_cotacao c
          WHERE c.modalidade_id = m.modalidade_id AND c.area_id = :area_id
            AND (c.extracao_id = :extracao_id OR c.extracao_id IS NULL)
          ORDER BY c.extracao_id NULLS FIRST
          LIMIT 1
      ) ac ON true
      ```

      Conferir antes, na trigger que aplica a cotação, que a ordem é mesmo `NULLS FIRST`.
- [x] Payload não muda; registrar em `api-contract.md` só a regra (uma linha por modalidade).

### 4. Área Limite sem duplicidade (MÉDIA)

**Arquivos:** `app/control/area-limite/AreaLimiteForm.php:81`; migration
`app/migrations/2026-12-07_area_limite_unico.sql`.

- [x] Migration: listar duplicatas (`GROUP BY area_id, modalidade_id HAVING count(*) > 1`) e abortar
      com mensagem se houver; senão `CREATE UNIQUE INDEX IF NOT EXISTS uq_area_limite ON
      cfg_area_limite (area_id, modalidade_id)`.
- [x] Form: checar duplicidade também na edição (excluir o próprio id), como o `AreaCotacaoForm:136`.
- [x] Teste: editar um limite para a área/modalidade de outro é recusado.

### 5. Combos só com modalidades em que a configuração vale (MÉDIA e BAIXA)

**Arquivos:** `AreaCotacaoForm.php:53-56`, `ExtracaoDescargaForm.php`, `AreaLimiteForm.php`,
`PalpiteCotadoForm.php` (tarefa 2) e a tela de ordenação de modalidades.

- [x] Ler a trigger que aplica `cfg_area_cotacao` e listar quais modalidades ela ignora (a auditoria
      cita Qui, Sen, Lot, Bilhetinho e modalidades sem multiplicador).
- [x] Criar um `TCriteria` comum (método estático em `Modalidade`, por exemplo
      `Modalidade::criteriaJb(bool $comMultiplicador = false)`) com `filtro_banca = 1` via
      `jogo_id IN (SELECT jogo_id FROM int_jogo WHERE filtro_banca = 1)` e, para a cotação,
      `multiplicador IS NOT NULL`; usar nos cinco combos.
- [x] Teste unitário do critério ou de integração abrindo cada form e conferindo que nenhum item do
      combo é de Quininha.

### 6. Apagar a Grade Comissão (comparativo, prioridade 9)

**Arquivos:** `app/control/grade-comissao/`, `app/model/entities/GradeComissao.php`,
`GradeComissaoItens.php`; migration `2026-12-07_remove_grade_comissao.sql` se houver
`system_program`.

- [x] `grep -rn GradeComissao app tests docs menu.xml`.
- [x] Remover os controllers e models; migration para os `system_program`, se existirem.
- [x] Tirar o item de `tech-debt.md` e registrar que as tabelas podem ser apagadas depois de
      conferir produção.

### 7. Docs

- [x] `docs/product-specs/dominio.md`: ordem da comissão (decisão 1) e regra do Palpite Cotado.
- [x] `docs/design-docs/permissoes.md`: tela nova nos grupos 1 e 6.
- [x] Comparativo e auditoria: marcar ALTA 8 e 9, os itens MÉDIA e BAIXA e a Grade Comissão.
- [x] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
- 2026-12-09: concluído na branch `fix/auditoria-comissao-cotacao`. Desvios do plano:
  - Tarefa 1: a recusa "vendedor sem área" não existe (`cad_vendedor.area_id` é NOT NULL). O menu
    ganhou o item ao lado de "Área Comissão Modalidade"; tirar o antigo fica no plano de correções
    rápidas.
  - Tarefa 2: o Palpite Cotado aceita M, C, D, G, MB e MBP (`PalpiteCotado::JOGOS`); compostos e
    instantâneas ficam fora.
  - Tarefa 5: em vez de `criteriaJb(bool)`, um `Modalidade::criteriaCotacao()` à parte. A trigger
    também ignora a cotação no Bilhetinho e nos compostos MI/CI/MC/MCI/MCD/CD
    (`informar_valores_modalidade = 'N'`). A ordenação troca com a vizinha de JB mais próxima,
    porque Qui/Sen/Lot usam a mesma faixa de `ordem`.
  - Tarefa 6: sem migration, porque não havia `system_program` da Grade Comissão em
    `applications` nem em `teste`.
