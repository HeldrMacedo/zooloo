---
created: 2026-12-04
status: concluido
branch: feat/pagamento-premio
---

# Pagamento de bilhete premiado: backend

> **Para agentes:** use superpowers:subagent-driven-development ou superpowers:executing-plans
> para executar tarefa a tarefa. Passos com checkbox (`- [ ]`).

**Objetivo:** o vendedor dono do bilhete consulta e registra pelo app o pagamento dos prêmios
apurados, de forma idempotente, com prazo configurável; o painel web passa a usar a mesma regra.

**Arquitetura:** regra única em `app/service/jb/PagamentoPremio.php` (recebe `PDO` e datas
de fora, como `ResultadoSorteio`), exposta por `PremioRestService` (`situacao`, `pagar`) e usada
pelo `PremiacaoList`. A migration grava quem, quando e com que chave cada item foi pago, e o prazo
em `cfg_parametros`.

**Stack:** PHP 8.2, Adianti 8.1, PostgreSQL 15, harness próprio (`tests/bootstrap.php`).

**Spec:** `../app-zooloo/docs/design-docs/pagamento-premio.md` (outro repo).
Plano do app (consome este contrato): `../app-zooloo/docs/exec-plans/active/2026-11-26-pagamento-premio.md`.

## Restrições globais

- Só o vendedor que vendeu paga pelo app. Bilhete de outro vendedor responde `Bilhete não encontrado`.
- Prazo: `cfg_parametros.dias_prazo_premio`, padrão 90, contado da `mov_sorteio.data_sorteio` de cada item.
- Sem imposto e sem dados do apostador. Só dinheiro.
- Paga de uma vez todos os itens `sorteado = 'S'`, não pagos e dentro do prazo.
- Escopo `mov_jb` (JB, Lotinha, Quininha, Seninha). Bilhetinho fora.
- Datas: "hoje" e "agora" vêm do PHP em `America/Sao_Paulo`, nunca `now()`/`CURRENT_DATE` do banco (UTC).
- Testes automatizados só no banco `teste`. Migration aplicada em `applications` e `teste`.

## Foco de revisão

- Dois toques/retries simultâneos com a mesma chave: um paga, o outro devolve o mesmo comprovante
  (`FOR UPDATE` no `mov_jb`). Teste: Tarefa 3, "reenvio com a mesma chave".
- Chave nova sobre bilhete já pago: `Prêmio já pago em ...`, nunca paga duas vezes. Teste: Tarefa 3.
- Item premiado depois de um pagamento parcial é pago numa segunda chamada, sem repagar o primeiro.
  Teste: Tarefa 3, "pagamento parcial".
- Pagamentos antigos do painel (sem `pago_em`) aparecem como `Prêmio já pago` sem data. Teste:
  Tarefa 2, `motivo` com `pago_em` nulo.
- `cfg_parametros` sem linha (banco `teste`) usa 90 dias. Teste: Tarefa 3, "prazo padrão".

## Arquivos

- Criar `app/migrations/2026-12-04_pagamento_premio.sql` — colunas de pagamento e prazo.
- Criar `app/service/jb/PagamentoPremio.php` — regra (situação, pagar, comprovante).
- Criar `app/service/rest/PremioRestService.php` — REST fino.
- Criar `tests/pagamento-premio.test.php` — unidade (funções puras).
- Criar `tests/integration/pagamento-premio.test.php` — integração (banco `teste`).
- Modificar `app/model/entities/MovJbSorteio.php`, `app/model/entities/Parametros.php` — atributos novos.
- Modificar `app/control/parametros/ParametrosForm.php` — campo do prazo.
- Modificar `app/control/premiacao/PremiacaoList.php` — `onConfirmPagar` usa `PagamentoPremio`.
- Modificar `app/service/rest/BilheteRestService.php` — `detalhe` devolve `sorteado_pago`.
- Modificar `tests/rest-services-validation.test.php` — validações do `PremioRestService`.
- Modificar `tests/coverage-targets.php` — gate de cobertura dos dois arquivos novos.
- Docs: `docs/references/api-contract.md`, `docs/references/schema-banco.md`,
  `docs/references/comparativo-allsystem-zooloo.md`, `docs/exec-plans/README.md`.

---

### Tarefa 1: migration e entidades

**Arquivos:** criar `app/migrations/2026-12-04_pagamento_premio.sql`; modificar
`app/model/entities/MovJbSorteio.php`, `app/model/entities/Parametros.php`,
`app/control/parametros/ParametrosForm.php`, `docs/references/schema-banco.md`.

**Produz:** colunas `mov_jb_sorteio.pago_em timestamp`, `pago_usuario_id integer` (FK
`system_users`), `pagamento_chave varchar(64)`; `cfg_parametros.dias_prazo_premio integer NOT NULL DEFAULT 90`.

- [x] **Passo 1: escrever a migration**

```sql
-- Pagamento de prêmio pelo app (PremioRestService) e pelo painel (PremiacaoList): grava quando,
-- quem e com que chave de idempotência cada item premiado foi pago. Itens pagos antes desta
-- migration ficam com as três colunas NULL.
-- dias_prazo_premio: prazo para pagar, contado da data do sorteio de cada item.
-- Spec: ../app-zooloo/docs/design-docs/pagamento-premio.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-04_pagamento_premio.sql

ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pago_em timestamp;
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pago_usuario_id integer;
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pagamento_chave varchar(64);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_jb_sorteio_pago_usuario') THEN
        ALTER TABLE mov_jb_sorteio
            ADD CONSTRAINT fk_jb_sorteio_pago_usuario FOREIGN KEY (pago_usuario_id) REFERENCES system_users (id);
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_mov_jb_sorteio_pagamento_chave
    ON mov_jb_sorteio (jb_id, pagamento_chave) WHERE pagamento_chave IS NOT NULL;

ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS dias_prazo_premio integer NOT NULL DEFAULT 90;
```

- [x] **Passo 2: aplicar nos dois bancos e conferir**

```bash
for db in applications teste; do
  docker exec -i applications_db psql -U postgres -d $db -v ON_ERROR_STOP=1 < app/migrations/2026-12-04_pagamento_premio.sql
done
docker exec applications_db psql -U postgres -d teste -c "\d mov_jb_sorteio" | grep -E "pago_em|pago_usuario_id|pagamento_chave"
```

Esperado: as três colunas listadas. Rodar de novo não dá erro (idempotente).

- [x] **Passo 3: atributos nas entidades**

Em `MovJbSorteio.php`, depois de `parent::addAttribute('sorteado_valor_pago');`:

```php
        parent::addAttribute('pago_em');
        parent::addAttribute('pago_usuario_id');
        parent::addAttribute('pagamento_chave');
```

Em `Parametros.php`, depois do último `addAttribute`:

```php
        parent::addAttribute('dias_prazo_premio');
```

- [x] **Passo 4: campo no `ParametrosForm`**

Junto dos campos da coleta:

```php
        // Pagamento de prêmio: dias após o sorteio em que o prêmio ainda pode ser pago.
        $dias_prazo_premio = new TEntry('dias_prazo_premio');
```

No bloco de `setSize`: `$dias_prazo_premio->setSize('100%');`. No layout, depois da linha do
"Início da coleta":

```php
        $this->form->addFields([new TLabel('Prazo para pagar prêmio (dias)')], [$dias_prazo_premio]);
```

No `onSave`, depois da validação das versões do app:

```php
            if (!ctype_digit((string) $data->dias_prazo_premio) || (int) $data->dias_prazo_premio < 1) {
                throw new Exception('O prazo para pagar prêmio deve ser um número de dias maior que zero.');
            }
```

- [x] **Passo 5: registrar em `schema-banco.md`**

Depois do item de `2026-12-02_cfg_parametros_app_versao.sql`:

```markdown
- `app/migrations/2026-12-04_pagamento_premio.sql` — pagamento de prêmio (`PagamentoPremio`,
  `PremioRestService`, `PremiacaoList`): `mov_jb_sorteio` ganha `pago_em timestamp`,
  `pago_usuario_id integer` (FK `system_users`) e `pagamento_chave varchar(64)` (chave de
  idempotência do pagamento; índice parcial `(jb_id, pagamento_chave)`). Itens pagos antes ficam
  com as três `NULL`. `cfg_parametros.dias_prazo_premio integer NOT NULL DEFAULT 90` (prazo contado
  da data do sorteio; editável em Parâmetros do Sistema). Idempotente; aplicada em `applications` e
  `teste`. **Aplicar antes de publicar o código**: sem as colunas, `situacao`/`pagar` falham com 500.
```

- [x] **Passo 6: lint e commit**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && composer lint"
git add app/migrations/2026-12-04_pagamento_premio.sql app/model/entities/MovJbSorteio.php app/model/entities/Parametros.php app/control/parametros/ParametrosForm.php docs/references/schema-banco.md
git commit -m "feat(premio): colunas de pagamento e prazo do prêmio"
```

---

### Tarefa 2: `PagamentoPremio` — funções puras

**Arquivos:** criar `app/service/jb/PagamentoPremio.php`, `tests/pagamento-premio.test.php`.

**Produz:**
- `PagamentoPremio::PRAZO_PADRAO = 90`
- `PagamentoPremio::validarChave($valor): string` — lança `BusinessException`
  `chave_idempotencia é obrigatória` / `chave_idempotencia inválida`.
- `PagamentoPremio::prazoAte(string $data_sorteio, int $dias): string` (`Y-m-d`).
- `PagamentoPremio::motivo(string $cancelado, array $itens): ?string` — `null` quando há item a
  pagar; itens no formato de `situacao` (`pago`, `pago_em`, `prazo_ate`, `expirado`).

- [x] **Passo 1: teste que falha**

`tests/pagamento-premio.test.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/lib/util/BusinessException.php';
require_once __DIR__ . '/../app/service/jb/PagamentoPremio.php';

function pp_item(array $over = []): array
{
    return array_merge(
        ['pago' => 'N', 'pago_em' => null, 'prazo_ate' => '2027-03-04', 'expirado' => false],
        $over
    );
}

test('PagamentoPremio: validarChave aceita UUID e recusa vazio ou formato inválido', function () {
    assertSameValue('p-abc12345', PagamentoPremio::validarChave(' p-abc12345 '));
    assertThrows(fn () => PagamentoPremio::validarChave(null), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PagamentoPremio::validarChave(''), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PagamentoPremio::validarChave('curta'), 'chave_idempotencia inválida');
    assertThrows(fn () => PagamentoPremio::validarChave('tem espaço no meio'), 'chave_idempotencia inválida');
    assertThrows(fn () => PagamentoPremio::validarChave(str_repeat('a', 65)), 'chave_idempotencia inválida');
});

test('PagamentoPremio: prazoAte soma os dias à data do sorteio', function () {
    assertSameValue('2027-03-04', PagamentoPremio::prazoAte('2026-12-04', 90));
    assertSameValue('2026-12-05', PagamentoPremio::prazoAte('2026-12-04', 1));
});

test('PagamentoPremio: motivo null quando há item a pagar, mesmo com outros pagos ou vencidos', function () {
    assertSameValue(null, PagamentoPremio::motivo('N', [pp_item()]));
    assertSameValue(null, PagamentoPremio::motivo('N', [
        pp_item(['pago' => 'S', 'pago_em' => '2026-12-04 10:00:00']),
        pp_item(['expirado' => true]),
        pp_item(),
    ]));
});

test('PagamentoPremio: motivo na ordem cancelado, não premiado, vencido, já pago', function () {
    assertSameValue('Bilhete cancelado', PagamentoPremio::motivo('S', [pp_item()]));
    assertSameValue('Bilhete não premiado', PagamentoPremio::motivo('N', []));
    assertSameValue(
        'Prazo de pagamento expirado em 04/03/2027',
        PagamentoPremio::motivo('N', [pp_item(['expirado' => true])])
    );
    assertSameValue(
        'Prêmio já pago em 04/12/2026 10:05',
        PagamentoPremio::motivo('N', [
            pp_item(['pago' => 'S', 'pago_em' => '2026-12-03 09:00:00']),
            pp_item(['pago' => 'S', 'pago_em' => '2026-12-04 10:05:33']),
        ])
    );
});

test('PagamentoPremio: pago pelo painel antes da migration (sem pago_em) diz só "já pago"', function () {
    assertSameValue('Prêmio já pago', PagamentoPremio::motivo('N', [pp_item(['pago' => 'S'])]));
});
```

- [x] **Passo 2: rodar e ver falhar**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'tests/pagamento-premio.test.php'; exit(runTests());\""
```

Esperado: erro fatal `Failed opening required '.../PagamentoPremio.php'`.

- [x] **Passo 3: implementar o mínimo**

`app/service/jb/PagamentoPremio.php` (os métodos com banco entram na Tarefa 3):

```php
<?php

/**
 * Pagamento de bilhete premiado: regra única do app (PremioRestService) e do painel
 * (PremiacaoList). Só o vendedor que vendeu paga pelo app; paga de uma vez todos os itens
 * premiados, não pagos e dentro do prazo (`cfg_parametros.dias_prazo_premio`, contado da data
 * do sorteio). O pagamento é idempotente pela chave gerada pelo cliente.
 * Spec: ../app-zooloo/docs/design-docs/pagamento-premio.md
 */
class PagamentoPremio
{
    public const PRAZO_PADRAO = 90;

    public static function validarChave($valor): string
    {
        $chave = trim((string) ($valor ?? ''));
        if ($chave === '') throw new BusinessException('chave_idempotencia é obrigatória');
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $chave))
        {
            throw new BusinessException('chave_idempotencia inválida');
        }
        return $chave;
    }

    /** Último dia (`Y-m-d`) em que o prêmio do sorteio ainda pode ser pago. */
    public static function prazoAte(string $data_sorteio, int $dias): string
    {
        return (new DateTimeImmutable($data_sorteio))->modify("+{$dias} day")->format('Y-m-d');
    }

    /**
     * Por que o bilhete não pode ser pago agora, ou `null` se há item a pagar. Itens no formato
     * de `situacao`. Com pagos e vencidos misturados (nada a pagar), vale o vencido.
     */
    public static function motivo(string $cancelado, array $itens): ?string
    {
        if ($cancelado === 'S') return 'Bilhete cancelado';
        if (empty($itens)) return 'Bilhete não premiado';

        $a_pagar = array_filter($itens, fn ($i) => $i['pago'] !== 'S' && !$i['expirado']);
        if (!empty($a_pagar)) return null;

        $vencidos = array_filter($itens, fn ($i) => $i['pago'] !== 'S' && $i['expirado']);
        if (!empty($vencidos))
        {
            $prazo = max(array_column($vencidos, 'prazo_ate'));
            return 'Prazo de pagamento expirado em ' . (new DateTimeImmutable($prazo))->format('d/m/Y');
        }

        $datas = array_filter(array_column($itens, 'pago_em'));
        if (empty($datas)) return 'Prêmio já pago';
        return 'Prêmio já pago em ' . (new DateTimeImmutable(max($datas)))->format('d/m/Y H:i');
    }
}
```

- [x] **Passo 4: rodar e ver passar**

Mesmo comando do Passo 2. Esperado: `Passed: 5 | Failed: 0`.

- [x] **Passo 5: commit**

```bash
git add app/service/jb/PagamentoPremio.php tests/pagamento-premio.test.php
git commit -m "feat(premio): regras puras do pagamento de prêmio"
```

---

### Tarefa 3: `PagamentoPremio` — situação e pagar (banco)

**Arquivos:** modificar `app/service/jb/PagamentoPremio.php`; criar `tests/integration/pagamento-premio.test.php`.

**Consome:** `validarChave`, `prazoAte`, `motivo` (Tarefa 2); colunas da Tarefa 1.

**Produz:**
- `PagamentoPremio::prazoDias(PDO $conn): int`
- `PagamentoPremio::situacao(PDO $conn, int $jb_id, int $vendedor_id, string $hoje): array` →
  `{ jb_id, bilhete_numero, string_autorizacao, cancelado, itens[], total_a_pagar, pode_pagar, motivo }`;
  item: `{ jb_sorteio_id, data_sorteio, extracao_descricao, modalidade_apresentacao, palpites[],
  sorteado_colocacao, sorteado_valor, pago, pago_em, prazo_ate, expirado }`.
- `PagamentoPremio::pagar(PDO $conn, int $jb_id, int $vendedor_id, int $usuario_id, $chave, string $agora): array` →
  `{ jb_id, bilhete_numero, string_autorizacao, vendedor_nome, itens[], total_pago, pago_em, reenvio }`;
  item: `{ jb_sorteio_id, data_sorteio, extracao_descricao, modalidade_apresentacao, palpites[],
  sorteado_colocacao, sorteado_valor }`. `$agora` = `Y-m-d H:i:s` em São Paulo.

- [x] **Passo 1: testes de integração que falham**

`tests/integration/pagamento-premio.test.php` (helpers `bi_*` em `bilhete-idempotencia.test.php`,
`fd_*` em `fechamento-dia.test.php`, `bm_*` em `bilhete-modalidades.test.php`):

```php
<?php

declare(strict_types=1);

/**
 * Pagamento de prêmio (PagamentoPremio e PremioRestService) no banco `teste`. A apuração é
 * simulada com UPDATE em mov_jb_sorteio (não dispara a trigger de palpites).
 */

/** Vende um bilhete com dois itens (dois palpites em jogos separados) no sorteio. */
function pp_vender2(PDO $pdo, int $sorteioId): array
{
    $vendedor = fx_vendedor($pdo);
    $jogo = fn (string $palpite) => [
        'sorteio_id' => $sorteioId, 'modalidade_id' => fd_modalidade_mb($pdo), 'palpites' => [$palpite],
        'colocacao_inicial' => 1, 'colocacao_final' => 1, 'valor_palpite' => 1.00,
    ];
    return BilheteRestService::registrar([
        '_auth' => ['id' => $vendedor['usuario_id']],
        'data' => ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => [$jogo('1234'), $jogo('5678')]],
    ]);
}

function pp_premiar(PDO $pdo, int $jbSorteioId, float $valor): void
{
    $pdo->prepare("UPDATE mov_jb_sorteio SET sorteado = 'S', sorteado_valor = ?, sorteado_colocacao = '1' WHERE jb_sorteio_id = ?")
        ->execute([$valor, $jbSorteioId]);
}

/** jb_sorteio_id dos itens, em ordem crescente (o detalhe ordena por sorteio e modalidade). */
function pp_ids(array $bilhete): array
{
    $ids = array_column($bilhete['sorteios'], 'jb_sorteio_id');
    sort($ids);
    assertSameValue(2, count($ids), 'pp_vender2 deve gravar dois itens');
    return $ids;
}

function pp_agora(): string
{
    return (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
}

function pp_pagar(PDO $pdo, array $bilhete, string $chave, ?string $agora = null): array
{
    $v = fx_vendedor($pdo);
    return PagamentoPremio::pagar($pdo, $bilhete['jb_id'], $v['vendedor_id'], $v['usuario_id'], $chave, $agora ?? pp_agora());
}

test('pagamento de prêmio: situacao lista os premiados e o total a pagar', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_premiar($pdo, $c, 30.00);

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], fx_hoje());
        assertSameValue(true, $s['pode_pagar']);
        assertSameValue(null, $s['motivo']);
        assertSameValue(80.0, $s['total_a_pagar']);
        assertSameValue(2, count($s['itens']));
        assertSameValue('N', $s['itens'][0]['pago']);
        assertSameValue(false, $s['itens'][0]['expirado']);
    });
});

test('pagamento de prêmio: paga tudo de uma vez e grava data, usuário e chave', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_premiar($pdo, $c, 30.00);
        $chave = bi_chave();

        $r = pp_pagar($pdo, $b, $chave, '2026-12-04 10:05:33');
        assertSameValue(false, $r['reenvio']);
        assertSameValue(80.0, $r['total_pago']);
        assertSameValue('2026-12-04 10:05:33', $r['pago_em']);
        assertSameValue(2, count($r['itens']));

        $linhas = $pdo->query("SELECT sorteado_pago, sorteado_valor_pago::float AS vp, pago_usuario_id, pagamento_chave
                               FROM mov_jb_sorteio WHERE jb_id = {$b['jb_id']} ORDER BY jb_sorteio_id")->fetchAll();
        foreach ($linhas as $l) {
            assertSameValue('S', $l['sorteado_pago']);
            assertSameValue(fx_vendedor($pdo)['usuario_id'], (int) $l['pago_usuario_id']);
            assertSameValue($chave, $l['pagamento_chave']);
        }
        assertSameValue([50.0, 30.0], array_map('floatval', array_column($linhas, 'vp')));
    });
});

test('pagamento de prêmio: reenvio com a mesma chave devolve o mesmo comprovante', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $chave = bi_chave();

        $primeiro = pp_pagar($pdo, $b, $chave, '2026-12-04 10:05:33');
        $reenvio = pp_pagar($pdo, $b, $chave, '2026-12-04 10:09:00');
        assertSameValue(true, $reenvio['reenvio']);
        $reenvio['reenvio'] = false;
        assertSameValue($primeiro, $reenvio);
    });
});

test('pagamento de prêmio: chave nova sobre bilhete pago dá "já pago"', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        pp_pagar($pdo, $b, bi_chave(), '2026-12-04 10:05:33');

        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Prêmio já pago em 04/12/2026 10:05');
    });
});

test('pagamento de prêmio: pagamento parcial paga só o item premiado depois', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        [$a, $c] = pp_ids($b);
        pp_premiar($pdo, $a, 50.00);
        pp_pagar($pdo, $b, bi_chave());

        pp_premiar($pdo, $c, 30.00);
        $r = pp_pagar($pdo, $b, bi_chave());
        assertSameValue(30.0, $r['total_pago']);
        assertSameValue([$c], array_column($r['itens'], 'jb_sorteio_id'));
    });
});

test('pagamento de prêmio: não premiado, cancelado e outro vendedor', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Bilhete não premiado');

        $v = fx_vendedor($pdo);
        assertThrows(
            fn () => PagamentoPremio::pagar($pdo, $b['jb_id'], $v['vendedor_id'] + 999999, $v['usuario_id'], bi_chave(), pp_agora()),
            'Bilhete não encontrado'
        );

        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $pdo->prepare("UPDATE mov_jb SET cancelado = 'S' WHERE jb_id = ?")->execute([$b['jb_id']]);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave()), 'Bilhete cancelado');
    });
});

test('pagamento de prêmio: prazo padrão de 90 dias, vencido não paga', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $dataSorteio = (string) $pdo->query("SELECT data_sorteio::text FROM mov_sorteio WHERE sorteio_id = {$sorteioId}")->fetchColumn();
        $prazo = PagamentoPremio::prazoAte($dataSorteio, PagamentoPremio::prazoDias($pdo));
        $depois = (new DateTimeImmutable($prazo))->modify('+1 day')->format('Y-m-d');

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], $prazo);
        assertSameValue(true, $s['pode_pagar'], 'no último dia ainda paga');

        $s = PagamentoPremio::situacao($pdo, $b['jb_id'], fx_vendedor($pdo)['vendedor_id'], $depois);
        assertSameValue(false, $s['pode_pagar']);
        assertSameValue(true, $s['itens'][0]['expirado']);
        assertSameValue(0.0, $s['total_a_pagar']);
        assertThrows(fn () => pp_pagar($pdo, $b, bi_chave(), $depois . ' 08:00:00'), 'Prazo de pagamento expirado');
    });
});

test('pagamento de prêmio: prazoDias lê cfg_parametros e cai em 90 sem linha', function () {
    $pdo = fx_pdo();
    $id = $pdo->query('SELECT parametros_id FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
    $criada = false;
    if ($id === false) {
        assertSameValue(PagamentoPremio::PRAZO_PADRAO, PagamentoPremio::prazoDias($pdo));
        $id = (int) $pdo->query("INSERT INTO cfg_parametros (nome_banca) VALUES ('Teste prazo prêmio') RETURNING parametros_id")->fetchColumn();
        $criada = true;
    }
    $antes = (int) $pdo->query("SELECT dias_prazo_premio FROM cfg_parametros WHERE parametros_id = {$id}")->fetchColumn();
    try {
        $pdo->exec("UPDATE cfg_parametros SET dias_prazo_premio = 7 WHERE parametros_id = {$id}");
        assertSameValue(7, PagamentoPremio::prazoDias($pdo));
    } finally {
        if ($criada) {
            $pdo->exec("DELETE FROM cfg_parametros WHERE parametros_id = {$id}");
        } else {
            $pdo->exec("UPDATE cfg_parametros SET dias_prazo_premio = {$antes} WHERE parametros_id = {$id}");
        }
    }
});
```

- [x] **Passo 2: rodar e ver falhar**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && composer test:integration" 2>&1 | grep -E "pagamento de prêmio|Total"
```

Esperado: `[FAIL] pagamento de prêmio: ...` com `Call to undefined method PagamentoPremio::situacao()`
(e `pagar`, `prazoDias`).

- [x] **Passo 3: implementar**

Acrescentar a `PagamentoPremio` (antes do `}` final):

```php
    public static function prazoDias(PDO $conn): int
    {
        $dias = $conn->query('SELECT dias_prazo_premio FROM cfg_parametros ORDER BY parametros_id LIMIT 1')->fetchColumn();
        return $dias === false || $dias === null ? self::PRAZO_PADRAO : (int) $dias;
    }

    /** Itens premiados do bilhete do vendedor, com o que falta pagar. `$hoje` = `Y-m-d` em São Paulo. */
    public static function situacao(PDO $conn, int $jb_id, int $vendedor_id, string $hoje): array
    {
        $jb = self::bilhete($conn, $jb_id, $vendedor_id, false);
        $itens = self::itensPremiados($conn, $jb_id, self::prazoDias($conn), $hoje);
        $motivo = self::motivo($jb['cancelado'], $itens);
        $a_pagar = array_filter($itens, fn ($i) => $i['pago'] !== 'S' && !$i['expirado']);

        return [
            'jb_id'              => (int) $jb['jb_id'],
            'bilhete_numero'     => (int) $jb['bilhete_numero'],
            'string_autorizacao' => $jb['string_autorizacao'],
            'cancelado'          => $jb['cancelado'],
            'itens'              => $itens,
            'total_a_pagar'      => $motivo === null ? round(array_sum(array_column($a_pagar, 'sorteado_valor')), 2) : 0.0,
            'pode_pagar'         => $motivo === null,
            'motivo'             => $motivo,
        ];
    }

    /**
     * Paga os itens premiados, não pagos e no prazo. Reenvio com a mesma chave devolve o
     * comprovante gravado (`reenvio: true`) sem revalidar. `$agora` = `Y-m-d H:i:s` em São Paulo.
     * Chamar dentro de transação: o `FOR UPDATE` no mov_jb serializa pagamentos do mesmo bilhete.
     */
    public static function pagar(PDO $conn, int $jb_id, int $vendedor_id, int $usuario_id, $chave, string $agora): array
    {
        $chave = self::validarChave($chave);
        $jb = self::bilhete($conn, $jb_id, $vendedor_id, true);

        $usada = $conn->prepare('SELECT 1 FROM mov_jb_sorteio WHERE jb_id = :jb AND pagamento_chave = :chave LIMIT 1');
        $usada->execute([':jb' => $jb_id, ':chave' => $chave]);
        if ($usada->fetchColumn())
        {
            return self::comprovante($conn, $jb, $chave, true);
        }

        $itens = self::itensPremiados($conn, $jb_id, self::prazoDias($conn), substr($agora, 0, 10));
        $motivo = self::motivo($jb['cancelado'], $itens);
        if ($motivo !== null) throw new BusinessException($motivo);

        $ids = array_column(array_filter($itens, fn ($i) => $i['pago'] !== 'S' && !$i['expirado']), 'jb_sorteio_id');
        $conn->prepare(
            "UPDATE mov_jb_sorteio
                SET sorteado_pago = 'S', sorteado_valor_pago = sorteado_valor,
                    pago_em = :agora, pago_usuario_id = :usuario, pagamento_chave = :chave
              WHERE jb_sorteio_id = ANY(CAST(:ids AS int[])) AND sorteado_pago = 'N'"
        )->execute([
            ':agora'   => $agora,
            ':usuario' => $usuario_id,
            ':chave'   => $chave,
            ':ids'     => '{' . implode(',', $ids) . '}',
        ]);

        return self::comprovante($conn, $jb, $chave, false);
    }

    private static function bilhete(PDO $conn, int $jb_id, int $vendedor_id, bool $travar): array
    {
        $stmt = $conn->prepare(
            'SELECT jb.jb_id, jb.bilhete_numero, jb.string_autorizacao, jb.cancelado, v.nome AS vendedor_nome
               FROM mov_jb jb JOIN cad_vendedor v ON v.vendedor_id = jb.vendedor_id
              WHERE jb.jb_id = :jb AND jb.vendedor_id = :vid' . ($travar ? ' FOR UPDATE OF jb' : '')
        );
        $stmt->execute([':jb' => $jb_id, ':vid' => $vendedor_id]);
        $jb = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$jb) throw new BusinessException('Bilhete não encontrado');
        return $jb;
    }

    private static function itensPremiados(PDO $conn, int $jb_id, int $dias, string $hoje): array
    {
        $itens = self::itens($conn, "js.jb_id = :jb AND js.sorteado = 'S' AND js.sorteado_valor > 0", [':jb' => $jb_id]);
        return array_map(function ($i) use ($dias, $hoje) {
            $prazo_ate = self::prazoAte($i['data_sorteio'], $dias);
            return $i + [
                'pago'      => $i['sorteado_pago'],
                'pago_em'   => $i['pago_em'],
                'prazo_ate' => $prazo_ate,
                'expirado'  => $i['sorteado_pago'] !== 'S' && $hoje > $prazo_ate,
            ];
        }, $itens);
    }

    private static function comprovante(PDO $conn, array $jb, string $chave, bool $reenvio): array
    {
        $itens = self::itens($conn, 'js.jb_id = :jb AND js.pagamento_chave = :chave', [':jb' => $jb['jb_id'], ':chave' => $chave]);
        $pago_em = $itens[0]['pago_em'] ?? null;
        $itens = array_map(fn ($i) => array_diff_key($i, ['sorteado_pago' => 0, 'pago_em' => 0]), $itens);

        return [
            'jb_id'              => (int) $jb['jb_id'],
            'bilhete_numero'     => (int) $jb['bilhete_numero'],
            'string_autorizacao' => $jb['string_autorizacao'],
            'vendedor_nome'      => $jb['vendedor_nome'],
            'itens'              => $itens,
            'total_pago'         => round(array_sum(array_column($itens, 'sorteado_valor')), 2),
            'pago_em'            => $pago_em,
            'reenvio'            => $reenvio,
        ];
    }

    private static function itens(PDO $conn, string $where, array $params): array
    {
        $stmt = $conn->prepare(
            "SELECT js.jb_sorteio_id, ms.data_sorteio::text AS data_sorteio,
                    COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao,
                    m.apresentacao AS modalidade_apresentacao, js.palpites, js.sorteado_colocacao,
                    js.sorteado_valor, js.sorteado_pago, to_char(js.pago_em, 'YYYY-MM-DD HH24:MI:SS') AS pago_em
               FROM mov_jb_sorteio js
               JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
               JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
               JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id
              WHERE {$where}
              ORDER BY ms.data_sorteio, js.jb_sorteio_id"
        );
        $stmt->execute($params);
        return array_map(fn ($i) => [
            'jb_sorteio_id'           => (int) $i['jb_sorteio_id'],
            'data_sorteio'            => $i['data_sorteio'],
            'extracao_descricao'      => $i['extracao_descricao'],
            'modalidade_apresentacao' => $i['modalidade_apresentacao'],
            'palpites'                => explode(',', $i['palpites']),
            'sorteado_colocacao'      => trim((string) $i['sorteado_colocacao']),
            'sorteado_valor'          => (float) $i['sorteado_valor'],
            'sorteado_pago'           => $i['sorteado_pago'],
            'pago_em'                 => $i['pago_em'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
```

- [x] **Passo 4: rodar e ver passar**

Mesmo comando do Passo 2. Esperado: todos os `pagamento de prêmio:` em `[PASS]`; o resto da
suíte de integração sem regressão (`Failed: 0`). Se `pp_ids` falhar com "deve gravar dois itens",
o `registrar` agrupou os jogos: trocar o segundo jogo para outra modalidade de `cad_modalidade` em
vez de outro palpite.

- [x] **Passo 5: commit**

```bash
git add app/service/jb/PagamentoPremio.php tests/integration/pagamento-premio.test.php
git commit -m "feat(premio): situação e pagamento idempotente do bilhete premiado"
```

---

### Tarefa 4: `PremioRestService` e `detalhe` com `sorteado_pago`

**Arquivos:** criar `app/service/rest/PremioRestService.php`; modificar
`app/service/rest/BilheteRestService.php` (`detalhe`), `tests/rest-services-validation.test.php`,
`tests/integration/pagamento-premio.test.php`.

**Consome:** `PagamentoPremio::situacao`, `PagamentoPremio::pagar`, `PagamentoPremio::validarChave`.

**Produz (contrato REST):**
- `PremioRestService::situacao({ bilhete_id })` → retorno de `situacao`.
- `PremioRestService::pagar({ bilhete_id, chave_idempotencia })` → comprovante.
- `BilheteRestService::detalhe` → cada item de `sorteios` ganha `sorteado_pago` (`'S'|'N'`).

- [x] **Passo 1: testes que falham**

Em `tests/rest-services-validation.test.php`, junto dos `require_once`:

```php
require_once __DIR__ . '/../app/service/jb/PagamentoPremio.php';
require_once __DIR__ . '/../app/service/rest/PremioRestService.php';
```

E os testes (antes de `sorteio.abertos exige autenticação`):

```php
test('premio.situacao e premio.pagar exigem autenticação', function () {
    assertThrows(fn () => PremioRestService::situacao([]), 'Usuário não autenticado');
    assertThrows(fn () => PremioRestService::pagar([]), 'Usuário não autenticado');
});

test('premio.situacao e premio.pagar validam bilhete_id e chave antes do banco', function () {
    $auth = ['_auth' => ['id' => 1]];
    assertThrows(fn () => PremioRestService::situacao($auth), 'bilhete_id é obrigatório');
    assertThrows(fn () => PremioRestService::pagar($auth + ['chave_idempotencia' => 'p-12345678']), 'bilhete_id é obrigatório');
    assertThrows(fn () => PremioRestService::pagar($auth + ['bilhete_id' => 10]), 'chave_idempotencia é obrigatória');
    assertThrows(fn () => PremioRestService::pagar($auth + ['bilhete_id' => 10, 'chave_idempotencia' => 'x y']), 'chave_idempotencia inválida');
});
```

No fim de `tests/integration/pagamento-premio.test.php`:

```php
test('pagamento de prêmio: REST situacao, pagar e detalhe com sorteado_pago', function () {
    bi_com_sorteio(function (PDO $pdo, int $sorteioId) {
        $b = pp_vender2($pdo, $sorteioId);
        pp_premiar($pdo, pp_ids($b)[0], 50.00);
        $auth = fd_auth();

        $s = PremioRestService::situacao(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        assertSameValue(50.0, $s['total_a_pagar']);

        $chave = bi_chave();
        $r = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
        assertSameValue(50.0, $r['total_pago']);
        $r2 = PremioRestService::pagar(['_auth' => $auth, 'bilhete_id' => $b['jb_id'], 'chave_idempotencia' => $chave]);
        assertSameValue(true, $r2['reenvio']);

        $d = BilheteRestService::detalhe(['_auth' => $auth, 'bilhete_id' => $b['jb_id']]);
        $pago = array_column($d['sorteios'], 'sorteado_pago', 'jb_sorteio_id');
        assertSameValue('S', $pago[pp_ids($b)[0]]);
        assertSameValue('N', $pago[pp_ids($b)[1]]);
    });
});
```

- [x] **Passo 2: rodar e ver falhar**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && composer test" 2>&1 | grep -E "premio|Total"
docker exec -i applications_www sh -lc "cd /var/www/html && composer test:integration" 2>&1 | grep -E "REST situacao|Total"
```

Esperado: falha ao abrir `PremioRestService.php`; o teste de integração falha (classe inexistente).

- [x] **Passo 3: implementar o REST**

`app/service/rest/PremioRestService.php`:

```php
<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Pagamento de bilhete premiado pelo app. Só o vendedor que vendeu consulta e paga. Regra em
 * app/service/jb/PagamentoPremio.php (a mesma do painel, PremiacaoList).
 */
class PremioRestService
{
    /** Body: `{ bilhete_id }`. Itens premiados, total a pagar e, se não pode pagar, o motivo. */
    public static function situacao($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new Exception('Usuário não autenticado');
            $jb_id = (int) ($param['bilhete_id'] ?? 0);
            if (!$jb_id) throw new BusinessException('bilhete_id é obrigatório');

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $situacao = PagamentoPremio::situacao(
                TTransaction::get(), $jb_id, (int) $vendedor->vendedor_id, self::agora()->format('Y-m-d')
            );
            TTransaction::close();
            return $situacao;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Body: `{ bilhete_id, chave_idempotencia }`. Paga todos os itens premiados, não pagos e no
     * prazo. Reenvio com a mesma chave devolve o mesmo comprovante com `reenvio: true`.
     */
    public static function pagar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new Exception('Usuário não autenticado');
            $jb_id = (int) ($param['bilhete_id'] ?? 0);
            if (!$jb_id) throw new BusinessException('bilhete_id é obrigatório');
            $chave = PagamentoPremio::validarChave($param['chave_idempotencia'] ?? null);

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $comprovante = PagamentoPremio::pagar(
                TTransaction::get(), $jb_id, (int) $vendedor->vendedor_id, (int) $usuario_id, $chave,
                self::agora()->format('Y-m-d H:i:s')
            );
            TTransaction::close();
            return $comprovante;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function agora(): DateTime
    {
        return new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista)) throw new Exception('Vendedor não encontrado');
        return $lista[0];
    }
}
```

- [x] **Passo 4: `sorteado_pago` no `detalhe`**

Em `BilheteRestService::detalhe`, no SELECT: `js.sorteado, js.sorteado_valor, js.sorteado_pago, js.previsao_premio,`.
No `array_map`, depois de `'sorteado_valor'`:

```php
                        'sorteado_pago'          => $s['sorteado_pago'],
```

- [x] **Passo 5: rodar e ver passar**

Mesmos comandos do Passo 2. Esperado: `[PASS]` nos testes novos, `Failed: 0` nas duas suítes.

- [x] **Passo 6: commit**

```bash
git add app/service/rest/PremioRestService.php app/service/rest/BilheteRestService.php tests/rest-services-validation.test.php tests/integration/pagamento-premio.test.php
git commit -m "feat(premio): PremioRestService e sorteado_pago no detalhe do bilhete"
```

---

### Tarefa 5: painel web usa `PagamentoPremio`

**Arquivos:** modificar `app/control/premiacao/PremiacaoList.php` (`onPagar`, `onConfirmPagar`).

**Consome:** `PagamentoPremio::pagar`. O painel paga em nome do vendedor do bilhete (o admin
pode pagar qualquer bilhete, como hoje); prazo, cancelado e "já pago" valem igual ao app.

- [x] **Passo 1: trocar o `onConfirmPagar`**

```php
    public function onConfirmPagar($param)
    {
        try {
            TTransaction::open('permission');
            $item = new MovJbSorteio($param['jb_sorteio_id']);
            $jb   = new MovJb($item->jb_id);

            // Mesma regra do app (prazo, cancelado, já pago); paga todos os premiados do bilhete.
            $comprovante = PagamentoPremio::pagar(
                TTransaction::get(),
                (int) $jb->jb_id,
                (int) $jb->vendedor_id,
                (int) TSession::getValue('userid'),
                'web-' . bin2hex(random_bytes(12)),
                (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s')
            );
            TTransaction::close();

            new TMessage('info', 'Prêmio pago: R$ ' . number_format($comprovante['total_pago'], 2, ',', '.'));
            $this->onReload([]);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }
```

No `onPagar`, trocar a pergunta por `'Deseja pagar todos os prêmios deste bilhete?'`. Conferir que
`use Adianti\Registry\TSession;` (ou o alias usado no arquivo) está presente; se não, adicionar.

- [x] **Passo 2: verificar no painel**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && composer lint"
```

Depois, em `http://localhost` → Premiação, filtro "Não Pagos": pagar um bilhete premiado de teste e
conferir no banco `applications`:

```bash
docker exec applications_db psql -U postgres -d applications -c "SELECT jb_sorteio_id, sorteado_pago, pago_em, pago_usuario_id, pagamento_chave FROM mov_jb_sorteio WHERE pago_em IS NOT NULL ORDER BY pago_em DESC LIMIT 5"
```

Esperado: linha com `pago_em`, `pago_usuario_id` do usuário logado e chave `web-...`. Sem bilhete
premiado no banco de dev, registrar no log que a verificação manual ficou para o smoke.

- [x] **Passo 3: commit**

```bash
git add app/control/premiacao/PremiacaoList.php
git commit -m "refactor(premiacao): painel paga prêmio pela regra do PagamentoPremio"
```

---

### Tarefa 6: documentação e `composer check`

**Arquivos:** `docs/references/api-contract.md`, `docs/references/comparativo-allsystem-zooloo.md`,
`docs/exec-plans/README.md`, `docs/exec-plans/tech-debt.md` (se algo ficar para depois), este plano.

- [x] **Passo 1: `api-contract.md`**

Na tabela de classes, nova linha:

```markdown
| `PremioRestService` | `situacao`, `pagar` | sim (bilhete → Pagar prêmio) |
```

Na linha do `BilheteRestService` nada muda. Nova seção antes de `ResultadoRestService::recentes`:

```markdown
### `PremioRestService::situacao` e `pagar`

Pagamento de bilhete premiado, só pelo vendedor que vendeu. Regra em
`app/service/jb/PagamentoPremio.php` (a mesma do painel). Params planos (sem envelope `data`).

- `situacao` — `{ bilhete_id }`. Resposta `{ jb_id, bilhete_numero, string_autorizacao, cancelado,
  itens[], total_a_pagar, pode_pagar, motivo }`. Item: `{ jb_sorteio_id, data_sorteio,
  extracao_descricao, modalidade_apresentacao, palpites[], sorteado_colocacao, sorteado_valor, pago
  ('S'|'N'), pago_em ('AAAA-MM-DD HH:MM:SS' ou null), prazo_ate ('AAAA-MM-DD'), expirado }`.
  `motivo` é `null` quando há o que pagar; senão a mesma mensagem que `pagar` devolveria.
- `pagar` — `{ bilhete_id, chave_idempotencia }` (8–64 caracteres, letras, dígitos e `-`; gerada
  pelo app por tentativa). Paga todos os itens premiados, não pagos e no prazo
  (`cfg_parametros.dias_prazo_premio`, padrão 90, contado da data do sorteio). Resposta
  `{ jb_id, bilhete_numero, string_autorizacao, vendedor_nome, itens[], total_pago, pago_em,
  reenvio }`; item sem `pago`/`pago_em`/`prazo_ate`/`expirado`. Reenvio com a mesma chave devolve o
  mesmo comprovante com `reenvio: true`.

Erros 422: `bilhete_id é obrigatório`, `chave_idempotencia é obrigatória`,
`chave_idempotencia inválida`, `Bilhete não encontrado` (inclui bilhete de outro vendedor),
`Bilhete cancelado`, `Bilhete não premiado`, `Prazo de pagamento expirado em DD/MM/AAAA`,
`Prêmio já pago em DD/MM/AAAA HH:MM` (ou `Prêmio já pago` em pagamentos antigos sem data).

`BilheteRestService::detalhe`: cada item de `sorteios` traz `sorteado_pago` (`'S'|'N'`).

Testes: `tests/pagamento-premio.test.php`, `tests/integration/pagamento-premio.test.php`,
`tests/rest-services-validation.test.php`.
```

Atualizar "Última verificação contra o código" para 2026-12-04.

- [x] **Passo 2: `comparativo-allsystem-zooloo.md`**

Em 4.2 Premiação, trocar a linha do zooloo por:

```markdown
- **zooloo:** `vw_vendajb` com `sorteado = 'S'`; pagar por bilhete (todos os itens premiados) via
  `PagamentoPremio`, gravando `pago_em`, `pago_usuario_id` e chave; prazo em
  `cfg_parametros.dias_prazo_premio`. App paga pelo `PremioRestService`.
```

Na linha "Geral Financeiro", trocar `não usa pago_usuario_id` por
`ainda não usa mov_jb_sorteio.pago_usuario_id (gravado desde 2026-12-04)`.

- [x] **Passo 3: `composer check`**

```bash
docker exec -i applications_www sh -lc "cd /var/www/html && composer check"
docker exec -i applications_www sh -lc "cd /var/www/html && composer test:integration"
```

Esperado: os dois verdes. Antes, incluir `app/service/jb/PagamentoPremio.php` e
`app/service/rest/PremioRestService.php` em `tests/coverage-targets.php` (gate de 90% de linhas
no `composer coverage`, que o `check` roda).

- [x] **Passo 4: avisar o app e fechar**

Atualizar `../app-zooloo/docs/references/backend-zooloo.md` (feito na Tarefa A5 do plano do app,
mesmo ciclo). Aqui: log de progresso deste plano, `README.md` dos planos (ativos → concluídos quando o
app também fechar), commit:

```bash
git add docs/
git commit -m "docs(premio): contrato do PremioRestService e schema do pagamento"
```

## Log de progresso

- 2026-12-04: plano criado a partir da spec aprovada.
- 2026-12-04: Tarefa 1 — migration e entidades do pagamento/prazo do prêmio.
- 2026-12-04: Tarefa 2 — regras puras de `PagamentoPremio` (`validarChave`, `prazoAte`, `motivo`).
- 2026-12-04: Tarefa 3 — `situacao`/`pagar`/`prazoDias` com banco, idempotentes.
- 2026-12-04: Tarefa 4 — `PremioRestService` e `sorteado_pago` no `detalhe`.
- 2026-12-04: Tarefa 5 — `PremiacaoList::onConfirmPagar` paga pela regra do `PagamentoPremio`.
- 2026-12-04: Tarefa 6 — `api-contract.md` e `comparativo-allsystem-zooloo.md` atualizados;
  `PagamentoPremio.php` e `PremioRestService.php` entraram no gate de cobertura
  (`tests/coverage-targets.php`). Plano continua em `active/`: a atualização de
  `../app-zooloo/docs/references/backend-zooloo.md` é feita pelo plano do app (Tarefa A5, mesmo
  ciclo); mover para `completed/` quando o app também fechar.
- 2026-12-04: revisão final da branch (correções em `0ac68e2`): o comprovante usa
  `sorteado_valor_pago`; o UPDATE confere de novo `sorteado`/`sorteado_valor` e o `rowCount`
  (`Prêmio alterado, consulte novamente`); `pagar` exige transação aberta; item sem data de sorteio
  fica fora; prazo limitado a 3650 dias no painel. Caixa/coleta contarem prêmio pela data da venda
  ficou em `tech-debt.md`. App fechou o ciclo; plano concluído.
- 2026-12-04: decisão do negócio após a revisão: prazo padrão de **6 dias** (migration com
  `DEFAULT 6`; `applications` atualizado de 90 para 6). Prêmio vencido é perdido, mas o bilhete não
  é cancelado (cancelar tiraria a venda do caixa). `CaixaResumo` e `Coleta` passam a contar o prêmio
  pago pela data do pagamento (`COALESCE(pago_em, jb.data_hora)`); `pagar` toma o lock do
  `FechamentoDia` e recusa em dia fechado (`situacao` devolve o mesmo motivo). Relatórios do painel
  pela data da venda ficaram em `tech-debt.md`.
