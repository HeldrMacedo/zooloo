---
created: 2026-12-07
status: em-andamento
branch: fix/auditoria-extracao-modalidade
---

# Auditoria de paridade: extração, modalidade, loterias e banco

## Objetivo

Fechar os itens restantes da [auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md)
sobre extração, modalidade e as telas de Quininha, Seninha e Lotinha (MÉDIA e BAIXA), versionar as
triggers de loteria que só existem no banco e levar ao `tech-debt.md` o que depende de decisão do
negócio ("Iguais ao legado, mas suspeitos", conflito do `int_jogo` 40).

## Decisões

1. **Limite de descarga 0 desliga o descarrego da extração**, como no legado
   (`DescarregojbService.java:53,85`). Conferir no `DescarregoList` que 0 é tratado como
   "não descarregar" antes de liberar no form.
2. **Itens "suspeitos" não mudam aqui.** Cotação TODAS vencendo a específica, comissão por vendedor
   abaixo da de área e calc 2 a 6 vão para `tech-debt.md` com a pergunta ao negócio.
3. **Triggers de loteria versionadas sem mudar o comportamento:** a migration é o
   `pg_get_functiondef` atual, com `CREATE OR REPLACE`, para o banco e o repo concordarem.
4. **As migrations mandam** (decisão do usuário em 2026-12-07): `int_jogo` 40 é GINST, como em
   `2026-12-05_jogos_instantaneos.sql`, e a trava que aborta se o id já for de outro jogo fica.
   Nenhum plano muda id de jogo para acomodar dado do legado.

## Critérios de aceite

- [ ] `Modalidade::validarCartela` recusa quantidade que sempre ganha ou nunca ganha.
- [ ] ExtracaoDescarga aceita limite 0 e o descarrego ignora a extração com 0; valor sem float.
- [ ] Criação de extração tem "Número do Último Sorteio".
- [ ] `limite_palpite` da extração e `limite_extracao` têm destino decidido (usar ou apagar), com
      registro no log deste plano.
- [ ] Botão Excluir da extração some ou funciona; `descricao_mobile` limitado a 6 caracteres; aviso
      quando a extração ativa não tem dia marcado.
- [ ] Rótulo de `'U'` em `exibe_premiacao` é "NSU".
- [ ] Telas de Quininha, Seninha e Lotinha avisam e não deixam cadastrar/lançar com `ativo_*`
      desligado.
- [ ] Migration versiona `func_trg_mv_sorteio_qui_sen` e `func_trg_mv_sorteio_lotinha`.
- [ ] `dominio.md` registra o prêmio da Lotinha congelado na venda; `tech-debt.md` recebe os itens da
      decisão 2.
- [ ] `composer check` verde.

## Tarefas

### 1. `validarCartela` (MÉDIA)

**Arquivos:** `app/model/entities/Modalidade.php:48-64`; `tests/cartela-dezenas.test.php`.

Hoje aceita `qtd == grade` (marca a cartela inteira: sempre ganha) e qualquer `qtd >= 1`.

- [ ] Ler `func_trg_mv_sorteio_qui_sen` e `func_trg_mv_sorteio_lotinha` e anotar no log deste plano a
      menor quantidade de acertos premiada em cada jogo. Esse é o mínimo da cartela.
- [ ] Testes: Quininha (grade 80) recusa 80 e aceita 79; recusa abaixo do mínimo anotado; Lotinha
      (grade 25) recusa 25.
- [ ] Mudar a assinatura para receber o mínimo
      (`validarCartela($qtdNumeros, $qtdDezenasGrade, int $minimo)`), trocar `$qtd > $grade` por
      `$qtd >= $grade` e acrescentar `$qtd < $minimo`; ajustar os três `*ModalidadeForm`.

### 2. ExtracaoDescarga com limite 0 (MÉDIA)

**Arquivos:** `app/control/ExtracaoDescarga/ExtracaoDescargaForm.php:59,95-126`,
`app/control/descarrego/DescarregoList.php` (consulta do descarrego, perto de `:746-759`).

- [ ] Conferir no `DescarregoList` como `limite_descarga = 0` se comporta hoje (`HAVING SUM(...) > 0`
      descarregaria tudo). Se não ignora, acrescentar `AND x.limite_descarga > 0` (ou o equivalente
      do legado).
- [ ] Teste de integração: extração com limite 0 e apostas acima de zero não gera descarrego.
- [ ] Form: tirar o `TRequiredValidator`/`empty()` que recusa 0, aceitar `>= 0` e trocar o
      `(float) str_replace(...)` por `Dinheiro::exato($data->limite_descarga)` (ADR-001).

### 3. Extração: último sorteio, exclusão, descrição mobile e dias (MÉDIA e BAIXA)

**Arquivos:** `app/control/extracao/ExtracaoForm.php:51-70,273`, `ExtracaoList.php`.

- [ ] "Número do Último Sorteio" (`ultimo_sorteio_numero`, `TEntry` numérico) só na criação, como o
      legado (`extracao-update.component.html:119-123`); na edição fica só leitura. Teste: criar com
      120 e o primeiro sorteio aberto ter `sorteio_numero = 121`.
- [ ] `onDelete` vazio: apagar o método e o botão (o legado não exclui extração com sorteio;
      confirmar). Se o negócio quiser exclusão, plano próprio.
- [ ] `descricao_mobile`: `setMaxLength(6)` e validação no `onSave`.
- [ ] Ativo sem nenhum dia: mensagem de aviso no `onSave` ("A extração ficará inativa: marque ao
      menos um dia"), já que a trigger a inativa.
- [ ] `limite_palpite` (comentado em `:58`) e `cfg_parametros.limite_extracao`: procurar quem lê
      (`grep` no PHP e `pg_get_functiondef` nas triggers, inclusive no `jb`). Se ninguém lê nos dois
      sistemas, registrar no log e no `tech-debt.md` para apagar; se o legado lê, abrir tarefa aqui.

### 4. Rótulo NSU (BAIXA)

- [ ] `VendedorForm.php:103`: `'U' => 'NSU'`; conferir o mesmo rótulo na lista de vendedores e no
      `ParametrosSistemaForm`, se aparecer.

### 5. Loterias com `ativo_*` desligado (BAIXA)

**Arquivos:** os `*ExtracaoForm`, `*ModalidadeForm` e `*ResultadoForm` de
`app/control/quininha|seninha|lotinha/`.

- [ ] Ler os campos `ativo_*` de `cfg_parametros` e o que o legado faz quando estão desligados
      (esconde o menu ou bloqueia a tela).
- [ ] Teste: com `ativo_quininha = 'N'`, abrir `QuininhaResultadoForm` mostra o aviso e o `onSave`
      recusa.
- [ ] Implementar uma checagem comum (método estático por jogo, chamado no construtor e nos
      `onSave`).

### 6. Triggers de loteria versionadas (BAIXA)

- [ ] `pg_get_functiondef` de `func_trg_mv_sorteio_qui_sen` e `func_trg_mv_sorteio_lotinha` no banco
      `applications`, comparar com `teste` e salvar em
      `app/migrations/2026-12-07_triggers_loterias.sql` (`CREATE OR REPLACE`, sem mudança).
- [ ] Registrar em `schema-banco.md`.

### 7. Docs e `tech-debt.md`

- [ ] `dominio.md`: na Lotinha o prêmio fica congelado na venda (o legado usa a cotação vigente na
      apuração; o valor só difere se a cotação mudar entre a venda e o sorteio).
- [ ] `tech-debt.md`, seção nova "Decisões pendentes do negócio" com os três itens da decisão 2.
      O `int_jogo` 40 não entra: está decidido (decisão 4).
- [ ] Comparativo e auditoria: marcar os itens resolvidos.
- [ ] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
