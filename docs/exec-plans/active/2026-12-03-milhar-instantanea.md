---
created: 2026-12-03
status: em-andamento
branch: feat/milhar-instantanea
app: (a criar em ../app-zooloo/docs/exec-plans/active/ depois do contrato da Task 3)
---

# Milhar Instantânea (MINST): backend igual ao legado

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development ou
> superpowers:executing-plans. Passos com checkbox (`- [ ]`).

**Goal:** vender Milhar Instantânea pelo app como no allsystem. O sorteio é feito pelo banco no
ato da venda, com a trava de prêmio da banca, e o bilhete já volta com os números sorteados e o
prêmio.

**Architecture:** a regra de dinheiro continua nas triggers que já existem no banco e vieram do
legado (`func_trg_mov_jb_sorteio_instantaneo` cria o sorteio, `func_sorteio_milhar_instanaea`
sorteia, `func_trg_mv_sorteio_regular` apura). Uma migration só corrige o que quebra no zooloo:
fuso, concorrência, extração duplicada e laço sem fim. No PHP, a classe pura
`MilharInstantanea` valida o item. O `registrar` deixa de exigir `sorteio_id` para MINST e o
`detalhe` passa a devolver os números sorteados. O painel ganha os dois limites na modalidade e
deixa de mostrar a extração instantânea nas telas de resultado.

**Tech Stack:** PHP 8.2, Adianti 8.1, PostgreSQL 15, harness próprio (`tests/*.test.php`,
`tests/integration/*.test.php`).

## Como o legado funciona (levantado em 2026-12-03)

No allsystem a regra toda está em triggers. O Java não tem endpoint de venda: o POS gravava
direto no banco. As fontes são `../jballsystem/allsystem/scripts_banco_dados/mudanca_05_milhar_instantanea/`
e o dump `D:\desenvolvimento\arquivos-zooloo\jb2`.

1. **Cadastro.** Cadastrar uma modalidade do jogo 22 (`MINST`) dispara
   `func_trg_cad_modalidade_mist`, que cria a extração `MILHAR INSTANTANEA` / `MIL INST`
   (`filtro_banca` 1, `hora_limite` 23:59, todos os dias, `premiacao_maxima` 10,
   `extracao_instantanea = 'S'`). Não há proteção contra duplicar. Extração instantânea nunca
   ganha sorteio aberto (`func_mantem_sorteios_abertos` e a trigger de `cad_extracao` pulam).
2. **Venda.** No `BEFORE INSERT` de `mov_jb_sorteio`, `func_trg_mov_jb_sorteio_instantaneo` cria
   um `mov_sorteio` já fechado (`situacao 'F'`, `sorteio_numero = jb_id`, data e hora de
   `now()`) na menor extração instantânea. Ela também troca o `sorteio_id` da linha e grava
   `mov_jb.sorteios_ids` só com esse sorteio. Resultado: **um sorteio por item vendido**.
3. **Sorteio.** No `AFTER INSERT`, `func_trg_mv_jb_sorteio_atualiza_palpites` grava os palpites
   (ramo genérico: um `mov_jb_sort_palpite` por milhar, colocações vindas do cliente) e chama
   `func_sorteio_milhar_instanaea`. Essa função sorteia 10 milhares aleatórias e grava em
   `numeros_sorteados`, o que dispara a apuração normal do JB (`palpite = milhar sorteada`).
4. **Trava da banca.** O sorteio é refeito enquanto valer
   `soma_premios_hoje_mudou AND (soma_premios_MINST_hoje > limite_min_sorteio_diario OR previsao_premio_do_item > limite_min_sorteio_colocacao_diario)`.
   Sorteio sem ganhador sempre passa. Limite nulo vira 0, ou seja: sem limites cadastrados a
   MINST nunca paga. No legado, os nomes na tela são "Máximo de prêmios diários" e "Máximo de
   prêmios por poule".
5. **Painel legado.** `cfg_parametros.ativo_instantaneo` só esconde o jogo no combo da modalidade
   (nenhuma trigger confere). Os dois limites aparecem só quando o jogo é MINST. Sorteio `'F'`
   não pode ser cancelado sem uma permissão especial, e bilhete premiado nunca pode. Relatórios
   tratam a extração instantânea como qualquer outra.

## Como o app legado (app-base) vende (levantado em 2026-12-03)

`D:\desenvolvimento\app-base` é o APK descompilado do POS (`cambista.sportingplay...jbmobile`).
Ele fala com outro backend (`/Jogo.svc/`, campos `bit*`/`vch*`/`tny*`), então o contrato não se
copia. O que vale é o comportamento que o vendedor conhece. Lá o jogo também se chama
**"rapidinha"** ou **"JI"**.

- **Entrada própria.** O item de menu `INS` abre a lista de modalidades só com tipos
  instantâneos (`a3/k.java:46`). Na lista normal eles nunca aparecem. O carrinho instantâneo só
  aceita tipos instantâneos: **não mistura** com outros jogos (`a3/t.java:146-202`).
- **Sem escolha de sorteio nem de data.** A data fica travada em hoje (`PreviewJogoActivity.java:1438`).
  Extração e tipo precisam ter a mesma flag instantânea. Senão: "Extração (X) inválida para
  relizar apostas rapidinha." (`mago/.../repetir/h.java:670`).
- **Janela de venda** por localidade (`strHoraCobrancaInicialJI` / `strHoraCobrancaFinalJI`,
  `a5/w.java:111`). Fora dela: "Limite horario venda excedido". O allsystem não tem esse campo.
- **Palpite, colocação e valor:** sem validação própria de JI no app. Segue a configuração do tipo
  de jogo. A colocação fica escolhida pelo vendedor, como na Milhar.
- **Brinde** nunca é oferecido nem anexado em bilhete instantâneo (`i5/a0.java:350,756,829`).
- **Envio:** mesmo POST de aposta, com `bitInstantaneo = true` e sem modo offline. O loader diz
  "Aguarde o sorteio ...". Se a resposta não trouxer os números, o app mostra "Falha ao receber
  jogo." e só deixa **invalidar**. O **reenvio fica oculto**, porque reenviar sortearia de novo
  (`PreviewJogoActivity.java:637-645`).
- **Resposta usada:** `arrJI` (lista de `vchNumero` + `vchGrupo`, um por prêmio) e `numValorPremio`
  (prêmio total do bilhete). `intTipoRetornoJogoInstantaneo` e `strMsgPremioJogoInstantaneo` vêm na
  resposta, mas o app não lê.
- **Comprovante** (`helper/comprovante/s.java:424-463`), depois das apostas e do "Vale o impresso":

  ```
  Resultado JI:
  1 -  4821  06
  2 -  0937  10
  ...
  parabéns !                     (prêmio > 0)   |  Tente a sorte novamente!   (prêmio 0)
  Prêmio: 0,00
  ```

  Com `bitPuleReduzidaJI` ligado, o comprovante sai sem "Aut:", sem rodapé e sem a frase.
- **Reimpressão** vem pronta do servidor. Cancelamento e resultados: nada específico no app.

## Estado do zooloo hoje

- As triggers 2–4 já estão nos bancos `applications` e `teste` (vieram com o dump). O ramo
  `MINST` existe em `func_trg_mv_sorteio_regular` e em `func_trg_mv_jb_sorteio_atualiza_palpites`
  (migration `2026-11-29_modalidade_base_deterministica.sql`).
- Nenhum dos dois bancos tem modalidade do jogo 22 nem extração instantânea.
- O app marca MINST como `nao_suportada` (`../app-zooloo/app/aposta/modalidades.tsx`).
- `BilheteRestService::registrar` exige `sorteio_id` de um sorteio aberto, o que derruba a MINST.
- `int_jogo` 22 tem `informar_valores_modalidade = 'N'`. Com isso o `ModalidadeForm` desabilita o
  multiplicador, e sem multiplicador o prêmio fica 0.
- O banco roda em UTC: a trigger grava `data_sorteio = now()::date`, que vira o dia seguinte
  depois das 21h em São Paulo.

## Decisões (recomendação; confirmar com o usuário antes da Task 1)

1. **Sem `sorteio_id` do app.** O item MINST pode vir sem `sorteio_id`, porque o backend escolhe a
   extração instantânea. Se vier um, é ignorado (como no legado, a trigger sobrescreve).
2. **Bilhete MINST só com MINST.** Se o bilhete misturar MINST com outro jogo, a venda é
   recusada. É a regra do app-base (carrinho instantâneo só aceita instantâneo), o app novo já
   trabalha com carrinho de um jogo só, e isso evita o `sorteios_ids` quebrado do legado. Vários itens MINST no mesmo bilhete são aceitos (um sorteio cada); o PHP
   regrava `mov_jb.sorteios_ids` com todos.
3. **Ligada/desligada** por `cfg_parametros.ativo_instantaneo`: `'N'` = desligada, sem linha =
   ligada (mesma regra dos outros jogos em `ModalidadeRestService::jogoDesligado`). Vale também o
   `int_jogo.ativo` e a modalidade ativa. Diferente do legado, o backend confere na venda.
4. **Sem janela de venda nesta entrega**, como no allsystem: a extração tem 23:59 só por
   formalidade. O app-base tinha uma janela por localidade (`strHoraCobrancaInicialJI/FinalJI`),
   mas o allsystem não tem onde cadastrá-la. Vai para `tech-debt.md`, e entra num plano próprio se
   a banca pedir. Dia fechado (`FechamentoDia`) e versão mínima do app continuam valendo.
5. **Palpite:** 4 dígitos (`/^\d{4}$/`), sem repetir no item. **Colocação:** de 1 a 10
   (`premiacao_maxima` da extração), escolhida pelo app como na Milhar. O legado não validava
   nenhum dos dois, mas a trigger recorta o texto de 4 em 4 e quebraria com outro formato.
6. **Trava da banca igual ao legado**, inclusive "sem limite = nunca paga". Para ninguém cair
   nisso sem saber, o painel passa a exigir os dois limites (> 0) ao salvar uma modalidade MINST.
7. **Cancelamento pelo app: proibido** para bilhete com MINST ("o sorteio já foi feito"). Sem
   isso, o vendedor poderia cancelar só os bilhetes perdedores. No legado só um perfil especial
   cancelava. Cancelamento pelo painel fica como está.
8. **Correções no banco**, aceitas como desvio do legado:
   - data e hora do sorteio em America/Sao_Paulo;
   - lock transacional para a soma diária não correr entre duas vendas simultâneas;
   - teto de 1000 tentativas, depois erro e a venda não grava (hoje o laço pode não terminar);
   - milhar sorteada de `0000` a `9999` (o legado nunca sorteava `0000`);
   - não criar uma segunda extração instantânea.
9. **Fora das telas de resultado:** a extração instantânea sai da `ResultadoList` do painel (onde
   lançar resultado reapuraria as vendas do dia) e do `ResultadoRestService::recentes` (seria um
   sorteio por bilhete). Relatórios de venda, caixa e prêmio continuam incluindo a MINST, como no
   legado.
10. **Resultado no retorno da venda, no formato do comprovante do app-base.** Cada sorteio do
    `detalhe` traz `numeros_sorteados` como lista de `{posicao, numero, grupo, grupo_descricao}`
    (o mesmo `ResultadoSorteio::numeros` dos resultados). O bilhete ganha `premio_total`, a soma
    de `sorteado_valor` (o `numValorPremio` do legado). Se o sorteio falhar, a venda inteira é
    desfeita e o app recebe erro: não existe bilhete MINST gravado sem números.
11. **Reenvio do app** usa a mesma `chave_idempotencia` e recebe o mesmo bilhete e os mesmos
    números. É o equivalente seguro ao "reenvio oculto" do app-base. O app nunca gera chave nova
    para um bilhete MINST que falhou por rede.

## Global Constraints

- Transação: `TTransaction::open('permission')` + `close()`/`rollback()` em `try/catch`.
- Testes de integração só no banco `teste` (`APP_ENV=test`).
- Migration idempotente em `app/migrations/`, aplicada em `applications` e `teste`, registrada em
  `docs/references/schema-banco.md`.
- Contrato alterado em `docs/references/api-contract.md` e
  `../app-zooloo/docs/references/backend-zooloo.md`.
- Mensagens de erro em português, sem jargão; erro de regra = `BusinessException`.
- Mocks de classes Adianti com guarda `if (!class_exists(__NAMESPACE__ . '\\X', false))`.
- Antes de concluir: `composer check` verde no container `applications_www`.

## Review Focus

- **Venda entre 21h e 23h59 em São Paulo:** o sorteio sai com a data de hoje local e entra na
  soma diária de hoje. `SET TIME ZONE` não simula o horário (a função usa `now()`), então o teste
  da Task 1 compara a data gravada com `(now() AT TIME ZONE 'America/Sao_Paulo')::date`.
- **Modalidade MINST sem limites** (nulos): a venda grava, nunca é premiada e o painel não deixa
  salvar sem os limites. Testes nas Tasks 1 e 5.
- **Duas vendas MINST ao mesmo tempo:** a segunda espera o lock e enxerga a soma da primeira.
  Não dá para testar no harness. Revisar o `pg_advisory_xact_lock` na Task 1.
- **Reenvio com a mesma `chave_idempotencia`:** devolve o mesmo bilhete e os mesmos números, sem
  sortear de novo. Teste na Task 3.
- **Bilhete MINST cancelado pelo painel antes da apuração:** a apuração já ocorreu no insert. O
  `cancelado = 'S'` não desfaz o prêmio gravado, igual ao legado. Registrar em `tech-debt.md`.

---

### Task 1: Migration — correções nas triggers da MINST

**Files:**
- Create: `app/migrations/2026-12-03_milhar_instantanea.sql`
- Test: `tests/integration/milhar-instantanea-banco.test.php`
- Modify: `docs/references/schema-banco.md`

**Interfaces:**
- Produces: `func_trg_mov_jb_sorteio_instantaneo()`, `func_sorteio_milhar_instanaea(int)` e
  `func_trg_cad_modalidade_mist()` substituídas. Ganham fuso SP, lock, teto, `0000` e a guarda
  contra duplicar. Também `UPDATE int_jogo SET informar_valores_modalidade = 'S' WHERE jogo_id = 22`.
- Produces (fixture para as Tasks 3 e 4): `mi_com_modalidade(callable $fn, array $campos = [])`.
  Cria a modalidade MINST no banco `teste` (a trigger cria a extração), roda
  `$fn($pdo, $modalidadeId, $extracaoId)` e limpa no `finally`.

- [ ] **Step 1: Testes (falham primeiro)** em `tests/integration/milhar-instantanea-banco.test.php`:

```php
<?php

declare(strict_types=1);

/**
 * Triggers da Milhar Instantânea contra o banco `teste`: sorteio criado no ato, data local,
 * trava da banca e extração única. Ver docs/exec-plans/active/2026-12-03-milhar-instantanea.md.
 */

/** Modalidade MINST com limites; $fn($pdo, $modalidadeId, $extracaoId). */
function mi_com_modalidade(callable $fn, array $campos = []): void
{
    $pdo = fx_pdo();
    $antes = (int) $pdo->query("SELECT COUNT(*) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
    $c = array_merge([
        'multiplicador' => 4000, 'limite_min_sorteio_diario' => 1000000,
        'limite_min_sorteio_colocacao_diario' => 1000000,
    ], $campos);
    $stmt = $pdo->prepare(
        "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo,
                limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario)
         VALUES (22, 99, 'MILHAR INSTANTANEA', :mult, 'S', :dia, :col) RETURNING modalidade_id"
    );
    $stmt->execute([':mult' => $c['multiplicador'], ':dia' => $c['limite_min_sorteio_diario'],
                    ':col' => $c['limite_min_sorteio_colocacao_diario']]);
    $modalidadeId = (int) $stmt->fetchColumn();
    $extracaoId = (int) $pdo->query(
        "SELECT MIN(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S'"
    )->fetchColumn();
    try {
        $fn($pdo, $modalidadeId, $extracaoId);
    } finally {
        $pdo->exec("DELETE FROM mov_jb_sort_palpite WHERE modalidade_id = {$modalidadeId}");
        $pdo->exec("DELETE FROM mov_jb WHERE jb_id IN (SELECT jb_id FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId})");
        $pdo->exec("DELETE FROM mov_jb_sorteio WHERE modalidade_id = {$modalidadeId}");
        $pdo->exec("DELETE FROM cad_modalidade WHERE modalidade_id = {$modalidadeId}");
        if ($antes === 0) {
            fx_limpar_extracao($pdo, $extracaoId);
        }
    }
}

/**
 * Grava um bilhete MINST direto no banco (sem PHP), como o POS do legado. Devolve jb_sorteio_id.
 * As colunas de mov_jb não foram conferidas: ajustar às NOT NULL reais do banco `teste` (\d mov_jb).
 */
function mi_venda_sql(PDO $pdo, int $modalidadeId, array $palpites, float $valor = 1.00): int
{
    $vendedor = fx_vendedor($pdo);
    $jbId = (int) $pdo->query(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                bilhete_numero, data_hora, total_bilhete, comissao_valor, comissao_pago, string_autorizacao,
                cancelado, reimpressao)
         SELECT v.area_id, v.coletor_id, NULL, '0', 1, v.vendedor_id, 1, now(), {$valor}, 0, 'N', 'TESTEMINST', 'N', 0
           FROM cad_vendedor v WHERE v.vendedor_id = {$vendedor['vendedor_id']} RETURNING jb_id"
    )->fetchColumn();
    $stmt = $pdo->prepare(
        "INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade,
                colocao_inicial, colocao_final, valor_palpites, total_sorteio, comissao_sorteio,
                sorteado, sorteado_valor, sorteado_pago, previsao_premio, sorteado_valor_pago)
         VALUES (:jb, 0, :mod, :pal, :qtd, 1, 1, :valor, :total, 0, 'N', 0, 'N', 0, 0)
         RETURNING jb_sorteio_id"
    );
    $stmt->execute([':jb' => $jbId, ':mod' => $modalidadeId, ':pal' => implode(',', $palpites),
                    ':qtd' => count($palpites), ':valor' => $valor, ':total' => $valor * count($palpites)]);
    return (int) $stmt->fetchColumn();
}

function mi_sorteio_da_venda(PDO $pdo, int $jbSorteioId): array
{
    return $pdo->query(
        "SELECT ms.*, js.sorteado, js.sorteado_valor, js.previsao_premio
           FROM mov_jb_sorteio js JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
          WHERE js.jb_sorteio_id = {$jbSorteioId}"
    )->fetch(PDO::FETCH_ASSOC);
}

/** As 400 primeiras milhares (0000..0399): dá chance real de ganhar em poucas vendas. */
function mi_muitas_milhares(): array
{
    return array_map(fn ($n) => str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(0, 399));
}

test('MINST banco: venda cria sorteio fechado com 10 milhares, data de hoje em São Paulo', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $s = mi_sorteio_da_venda($pdo, mi_venda_sql($pdo, $modalidadeId, ['1234']));
        assertSameValue($extracaoId, (int) $s['extracao_id']);
        assertSameValue('F', $s['situacao']);
        $hojeSp = $pdo->query("SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date::text")->fetchColumn();
        assertSameValue($hojeSp, $s['data_sorteio']);
        $numeros = explode(',', $s['numeros_sorteados']);
        assertSameValue(10, count($numeros));
        foreach ($numeros as $n) {
            assertTrue((bool) preg_match('/^\d{4}$/', $n), "milhar inválida: {$n}");
        }
    });
});

test('MINST banco: prêmio por poule acima do limite nunca ganha', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        for ($i = 0; $i < 5; $i++) {
            $s = mi_sorteio_da_venda($pdo, mi_venda_sql($pdo, $modalidadeId, mi_muitas_milhares()));
            assertSameValue('N', $s['sorteado'], 'previsão 4000 > limite 100: não pode ganhar');
        }
    }, ['limite_min_sorteio_colocacao_diario' => 100]);
});

test('MINST banco: sem limites cadastrados nunca ganha (igual ao legado)', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        for ($i = 0; $i < 5; $i++) {
            $s = mi_sorteio_da_venda($pdo, mi_venda_sql($pdo, $modalidadeId, mi_muitas_milhares()));
            assertSameValue('N', $s['sorteado']);
        }
    }, ['limite_min_sorteio_diario' => null, 'limite_min_sorteio_colocacao_diario' => null]);
});

test('MINST banco: com limites folgados a venda pode ganhar e o prêmio bate com a milhar sorteada', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $ganhou = null;
        for ($i = 0; $i < 30 && $ganhou === null; $i++) {
            $s = mi_sorteio_da_venda($pdo, mi_venda_sql($pdo, $modalidadeId, mi_muitas_milhares()));
            if ($s['sorteado'] === 'S') $ganhou = $s;
        }
        assertTrue($ganhou !== null, '30 vendas de 400 milhares sem nenhum prêmio');
        $primeira = explode(',', $ganhou['numeros_sorteados'])[0];
        assertTrue((int) $primeira <= 399, 'só a 1ª colocação foi jogada: a 1ª milhar tem que ser um palpite');
        assertSameValue(4000.0, (float) $ganhou['sorteado_valor']);
    });
});

test('MINST banco: segunda modalidade MINST não cria outra extração instantânea', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        mi_com_modalidade(function (PDO $pdo) {
            assertSameValue(1, (int) $pdo->query(
                "SELECT COUNT(*) FROM cad_extracao WHERE extracao_instantanea = 'S'"
            )->fetchColumn());
        });
    });
});
```

- [ ] **Step 2: Rodar e ver falhar.** Extração duplicada falha sempre; a data em UTC só falha
  entre 21h e 0h em São Paulo. O resto pode já passar. O `run.php` não filtra arquivo; para rodar
  um só:
  `docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'init.php'; require 'tests/integration/fixtures.php'; require 'tests/integration/milhar-instantanea-banco.test.php'; exit(runTests());\""`
  (os testes das Tasks 3 e 4 também precisam de `bilhete-modalidades.test.php` e
  `bilhete-dezenas.test.php` por causa de `bm_terminal` e `bd_com_sorteio`). Suíte inteira:
  `composer test:integration`.

- [ ] **Step 3: Migration** `app/migrations/2026-12-03_milhar_instantanea.sql`:

```sql
-- Milhar Instantânea (MINST): correções nas triggers herdadas do allsystem
-- (mudanca_05_milhar_instantanea). Regra de prêmio e trava da banca iguais ao legado; muda só:
-- data/hora em America/Sao_Paulo (o banco roda em UTC), lock da soma diária entre vendas
-- simultâneas, teto de tentativas, milhar 0000 sorteável e extração instantânea única.
-- Plano: docs/exec-plans/active/2026-12-03-milhar-instantanea.md
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-03_milhar_instantanea.sql

-- O multiplicador da MINST é o prêmio: o painel não pode desabilitá-lo.
UPDATE int_jogo SET informar_valores_modalidade = 'S' WHERE jogo_id = 22;

CREATE OR REPLACE FUNCTION public.func_trg_cad_modalidade_mist()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
BEGIN
    IF TG_OP = 'INSERT'
       AND EXISTS (SELECT 1 FROM int_jogo j WHERE j.jogo_id = new.jogo_id AND trim(j.abreviacao) = 'MINST')
       AND NOT EXISTS (SELECT 1 FROM cad_extracao WHERE extracao_instantanea = 'S') THEN
        INSERT INTO public.cad_extracao
            (filtro_banca, descricao, descricao_mobile, hora_limite, segunda, terca, quarta, quinta,
             sexta, sabado, domingo, premiacao_maxima, ultimo_sorteio_numero, gerar_restante, ativo,
             dia_sorteio_inicial, extracao_instantanea)
        VALUES (1, 'MILHAR INSTANTANEA', 'MIL INST', '23:59', 'S', 'S', 'S', 'S', 'S', 'S', 'S', 10, 0,
                'N', 'S', (now() AT TIME ZONE 'America/Sao_Paulo')::date, 'S');
    END IF;
    RETURN new;
END;
$function$;

CREATE OR REPLACE FUNCTION public.func_trg_mov_jb_sorteio_instantaneo()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_extracao_id integer;
    v_sorteio_id  integer;
    v_agora       timestamp := now() AT TIME ZONE 'America/Sao_Paulo';
BEGIN
    IF TG_OP = 'INSERT' AND EXISTS (
        SELECT 1 FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE m.modalidade_id = new.modalidade_id AND trim(j.abreviacao) = 'MINST') THEN

        SELECT min(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S' INTO v_extracao_id;
        IF v_extracao_id IS NULL THEN
            RAISE EXCEPTION 'Milhar Instantânea sem extração instantânea cadastrada';
        END IF;

        INSERT INTO public.mov_sorteio
            (extracao_id, sorteio_numero, data_sorteio, hora_sorteio, situacao, numeros_sorteados)
        VALUES (v_extracao_id, new.jb_id, v_agora::date, v_agora::time, 'F', '')
        RETURNING sorteio_id INTO v_sorteio_id;

        UPDATE public.mov_jb SET sorteios_ids = v_sorteio_id::varchar(100) WHERE jb_id = new.jb_id;
        new.sorteio_id = v_sorteio_id;
    END IF;
    RETURN new;
END;
$function$;

CREATE OR REPLACE FUNCTION public.func_sorteio_milhar_instanaea(varjbsortid integer)
 RETURNS character varying
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_sorteio_id   integer;
    v_limite_dia   numeric;
    v_limite_col   numeric;
    v_previsao     numeric;
    v_hoje         date := (now() AT TIME ZONE 'America/Sao_Paulo')::date;
    v_soma_ini     numeric;
    v_soma         numeric;
    v_numeros      varchar;
    v_ganhador     varchar := '';
    v_tentativas   integer := 0;
BEGIN
    SELECT mjs.sorteio_id, coalesce(cm.limite_min_sorteio_diario, 0),
           coalesce(cm.limite_min_sorteio_colocacao_diario, 0), mjs.previsao_premio
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id
      JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id AND trim(ij.abreviacao) = 'MINST'
     WHERE mjs.jb_sorteio_id = varjbsortid
      INTO v_sorteio_id, v_limite_dia, v_limite_col, v_previsao;

    IF v_sorteio_id IS NULL THEN
        RETURN v_ganhador;
    END IF;

    -- Uma venda MINST por vez: a soma de prêmios do dia é a trava da banca.
    PERFORM pg_advisory_xact_lock(hashtext('func_sorteio_milhar_instanaea'));

    SELECT coalesce(sum(mjs.sorteado_valor), 0)
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id
      JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id AND trim(ij.abreviacao) = 'MINST'
      JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
     WHERE ms.data_sorteio = v_hoje
      INTO v_soma_ini;

    LOOP
        v_tentativas := v_tentativas + 1;
        IF v_tentativas > 1000 THEN
            RAISE EXCEPTION 'Milhar Instantânea: não foi possível sortear dentro do limite da banca';
        END IF;

        SELECT string_agg(lpad(floor(random() * 10000)::int::text, 4, '0'), ',')
          FROM generate_series(1, 10) INTO v_numeros;
        -- Dispara func_trg_mv_sorteio_regular, que apura as vendas deste sorteio.
        UPDATE mov_sorteio SET numeros_sorteados = v_numeros WHERE sorteio_id = v_sorteio_id;

        SELECT coalesce(sum(mjs.sorteado_valor), 0)
          FROM mov_jb_sorteio mjs
          JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id
          JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id AND trim(ij.abreviacao) = 'MINST'
          JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
         WHERE ms.data_sorteio = v_hoje
          INTO v_soma;

        -- Trava do legado: prêmio novo só se a soma do dia e a previsão do poule cabem nos limites.
        IF v_soma <> v_soma_ini AND (v_soma > v_limite_dia OR v_previsao > v_limite_col) THEN
            UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = v_sorteio_id;
        ELSE
            SELECT sorteado FROM mov_jb_sorteio WHERE jb_sorteio_id = varjbsortid INTO v_ganhador;
            RETURN v_ganhador;
        END IF;
    END LOOP;
END;
$function$;
```

  Observação para quem implementa: no legado, o `UPDATE ... = ''` zera a apuração (o ramo
  `DELETE/UPDATE` de `func_trg_mv_sorteio_regular` reseta `sorteado` quando os números mudam).
  Conferir no teste "nunca ganha" que `sorteado_valor` volta a 0 após a recusa.

- [ ] **Step 4: Aplicar nos dois bancos:**
  `docker exec -i applications_db psql -U postgres -d teste -v ON_ERROR_STOP=1 < app/migrations/2026-12-03_milhar_instantanea.sql`
  (repetir com `-d applications`).
- [ ] **Step 5: Rodar os testes:** PASS.
- [ ] **Step 6:** `schema-banco.md`: linha da migration e parágrafo "Milhar Instantânea" (um
  sorteio `'F'` por item, trava da banca, lock, fuso).
- [ ] **Step 7: Commit** `fix(minst): triggers da milhar instantânea com fuso de São Paulo, lock e extração única`.

### Task 2: `MilharInstantanea` (validação pura)

**Files:**
- Create: `app/service/jb/MilharInstantanea.php`
- Test: `tests/milhar-instantanea.test.php`

**Interfaces:**
- Produces:
  - `MilharInstantanea::SIGLA = 'MINST'`
  - `MilharInstantanea::eh(string $sigla): bool`
  - `MilharInstantanea::validarPalpites(array $palpites): array`: devolve os palpites como
    vieram (strings de 4 dígitos) ou lança `BusinessException`.
  - `MilharInstantanea::validarColocacao(int $ini, int $fim, int $max): void`
  - `MilharInstantanea::extracaoId(PDO $conn): int`: menor extração instantânea, ou
    `BusinessException('Milhar Instantânea não está configurada.')`.
  - `MilharInstantanea::desligada(PDO $conn): bool`: `cfg_parametros.ativo_instantaneo = 'N'`.

- [ ] **Step 1: Testes (falham primeiro):**

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/service/jb/MilharInstantanea.php';

test('MilharInstantanea: reconhece a sigla', function () {
    assertTrue(MilharInstantanea::eh('MINST'));
    assertTrue(!MilharInstantanea::eh('M'));
});
test('MilharInstantanea: aceita milhares de 4 dígitos, inclusive 0000', function () {
    assertSameValue(['0000', '1234'], MilharInstantanea::validarPalpites(['0000', '1234']));
});
test('MilharInstantanea: recusa milhar fora do formato', function () {
    assertThrows(fn () => MilharInstantanea::validarPalpites(['123']), 'Milhar inválida: 123');
    assertThrows(fn () => MilharInstantanea::validarPalpites(['12a4']), 'Milhar inválida: 12a4');
    assertThrows(fn () => MilharInstantanea::validarPalpites([' 1234']), 'Milhar inválida');
});
test('MilharInstantanea: recusa milhar repetida no item', function () {
    assertThrows(fn () => MilharInstantanea::validarPalpites(['1234', '1234']), 'Milhar repetida: 1234');
});
test('MilharInstantanea: colocação de 1 até o máximo da extração', function () {
    MilharInstantanea::validarColocacao(1, 10, 10);
    assertThrows(fn () => MilharInstantanea::validarColocacao(0, 1, 10), 'Colocação inválida');
    assertThrows(fn () => MilharInstantanea::validarColocacao(1, 11, 10), 'Colocação inválida');
    assertThrows(fn () => MilharInstantanea::validarColocacao(5, 2, 10), 'Colocação inválida');
});
```

- [ ] **Step 2: Rodar e ver falhar:**
  `docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'tests/milhar-instantanea.test.php'; exit(runTests());\""`
- [ ] **Step 3: Implementar:**

```php
<?php

/**
 * Milhar Instantânea (MINST): o banco sorteia no ato da venda (func_sorteio_milhar_instanaea).
 * Aqui só a validação do item que a trigger não faz: ela recorta os palpites de 4 em 4.
 */
final class MilharInstantanea
{
    public const SIGLA = 'MINST';

    public static function eh(string $sigla): bool
    {
        return trim($sigla) === self::SIGLA;
    }

    public static function validarPalpites(array $palpites): array
    {
        $vistos = [];
        foreach ($palpites as $p) {
            $p = (string) $p;
            if (!preg_match('/^\d{4}$/', $p)) {
                throw new BusinessException("Milhar inválida: {$p}");
            }
            if (isset($vistos[$p])) {
                throw new BusinessException("Milhar repetida: {$p}");
            }
            $vistos[$p] = true;
        }
        return array_values(array_map('strval', $palpites));
    }

    public static function validarColocacao(int $ini, int $fim, int $max): void
    {
        if ($ini < 1 || $fim > $max || $ini > $fim) {
            throw new BusinessException("Colocação inválida: escolha do 1º ao {$max}º prêmio.");
        }
    }

    public static function extracaoId(PDO $conn): int
    {
        $id = $conn->query("SELECT MIN(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
        if (!$id) {
            throw new BusinessException('Milhar Instantânea não está configurada.');
        }
        return (int) $id;
    }

    /** Sem linha em cfg_parametros = ligada, como os outros jogos. */
    public static function desligada(PDO $conn): bool
    {
        $valor = $conn->query('SELECT ativo_instantaneo FROM cfg_parametros LIMIT 1')->fetchColumn();
        return $valor !== false && trim((string) $valor) === 'N';
    }
}
```

- [ ] **Step 4: Rodar:** PASS. Conferir que o autoload do Adianti acha `app/service/jb/` (as outras
  classes da pasta já são carregadas assim).
- [ ] **Step 5: Commit** `feat(minst): validação do item da milhar instantânea`.

### Task 3: Venda pelo `registrar`, `detalhe` com números e contrato

**Files:**
- Modify: `app/service/rest/BilheteRestService.php` (`registrar`, `detalhe`, `cancelar`)
- Test: `tests/integration/bilhete-minst.test.php`
- Modify: `docs/references/api-contract.md`, `../app-zooloo/docs/references/backend-zooloo.md`

**Interfaces:**
- Consumes: `MilharInstantanea::*` (Task 2) e `mi_com_modalidade` (Task 1, mesmo runner).
- Produces (contrato):
  - `registrar`: o item com modalidade MINST aceita `sorteio_id` ausente ou 0.
  - `detalhe.sorteios[]` ganha `instantanea: bool`,
    `numeros_sorteados: {posicao: int, numero: string, grupo: int|null, grupo_descricao: string|null}[]`
    (vazio se ainda não sorteado; formato de `ResultadoSorteio::numeros`) e
    `sorteado_colocacao: string`. O `detalhe` ganha `premio_total: float` (soma de
    `sorteado_valor` dos sorteios).
  - Erros novos: `Milhar Instantânea não está liberada para venda.`,
    `Milhar Instantânea é vendida em bilhete separado.`, `Milhar inválida: X`,
    `Milhar repetida: X`, `Colocação inválida: ...`,
    `Bilhete de Milhar Instantânea não pode ser cancelado: o sorteio já foi feito.`

- [ ] **Step 1: Testes (falham primeiro)** em `tests/integration/bilhete-minst.test.php`. Usar
  `bm_terminal` e `fx_vendedor` como em `bilhete-dezenas.test.php`:

```php
<?php

declare(strict_types=1);

/** Venda de Milhar Instantânea pelo BilheteRestService contra o banco `teste`. */

function bmi_registrar(array $jogos, ?string $chave = null): array
{
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $data = ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos];
    if ($chave !== null) $data['chave_idempotencia'] = $chave;
    return BilheteRestService::registrar(['_auth' => ['id' => $vendedor['usuario_id']], 'data' => $data]);
}

function bmi_item(int $modalidadeId, array $palpites = ['1234'], int $colFim = 1): array
{
    return ['modalidade_id' => $modalidadeId, 'palpites' => $palpites, 'colocacao_inicial' => 1,
            'colocacao_final' => $colFim, 'valor_palpite' => 1.00, 'rateado' => true];
}

test('bilhete MINST: vende sem sorteio_id e já devolve os 10 números', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $r = bmi_registrar([bmi_item($modalidadeId)]);
        $s = $r['sorteios'][0];
        assertTrue($s['instantanea']);
        assertSameValue(10, count($s['numeros_sorteados']));
        $n = $s['numeros_sorteados'][0];
        assertSameValue(1, $n['posicao']);
        assertTrue((bool) preg_match('/^\d{4}$/', $n['numero']));
        assertSameValue(ResultadoSorteio::grupo($n['numero']), $n['grupo']);
        assertSameValue('MINST', $s['modalidade_sigla']);
        assertTrue(in_array($s['sorteado'], ['S', 'N'], true));
        assertSameValue((float) $s['sorteado_valor'], (float) $r['premio_total']);
    });
});

test('bilhete MINST: dois itens, dois sorteios, sorteios_ids com os dois', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $r = bmi_registrar([bmi_item($modalidadeId, ['1111']), bmi_item($modalidadeId, ['2222'])]);
        $ids = array_map(fn ($s) => $s['sorteio_id'], $r['sorteios']);
        assertSameValue(2, count(array_unique($ids)));
        $jb = $pdo->query("SELECT sorteios_ids, sorteios_quantidade FROM mov_jb WHERE jb_id = {$r['jb_id']}")->fetch(PDO::FETCH_ASSOC);
        sort($ids);
        assertSameValue(implode(',', $ids), $jb['sorteios_ids']);
        assertSameValue(2, (int) $jb['sorteios_quantidade']);
    });
});

test('bilhete MINST: reenvio com a mesma chave não sorteia de novo', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $chave = 'minst-' . bin2hex(random_bytes(6));
        $a = bmi_registrar([bmi_item($modalidadeId)], $chave);
        $b = bmi_registrar([bmi_item($modalidadeId)], $chave);
        assertTrue($b['reenvio']);
        assertSameValue($a['sorteios'][0]['numeros_sorteados'], $b['sorteios'][0]['numeros_sorteados']);
    });
});

test('bilhete MINST: desligada em cfg_parametros não vende', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $tinha = $pdo->query('SELECT COUNT(*) FROM cfg_parametros')->fetchColumn() > 0;
        if (!$tinha) $pdo->exec("INSERT INTO cfg_parametros (ativo_instantaneo) VALUES ('N')");
        $antes = $pdo->query('SELECT ativo_instantaneo FROM cfg_parametros LIMIT 1')->fetchColumn();
        $pdo->exec("UPDATE cfg_parametros SET ativo_instantaneo = 'N'");
        try {
            assertThrows(fn () => bmi_registrar([bmi_item($modalidadeId)]), 'Milhar Instantânea não está liberada para venda.');
        } finally {
            $tinha ? $pdo->exec("UPDATE cfg_parametros SET ativo_instantaneo = " . $pdo->quote((string) $antes))
                   : $pdo->exec('DELETE FROM cfg_parametros');
        }
    });
});

test('bilhete MINST: misturar com Jogo do Bicho é recusado', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) use ($modalidadeId) {
            $milhar = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = 2 AND ativo = 'S' LIMIT 1")->fetchColumn();
            $jb = bmi_item($milhar) + ['sorteio_id' => $sorteioId];
            assertThrows(fn () => bmi_registrar([$jb, bmi_item($modalidadeId)]), 'Milhar Instantânea é vendida em bilhete separado.');
        });
    });
});

test('bilhete MINST: milhar de 3 dígitos e colocação 11 são recusadas', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bmi_registrar([bmi_item($modalidadeId, ['123'])]), 'Milhar inválida: 123');
        assertThrows(fn () => bmi_registrar([bmi_item($modalidadeId, ['1234'], 11)]), 'Colocação inválida');
    });
});

test('bilhete MINST: vendedor não cancela pelo app', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $r = bmi_registrar([bmi_item($modalidadeId)]);
        $vendedor = fx_vendedor($pdo);
        $pdo->exec("UPDATE cad_vendedor SET pode_cancelar = 'S' WHERE vendedor_id = {$vendedor['vendedor_id']}");
        assertThrows(
            fn () => BilheteRestService::cancelar(['_auth' => ['id' => $vendedor['usuario_id']], 'bilhete_id' => $r['jb_id']]),
            'Bilhete de Milhar Instantânea não pode ser cancelado: o sorteio já foi feito.'
        );
    });
});
```

  Se `fx_vendedor` não devolver `vendedor_id`, ajustar pela assinatura real em `fixtures.php`.
  Também restaurar `pode_cancelar` no fim do teste.

- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: `registrar`.** No laço dos jogos, carregar a modalidade **antes** de validar o
  sorteio e separar o ramo MINST:

```php
                $modalidade_id = (int) ($jogo['modalidade_id'] ?? 0);
                if (!$modalidade_id) throw new Exception('modalidade_id inválido');
                $jogo_info = self::getJogoDaModalidade($modalidade_id);
                $instantanea = MilharInstantanea::eh($jogo_info['abreviacao']);

                if ($instantanea)
                {
                    $conn = TTransaction::get();
                    if (trim((string) $jogo_info['jogo_ativo']) !== 'S' || MilharInstantanea::desligada($conn))
                    {
                        throw new BusinessException('Milhar Instantânea não está liberada para venda.');
                    }
                    // O sorteio nasce na venda (func_trg_mov_jb_sorteio_instantaneo); a extração
                    // instantânea só serve de chave aqui e para o máximo de colocações.
                    $sorteio_id = 0;
                    $extracao   = new Extracao(MilharInstantanea::extracaoId($conn));
                    $palpites   = MilharInstantanea::validarPalpites($palpites);
                    MilharInstantanea::validarColocacao($col_ini, $col_fim, (int) $extracao->premiacao_maxima);
                    $temInstantanea = true;
                }
                else
                {
                    if (!$sorteio_id) throw new Exception('sorteio_id inválido');
                    self::validarSorteioAberto($sorteio_id, $vendedor->area_id);
                    $temOutroJogo = true;
                }
                self::validarLimitePalpite($sorteio_id, $modalidade_id, $vendedor->area_id, $valor_palpite);
```

  Manter as validações atuais de modalidade inativa, `SEM_APURACAO`, `validarJogoDaExtracao` (só
  fora do ramo MINST) e cartela. Depois do laço:
  `if (!empty($temInstantanea) && !empty($temOutroJogo)) throw new BusinessException('Milhar Instantânea é vendida em bilhete separado.');`.
  No `$sorteiosMap`, um item MINST não pode ser agrupado com outro pela chave 0. Usar uma lista
  própria (`$instantaneas[] = [...]`) e gravar cada item com `sorteio_id = 0`; a trigger troca.
  Depois de gravar todas as linhas, regravar o cabeçalho:

```php
            if (!empty($temInstantanea))
            {
                // A trigger grava em mov_jb.sorteios_ids só o sorteio da última linha.
                TTransaction::get()->prepare(
                    "UPDATE mov_jb SET sorteios_ids = s.ids, sorteios_quantidade = s.qtd
                       FROM (SELECT string_agg(sorteio_id::text, ',' ORDER BY sorteio_id) AS ids, COUNT(*) AS qtd
                               FROM mov_jb_sorteio WHERE jb_id = :jb) s
                      WHERE jb_id = :jb"
                )->execute([':jb' => $jb_id]);
            }
```

  `$jb->sorteios_ids` inicial para bilhete MINST: `'0'` (é sobrescrito).
- [ ] **Step 4: `detalhe`.** No SELECT, somar `ms.numeros_sorteados`, `js.sorteado_colocacao` e
  `e.extracao_instantanea`. No `array_map`:

```php
                        'instantanea'            => trim((string) $s['extracao_instantanea']) === 'S',
                        // Mesmo formato dos resultados: o app imprime "1 - 4821 06" como no app-base.
                        'numeros_sorteados'      => ResultadoSorteio::numeros($s['numeros_sorteados'], (int) $s['filtro_banca']),
                        'sorteado_colocacao'     => trim((string) ($s['sorteado_colocacao'] ?? '')),
```

  O SELECT também precisa de `e.filtro_banca`. No retorno do `detalhe`, somar
  `'premio_total' => round(array_sum(array_map(fn ($s) => (float) $s['sorteado_valor'], $sorteios)), 2)`.
  Os campos novos valem para todo bilhete. Num sorteio de JB ainda aberto, `numeros_sorteados` vem `[]`.

- [ ] **Step 5: `cancelar`.** Depois de conferir dono e "já cancelado":

```php
            $instantaneo = TTransaction::get()->prepare(
                "SELECT 1 FROM mov_jb_sorteio js
                   JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                   JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                  WHERE js.jb_id = :jb AND e.extracao_instantanea = 'S' LIMIT 1"
            );
            $instantaneo->execute([':jb' => $jb_id]);
            if ($instantaneo->fetchColumn())
            {
                // O resultado já saiu na venda: cancelar depois seria escolher só os perdedores.
                throw new BusinessException('Bilhete de Milhar Instantânea não pode ser cancelado: o sorteio já foi feito.');
            }
```

- [ ] **Step 6: Rodar** `bilhete-minst` e a suíte de bilhete inteira (`bilhete-*.test.php`): PASS.
- [ ] **Step 7: Contrato.** Em `api-contract.md`, na seção do `BilheteRestService`: MINST sem
  `sorteio_id`, bilhete separado, colocação 1–10, campos novos do `detalhe` (valem para todo
  bilhete), erros novos e cancelamento proibido. Avisar em
  `../app-zooloo/docs/references/backend-zooloo.md`. Notas para o app, tiradas do app-base:
  - entrada própria no menu e carrinho só de MINST;
  - sem escolha de sorteio;
  - loader "Aguarde o sorteio...";
  - em erro de rede, reenviar com a mesma `chave_idempotencia`;
  - pule com o bloco "Resultado JI" (`posicao - numero grupo`), a frase "parabéns !" ou "Tente a
    sorte novamente!" e "Prêmio: {premio_total}".
- [ ] **Step 8: Commit** `feat(minst): venda de milhar instantânea pelo app com resultado no ato`.

### Task 4: Listagens para o app (modalidades e resultados)

**Files:**
- Modify: `app/service/rest/ModalidadeRestService.php` (`listar`)
- Modify: `app/service/jb/ResultadoSorteio.php` (`listar`)
- Test: `tests/integration/bilhete-minst.test.php` (acrescentar) e `tests/integration/resultado-rest.test.php`

**Interfaces:**
- Produces: `ModalidadeRestService::listar` omite MINST quando `MilharInstantanea::desligada()`.
  `ResultadoSorteio::listar` ignora `e.extracao_instantanea = 'S'`.

- [ ] **Step 1: Testes (falham primeiro):**

```php
test('modalidades: MINST some da lista quando desligada', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId) {
        $ids = fn () => array_column(ModalidadeRestService::listar(['filtro_banca' => 1]), 'modalidade_id');
        assertTrue(in_array($modalidadeId, $ids(), true));
        // desligar como no teste "desligada em cfg_parametros" (mesmo try/finally)
        // ...
        assertTrue(!in_array($modalidadeId, $ids(), true));
    });
});

test('resultados: sorteio instantâneo não aparece nos recentes', function () {
    mi_com_modalidade(function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        fx_vincular_area($pdo, $extracaoId, fx_vendedor($pdo)['area_id']);
        bmi_registrar([bmi_item($modalidadeId)]);
        $hoje = $pdo->query("SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date::text")->fetchColumn();
        $lista = ResultadoSorteio::listar($pdo, (int) fx_vendedor($pdo)['area_id'], $hoje, 1);
        assertSameValue([], array_values(array_filter($lista, fn ($r) => $r['extracao_id'] === $extracaoId)));
    });
});
```

  Extrair o liga/desliga de `cfg_parametros` do teste da Task 3 para `bmi_com_instantanea(string $valor, callable $fn)`
  e usar nos dois testes (sem o `// ...`).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3:** em `ModalidadeRestService::listar`, depois do fetch:
  `if (MilharInstantanea::desligada($conn)) $rows = array_values(array_filter($rows, fn ($r) => !MilharInstantanea::eh($r['abreviacao'])));`.
  Em `ResultadoSorteio::listar`, `AND e.extracao_instantanea = 'N'` no WHERE.
- [ ] **Step 4: Rodar:** PASS.
- [ ] **Step 5:** `api-contract.md`: `listar` (MINST só quando ligada) e `recentes` (sem a
  instantânea).
- [ ] **Step 6: Commit** `feat(minst): modalidades e resultados do app respeitam a milhar instantânea`.

### Task 5: Painel — modalidade, resultado e extração

**Files:**
- Modify: `app/control/modalidade/ModalidadeForm.php`
- Modify: `app/control/resultado/ResultadoList.php`
- Modify: `app/control/extracao/ExtracaoList.php`
- Test: `tests/integration/modalidade-form.test.php`, `tests/integration/resultado-list.test.php`,
  `tests/integration/extracao-list.test.php` (seguir o padrão de cada arquivo)

**Interfaces:**
- Consumes: `Modalidade::MILHAR_INSTANTANEA` (= 22, já existe).

- [ ] **Step 1: Testes (falham primeiro):**
  - `modalidade-form`: salvar modalidade do jogo 22 sem `limite_min_sorteio_diario` lança
    "Informe o máximo de prêmios diários e o máximo de prêmio por poule da Milhar Instantânea".
    Com os dois limites > 0, salva e grava os dois.
  - `resultado-list`: a criteria da lista não traz sorteio da extração instantânea.
  - `extracao-list`: a lista não traz a extração instantânea (ela é criada e mantida pelo banco).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: `ModalidadeForm`.** Dois `TNumeric`: `limite_min_sorteio_diario` ("Máximo de
  prêmios diários") e `limite_min_sorteio_colocacao_diario` ("Máximo de prêmio por poule"), com
  dica "Acima disso o sorteio instantâneo é refeito até sair sem prêmio. Sem valor, a Milhar
  Instantânea nunca paga". Em `onChangeJogo`, mostrar só quando
  `$param['jogo_id'] == Modalidade::MILHAR_INSTANTANEA`, via `TQuickForm::showField/hideField`
  (como o `multiplicadorColocacao01` das motos). Em `onSave`, gravar os dois e validar > 0 quando
  o jogo for 22. No `onEdit`, disparar a mesma visibilidade.
- [ ] **Step 4: `ResultadoList`.** Linha 52: `WHERE filtro_banca = 1 AND extracao_instantanea = 'N'`.
  No combo (linha 71): `AND filtro_banca = 1` passa a ser
  `AND filtro_banca = 1 AND extracao_id NOT IN (SELECT extracao_id FROM cad_extracao WHERE extracao_instantanea = 'S')`.
- [ ] **Step 5: `ExtracaoList`.** Linha 48: somar `new TFilter('extracao_instantanea', '=', 'N')`.
- [ ] **Step 6: Rodar:** PASS.
- [ ] **Step 7: Commit** `feat(minst): painel com limites da milhar instantânea e sem extração instantânea no resultado`.

### Task 6: Docs, smoke e fechamento

**Files:**
- Modify: `docs/product-specs/dominio.md` (seção "Milhar Instantânea": sorteio no ato, trava,
  limites, cancelamento proibido, bilhete separado)
- Modify: `docs/references/comparativo-allsystem-zooloo.md` (MINST: paridade feita)
- Modify: `docs/exec-plans/tech-debt.md`
- Modify: `docs/exec-plans/README.md`

- [ ] `tech-debt.md`, itens novos:
  - Bilhete MINST cancelado pelo painel mantém o prêmio já apurado (igual ao legado).
  - Lock global serializa todas as vendas MINST da banca. Revisar se o volume crescer.
  - `cfg_area_extracao` não se aplica à MINST: vende em toda área (igual ao legado).
  - Janela de venda da MINST por área (o app-base tinha `strHoraCobrancaInicialJI/FinalJI`; o
    allsystem não tem).
  - Pule reduzida da MINST (`bitPuleReduzidaJI` no app-base): decisão do app, sem campo no backend.
- [ ] Smoke em `applications`: no painel, cadastrar a modalidade MINST com multiplicador e os dois
  limites e conferir que nasce uma única extração instantânea. Ligar `ativo_instantaneo`. Vender
  por `curl` no `rest.php` com o token de um vendedor de teste e conferir `numeros_sorteados` no
  retorno.
- [ ] `composer check` verde no container `applications_www`.
- [ ] Plano para `completed/`, `README.md` atualizado e plano do app criado em
  `../app-zooloo/docs/exec-plans/active/` apontando para o contrato.
- [ ] Commit `docs(minst): domínio, paridade e dívidas da milhar instantânea`.

## Log de progresso

- 2026-12-03: legado levantado (triggers da `mudanca_05`, dump `jb2`, telas Angular). Plano
  escrito. App legado (`app-base`, APK descompilado) levantado: confirma bilhete separado e
  sem escolha de sorteio; trouxe o formato do resultado no pule, o "não reenviar" e a janela de
  venda (fica como dívida). Aguardando confirmação das decisões 1–11.
