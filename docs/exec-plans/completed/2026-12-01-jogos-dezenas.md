---
created: 2026-12-01
updated: 2026-12-01
status: concluido
branch: feat/jogos-dezenas
app: ../app-zooloo/docs/exec-plans/completed/2026-11-26-jogos-quininha-seninha-lotinha.md
---

# Quininha, Seninha e Lotinha no app: backend

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development ou
> superpowers:executing-plans. Passos com checkbox (`- [ ]`).

**Goal:** o backend aceitar, validar e devolver as vendas de Quininha, Seninha e Lotinha feitas
pelo app (cartela de dezenas), e dar ao app o que ele precisa para montar a tela.

**Architecture:** uma coluna nova por modalidade (`cad_modalidade.qtd_dezenas_grade`) define o
tamanho da cartela; `cad_modalidade.multiplicador` já é a quantidade de dezenas da modalidade
nesses jogos ("Qtd Números" no admin). Uma classe pura `CartelaDezenas` valida a cartela. O
`registrar` passa a cobrar a cartela uma vez, fixar as colocações que a trigger apura e recusar
extração de outro jogo. `SorteioRestService` filtra por `filtro_banca`. Novo
`ModalidadeRestService::jogos` diz à Home quais jogos aparecem.

**Tech Stack:** PHP 8.2, Adianti 8.1, PostgreSQL 15, harness próprio (`tests/*.test.php`,
`tests/integration/*.test.php`).

## Decisões (com o usuário, 2026-12-01)

- Carrinho de um jogo só (regra do app). O backend continua aceitando bilhete com vários jogos,
  mas cada item precisa estar numa extração do mesmo jogo da modalidade.
- Tamanho da cartela configurável **por modalidade** no admin; padrão 80.
- "Possível retorno" no app = valor × `multiplicador_colocacao_01` (prêmio máximo: quina na
  Quininha, sena na Seninha). É o mesmo valor que `func_trg_mov_jb_sorteio_previsao` grava para
  esses jogos. Exibição de UX; o pule usa só o que o backend devolve.
- Home: jogo aparece se `int_jogo.ativo = 'S'`, tem modalidade ativa e
  `cfg_parametros.ativo_<jogo>` não é `'N'` (sem linha em `cfg_parametros` = ativo). Vale para a
  banca toda.
- Lote e Surpresa geram números no app (sorteio aleatório não é regra de dinheiro).

## Fatos levantados (subtarefa 1 do plano do app)

- `jb` não tem nenhuma venda de QUI/SEN/LOT: não há amostra real de `palpites`.
- Trigger `func_trg_mv_jb_sorteio_atualiza_palpites`: grava `palpites` inteiro num único
  `mov_jb_sort_palpite`; `jogou_colocacao_NN` sai de `colocao_inicial..colocao_final`.
- `func_trg_mv_sorteio_qui_sen`: 1º = todas as sorteadas na cartela; 2º = todas menos 1;
  3º = todas menos 2 (só com `multiplicador_colocacao_0N > 0` e `jogou_colocacao_0N = 'S'`).
  `func_trg_mv_sorteio_lotinha`: só o 1º. Logo: QUI/SEN vendem 1º ao 3º; LOT só o 1º.
- Sorteadas: Quininha 5, Seninha 6, Lotinha 15 (`*ResultadoForm::DEZENAS`).
- A apuração compara strings: dezena tem que ter 2 dígitos (`05`, não `5`).

## Global Constraints

- Transação: `TTransaction::open('permission')` + `close()`/`rollback()`.
- Testes de integração só no banco `teste`.
- Migration idempotente em `app/migrations/`, registrada em `docs/references/schema-banco.md`.
- Contrato novo/alterado em `docs/references/api-contract.md` e
  `../app-zooloo/docs/references/backend-zooloo.md`.
- Mensagens de erro em português, sem jargão.

## Review Focus

- Dezena com 1 dígito (`5`) ou com espaço: recusada (a trigger compara texto).
- Dezena `00` ou acima do tamanho da cartela: recusada.
- Dezena repetida na cartela: recusada.
- Modalidade JB numa extração de Quininha (e vice-versa): recusada. Teste em Task 4.
- App antigo sem `filtro_banca` no `abertos`/`datas`: recebe só JB (padrão 1).

---

### Task 1: Migration `qtd_dezenas_grade` + admin

**Files:**
- Create: `app/migrations/2026-12-01_modalidade_qtd_dezenas_grade.sql`
- Modify: `app/model/entities/Modalidade.php` (addAttribute)
- Modify: `app/control/quininha/QuininhaModalidadeForm.php`, `app/control/seninha/SeninhaModalidadeForm.php`,
  `app/control/lotinha/LotinhaModalidadeForm.php` (campo "Números na cartela")
- Modify: `docs/references/schema-banco.md`

- [ ] Migration:

```sql
-- Tamanho da cartela de dezenas (Quininha/Seninha/Lotinha) por modalidade: o app desenha a
-- grade de 01 até este número e o registrar recusa dezena fora dela. Ignorado no JB.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-01_modalidade_qtd_dezenas_grade.sql
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS qtd_dezenas_grade integer NOT NULL DEFAULT 80;
ALTER TABLE cad_modalidade DROP CONSTRAINT IF EXISTS ck_cad_modalidade_qtd_dezenas_grade;
ALTER TABLE cad_modalidade ADD CONSTRAINT ck_cad_modalidade_qtd_dezenas_grade
    CHECK (qtd_dezenas_grade BETWEEN 1 AND 99);
```

- [ ] Aplicar em `applications` e `teste` (`docker exec -i applications_db psql -U postgres -d <db> -v ON_ERROR_STOP=1 < arquivo`).
- [ ] Nos 3 forms: `TSpinner('qtd_dezenas_grade')` 1..99, label "Números na cartela", obrigatório,
  salvo em `onSave` (`$modalidade->qtd_dezenas_grade = (int) $data->qtd_dezenas_grade;`). Validar
  no save que `multiplicador` (Qtd Números) ≤ `qtd_dezenas_grade`.
- [ ] Teste em `tests/integration/modalidade-form.test.php` seguindo o padrão do arquivo:
  salvar com Qtd Números 15 e cartela 10 lança "Qtd Números maior que os números da cartela".
- [ ] `schema-banco.md`: linha da migration.
- [ ] Commit `feat(modalidade): tamanho da cartela de dezenas por modalidade`.

### Task 2: `CartelaDezenas` (validação pura)

**Files:**
- Create: `app/service/jb/CartelaDezenas.php`
- Test: `tests/cartela-dezenas.test.php`

**Interfaces:**
- Produces: `CartelaDezenas::SIGLAS = ['QUI','SEN','LOT']`; `CartelaDezenas::eh(string $sigla): bool`;
  `CartelaDezenas::validar(array $palpites, int $qtdDezenas, int $tamanhoGrade): array` (devolve as
  dezenas em ordem crescente, `'05'`; lança `BusinessException`);
  `CartelaDezenas::colocacaoFinal(string $sigla): int` (QUI/SEN 3, LOT 1).

- [ ] Testes (falham primeiro):

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/service/jb/CartelaDezenas.php';

test('CartelaDezenas: aceita a quantidade exata e devolve em ordem', function () {
    assertSameValue(['03', '17', '80'], CartelaDezenas::validar(['80', '03', '17'], 3, 80));
});
test('CartelaDezenas: recusa quantidade diferente da modalidade', function () {
    assertThrows(fn () => CartelaDezenas::validar(['01', '02'], 3, 80), 'Marque exatamente 3 dezenas');
});
test('CartelaDezenas: recusa dezena sem 2 dígitos', function () {
    assertThrows(fn () => CartelaDezenas::validar(['1', '02', '03'], 3, 80), 'Dezena inválida: 1');
    assertThrows(fn () => CartelaDezenas::validar([' 01', '02', '03'], 3, 80), 'Dezena inválida');
});
test('CartelaDezenas: recusa 00 e acima da cartela', function () {
    assertThrows(fn () => CartelaDezenas::validar(['00', '02', '03'], 3, 80), 'fora da cartela (01 a 80)');
    assertThrows(fn () => CartelaDezenas::validar(['26', '02', '03'], 3, 25), 'fora da cartela (01 a 25)');
});
test('CartelaDezenas: recusa repetida', function () {
    assertThrows(fn () => CartelaDezenas::validar(['02', '02', '03'], 3, 80), 'Dezena repetida: 02');
});
test('CartelaDezenas: colocações apuradas pela trigger', function () {
    assertSameValue(3, CartelaDezenas::colocacaoFinal('QUI'));
    assertSameValue(3, CartelaDezenas::colocacaoFinal('SEN'));
    assertSameValue(1, CartelaDezenas::colocacaoFinal('LOT'));
});
```

- [ ] Rodar: `docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'tests/cartela-dezenas.test.php'; exit(runTests());\""` — FAIL.
- [ ] Implementar:

```php
<?php

/**
 * Cartela de Quininha/Seninha/Lotinha: N dezenas distintas de 2 dígitos entre 01 e o tamanho da
 * cartela da modalidade. A apuração (func_trg_mv_sorteio_qui_sen / _lotinha) compara texto, por
 * isso "5" não vale como "05".
 */
final class CartelaDezenas
{
    public const SIGLAS = ['QUI', 'SEN', 'LOT'];

    public static function eh(string $sigla): bool
    {
        return in_array(strtoupper(trim($sigla)), self::SIGLAS, true);
    }

    /** Colocações que a trigger apura: QUI/SEN pagam total, menos 1 e menos 2; LOT só o total. */
    public static function colocacaoFinal(string $sigla): int
    {
        return strtoupper(trim($sigla)) === 'LOT' ? 1 : 3;
    }

    public static function validar(array $palpites, int $qtdDezenas, int $tamanhoGrade): array
    {
        if (count($palpites) !== $qtdDezenas) {
            throw new BusinessException("Marque exatamente {$qtdDezenas} dezenas.");
        }
        $vistas = [];
        foreach ($palpites as $p) {
            $d = (string) $p;
            if (!preg_match('/^\d{2}$/', $d)) {
                throw new BusinessException("Dezena inválida: {$d}. Use 2 dígitos.");
            }
            if ((int) $d < 1 || (int) $d > $tamanhoGrade) {
                throw new BusinessException(sprintf('Dezena %s fora da cartela (01 a %02d).', $d, $tamanhoGrade));
            }
            if (isset($vistas[$d])) {
                throw new BusinessException("Dezena repetida: {$d}.");
            }
            $vistas[$d] = true;
        }
        $dezenas = array_keys($vistas);
        sort($dezenas, SORT_STRING);
        return array_map('strval', $dezenas);
    }
}
```

(Confirmar onde `BusinessException` é declarada e dar `require_once` no teste se precisar.)
- [ ] Rodar — PASS. Commit `feat(bilhete): validação da cartela de dezenas`.

### Task 3: `ApostaValorCalculator` cobra a cartela uma vez

**Files:** Modify `app/service/jb/ApostaValorCalculator.php`; Test `tests/aposta-valor-calculator.test.php`.

- [ ] Trocar o teste `'Quininha/Seninha/Lotinha mantêm o valor informado'` por:

```php
test('ApostaValorCalculator: cartela de Quininha/Seninha/Lotinha é uma aposta só', function () {
    $dezenas = ['01', '05', '09', '13', '22', '31', '40', '44', '51', '60', '66', '71', '80'];
    foreach (['QUI', 'SEN', 'LOT'] as $sigla) {
        $r = ApostaValorCalculator::calcular($sigla, 1, $dezenas, 1, 3, 2.00, true);
        assertSameValue(2.00, $r['total_sorteio']);
        assertSameValue(2.00, $r['valor_palpites']);
        assertSameValue(1, $r['apostas']);
    }
});
```

- [ ] FAIL (hoje dá 26,00). Implementar: `BILHETINHO = ['BIL']` e, antes dele,
  `if (CartelaDezenas::eh($abreviacao)) return ['total_sorteio' => round($valor, 2), 'valor_palpites' => round($valor, 2), 'apostas' => 1, 'colocacoes' => 1];`
  (comentário: a cartela inteira é um registro em `mov_jb_sort_palpite`; o prêmio é
  `multiplicador_colocacao_NN × valor_palpites`). `require_once` do `CartelaDezenas` no teste.
- [ ] PASS. Commit `fix(bilhete): cartela de dezenas cobrada uma vez`.

### Task 4: `registrar` valida cartela, colocações e jogo da extração

**Files:** Modify `app/service/rest/BilheteRestService.php` (`getJogoDaModalidade`, laço de `registrar`);
Test: `tests/integration/bilhete-dezenas.test.php` (novo).

- [ ] `getJogoDaModalidade` passa a devolver também `j.filtro_banca`, `m.multiplicador::int AS qtd_dezenas`,
  `m.qtd_dezenas_grade`. Novo `validarJogoDaExtracao($sorteio_id, int $filtro_banca)`:

```php
$stmt = TTransaction::get()->prepare(
    'SELECT e.filtro_banca FROM mov_sorteio ms JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
     WHERE ms.sorteio_id = :sid'
);
$stmt->execute([':sid' => $sorteio_id]);
if ((int) $stmt->fetchColumn() !== $filtro_banca) {
    throw new BusinessException('A extração escolhida não é deste jogo.');
}
```

- [ ] No laço, logo após `getJogoDaModalidade`:

```php
self::validarJogoDaExtracao($sorteio_id, (int) $jogo_info['filtro_banca']);
if (CartelaDezenas::eh($jogo_info['abreviacao'])) {
    $palpites = CartelaDezenas::validar($palpites, (int) $jogo_info['qtd_dezenas'], (int) $jogo_info['qtd_dezenas_grade']);
    $col_ini = 1;
    $col_fim = CartelaDezenas::colocacaoFinal($jogo_info['abreviacao']);
}
```

  e `palpites_quantidade = CartelaDezenas::eh(...) ? 1 : count(...)` na gravação (guardar a
  sigla no `$sorteiosMap`).
- [ ] Testes de integração (padrão de `bilhete-modalidades.test.php`: extração criada com
  `fx_criar_extracao($pdo, ['filtro_banca' => 2, ...todos os dias])`, `fx_vincular_area`,
  limpeza no `finally`; modalidade = `SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = 25 AND multiplicador = 13`):
  1. Quininha 13 dezenas, R$ 2: `total_sorteio` 2,00; `colocao_inicial` 1, `colocao_final` 3;
     `palpites` em ordem; uma linha em `mov_jb_sort_palpite` com `palpite = '01,05,...'`,
     `premio_colocacao_01 = 2 × multiplicador_colocacao_01`, `jogou_colocacao_03 = 'S'`.
  2. Lotinha: `colocao_final` 1.
  3. Quininha numa extração `filtro_banca = 1`: "A extração escolhida não é deste jogo."
  4. Milhar numa extração de Quininha: mesma mensagem.
  5. Quininha com 12 dezenas: "Marque exatamente 13 dezenas."
  6. Apuração: lançar `numeros_sorteados` com 5 dezenas da cartela no sorteio → `sorteado = 'S'`
     e `sorteado_valor = premio_colocacao_01`; com 4 delas + 1 fora → 2º prêmio.
- [ ] Rodar `composer test:integration` — FAIL; implementar; PASS. Os testes existentes de JB
  continuam verdes (extração de fixture é `filtro_banca = 1`).
- [ ] Commit `feat(bilhete): venda de Quininha, Seninha e Lotinha`.

### Task 5: `SorteioRestService` filtra por jogo

**Files:** Modify `app/service/jb/SorteioDisponibilidade.php` (`listarAbertos`, `listarDatas` ganham
`int $filtroBanca = 1` → `AND e.filtro_banca = :filtro_banca`), `app/service/rest/SorteioRestService.php`
(lê `$param['data']['filtro_banca'] ?? $param['filtro_banca'] ?? 1`, valida 1..4);
Test: `tests/integration/sorteio-disponibilidade.test.php`, `tests/integration/sorteio-rest.test.php`.

- [ ] Testes: extração `filtro_banca = 2` não aparece em `listarAbertos($pdo, $area, $data)` nem em
  `listarDatas($pdo, $area)`; aparece com `filtroBanca = 2`. REST: `filtro_banca = 9` → "filtro_banca inválido".
- [ ] `estaVendavel` não muda (o jogo é checado em Task 4).
- [ ] Commit `feat(sorteio): abertos e datas por jogo`.

### Task 6: `ModalidadeRestService` — campos da cartela e `jogos`

**Files:** Modify `app/service/rest/ModalidadeRestService.php`; Test `tests/integration/bilhete-dezenas.test.php`.

- [ ] `listar` passa a devolver `qtd_dezenas` (`(int) multiplicador`, só faz sentido em QUI/SEN/LOT)
  e `qtd_dezenas_grade`.
- [ ] Novo `jogos($param)` (Bearer):

```php
/**
 * Jogos que a Home mostra: int_jogo ativo, ao menos uma modalidade ativa e, para os jogos de
 * dezenas, cfg_parametros.ativo_<jogo> diferente de 'N' (sem parâmetros = ativo).
 * Devolve [{filtro_banca, sigla, nome}] na ordem JB, Quininha, Seninha, Lotinha.
 */
```

  SQL: `SELECT DISTINCT j.filtro_banca FROM int_jogo j JOIN cad_modalidade m ON m.jogo_id = j.jogo_id
  WHERE j.ativo = 'S' AND m.ativo = 'S'` + leitura de `cfg_parametros` (`LIMIT 1`) e mapa fixo
  `1 => ['JB','Jogo do Bicho','ativo' => null], 2 => ['QUI','Quininha','ativo_quininha'], 3 => ['SEN','Seninha','ativo_seninha'], 4 => ['LOT','Lotinha','ativo_lotinha']`.
- [ ] Testes: `listar(filtro_banca 2)` tem `qtd_dezenas` 13 para "Quininha 13" e `qtd_dezenas_grade` 80;
  `jogos` devolve QUI; com `cfg_parametros.ativo_quininha = 'N'` (inserir linha e remover no
  `finally`, ou atualizar e restaurar) não devolve QUI.
- [ ] `tests/rest-endpoints-contract.test.php`: incluir `ModalidadeRestService::jogos`.
- [ ] Commit `feat(modalidade): jogos da Home e dados da cartela`.

### Task 7: Docs e fechamento

- [ ] `docs/references/api-contract.md`: `ModalidadeRestService::jogos`, campos novos de `listar`,
  `filtro_banca` em `SorteioRestService::abertos/datas`, regras de `registrar` para dezenas.
- [ ] `docs/product-specs/dominio.md`: seção "Cartela de dezenas" (quantidade = `multiplicador`,
  cartela = `qtd_dezenas_grade`, colocações 1–3 / 1, cobrança única).
- [ ] `../app-zooloo/docs/references/backend-zooloo.md`: mesmo contrato.
- [ ] `docs/exec-plans/tech-debt.md`: `palpites_quantidade = 1` na cartela sem amostra legada.
- [ ] `composer check` verde no container; mover plano para `completed/`.

## Log de progresso

- 2026-12-01: Tasks 1–7 feitas (migration `qtd_dezenas_grade`, `CartelaDezenas`, cobrança única,
  validações no `registrar`, `abertos`/`datas` por jogo, `ModalidadeRestService::jogos`, docs).
  Revisão final: `registrar` passou a recusar dezena com quebra de linha no fim e jogo desligado /
  modalidade inativa. Itens menores em `tech-debt.md`. `composer check` verde (152 + 126).
