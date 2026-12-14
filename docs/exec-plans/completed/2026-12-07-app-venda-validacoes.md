---
created: 2026-12-07
status: concluido
branch: fix/app-venda-validacoes
---

# Auditoria app-base: validações da venda no backend

## Objetivo

Fechar as lacunas de venda da
auditoria de paridade app-zooloo × app-base
(`../app-zooloo/docs/references/auditoria-paridade-app-base-2026-12-07.md`)
(ALTA 1 e 2, e os itens de MÉDIA de venda que não dependem de decisão do negócio). No legado o
app validava a venda com a configuração baixada. Na reescrita o servidor é a única fonte
(golden-principles), mas o `prepararJogo` (`app/service/rest/BilheteRestService.php:795-892`)
só valida formato, quantidade e colocação no instantâneo e na cartela. No JB comum aceita
qualquer texto e qualquer colocação até 10.

Plano do app que consome este: `../app-zooloo/docs/exec-plans/active/2026-12-07-venda-paridade-app-base.md`.

## Decisões

1. **Formato do palpite do JB vai para uma classe pura**, `app/service/jb/PalpiteJb.php`, como
   `JogoInstantaneo` e `CartelaDezenas`. As regras são as de `../app-zooloo/utils/palpiteRegras.ts`
   (que já foram conferidas contra a trigger `func_trg_mv_jb_sorteio_atualiza_palpites` e o `jb`).
   A partir daqui o app vira espelho de UX e o backend é a referência.
2. **Colocação no JB comum ≤ `cad_extracao.premiacao_maxima`** da extração do sorteio. A cartela
   (colocação fixa da trigger) e o instantâneo (`qtd_premios`) mantêm a regra própria.
3. **`qtd_max_palpites` da modalidade vale também no JB comum**, com a mesma mensagem do
   instantâneo (`JogoInstantaneo::validarQuantidade`). `NULL` = sem limite.
4. **Cotação 0 recusa a venda.** Palpite em `cfg_palpite_cotado` com `ativo = 'S'` e
   `cotacao = 0` nunca paga, por isso o backend recusa com "Número X indisponível", como o legado
   (`app-base/sources/a5/m4.java:62-79`). Nos jogos compostos (MC, MCD, CD, MI, CI, MCI) vale a
   mesma comparação por componente que o app já faz (`buscarPalpitesCotados`). Antes de codar,
   conferir no `auditoria-comissao-cotacao` se o formato de `cfg_palpite_cotado` vai mudar.
5. **`cfg_extracao_modalidade` vira restrição opcional:** extração sem nenhuma linha aceita todas
   as modalidades; extração com linhas aceita só as listadas. A tabela está vazia em
   `applications` e no `jb`, e o allsystem não a lê. Hoje `ModalidadeRestService::disponiveis`
   (`:276-280`) exige a linha e, com a tabela vazia, devolve lista vazia; ele passa a usar a mesma
   regra.
6. **Fica fora deste plano** (depende do negócio; está no `tech-debt.md` do app): valor mínimo por
   prêmio ou por pule, teto de "valor elevado" com senha, dias da semana por modalidade, modo de
   rateio por modalidade e janela de horário do instantâneo. O limite por extração
   (`cad_extracao.limite_palpite`) já tem destino decidido no `2026-12-07-auditoria-extracao-modalidade`
   (tarefa 3).

## Critérios de aceite

- [x] `PalpiteJb::validar` recusa palpite fora do formato da modalidade (tamanho, grupo de 01 a 25,
      partes de duque/terno, repetição) e devolve os palpites normalizados; testes unitários por
      tipo de regra.
- [x] `registrar` e `validar` recusam palpite inválido de JB comum com a mensagem da regra.
- [x] Colocação final acima da `premiacao_maxima` da extração é recusada no JB comum.
- [x] `qtd_max_palpites` é aplicado ao JB comum.
- [x] Palpite com cotação 0 é recusado (simples e composto).
- [x] `cfg_extracao_modalidade` é respeitada na venda e no `disponiveis`, com "sem linha = todas".
- [x] `SorteioRestService::abertos` devolve `premiacao_maxima` por sorteio.
- [x] `api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` atualizados.
- [x] A frase sobre `:844` da auditoria de 2026-12-06 foi corrigida.
- [x] `composer check` verde.

## Tarefas

### 1. `PalpiteJb` (ALTA 1)

**Arquivos:** criar `app/service/jb/PalpiteJb.php` e `tests/palpite-jb.test.php`.

Interface:

```php
final class PalpiteJb
{
    /** Palpites validados e normalizados (trim). Lança BusinessException "<motivo>: <palpite>". */
    public static function validar(string $sigla, int $tamanhoMax, int $qtdColocacaoPremio, array $palpites): array;
}
```

Regras (copiar de `../app-zooloo/utils/palpiteRegras.ts:38-172`, com as mesmas constantes):

| Tipo | Siglas | Regra |
|---|---|---|
| fixo | M, C, D, MC, MCD, CD, MB, MBP | exatamente `tamanho_max` dígitos |
| grupo | G | 2 dígitos, de 01 a 25 |
| invertida | MI (4), CI (3), MCI (4) | de mínimo a `tamanho_max` dígitos |
| combinação | `(tamanho+1) % 3 == 0` e `tamanho >= 5` (DG, DD, TG, TD, PS1/2, GCOMB, DD3L...) | `(tamanho+1)/3` partes de 2 dígitos separadas por `x`; grupo de 01 a 25 se a sigla começa com DG, TG, PS ou GCOMB; sem repetir parte, exceto GCOMB e DD/TD 3L* |
| não suportada | BIL, PS, DDCOMB | já são recusadas antes por `SEM_APURACAO`; aqui lançam "Modalidade não disponível" |

Mais: palpite repetido na mesma aposta é recusado ("Palpite repetido"), igual ao instantâneo.

- [x] Testes (um `test()` por linha da tabela, com caso aceito e recusado): `M` aceita `1234` e
      recusa `123`/`12345`/`12a4`; `G` aceita `25`, recusa `00` e `26`; `MI` aceita `1234` e
      `123456`, recusa `123`; `DG1/5` aceita `05x12`, recusa `05x05`, `05x26` e `0512`; `GCOMB`
      aceita `05x05x...` (partes conforme o `tamanho_max` do banco); `TD3L` aceita repetido;
      palpite duplicado na lista é recusado; espaços nas pontas são removidos.
- [x] Rodar `php -r "require 'tests/bootstrap.php'; require 'tests/palpite-jb.test.php'; exit(runTests());"`
      no container e ver falhar.
- [x] Implementar `PalpiteJb`; ver passar.
- [x] Incluir em `tests/coverage-targets.php`, se a classe entra no gate.

### 2. Ligar o validador e a quantidade no `prepararJogo` (ALTA 1, MÉDIA)

**Arquivos:** `app/service/rest/BilheteRestService.php:844-854` (ramo `else` do instantâneo) e
`getJogoDaModalidade` (`:953-968`, acrescentar `j.tamanho_max`); teste de integração novo
`tests/integration/bilhete-palpite-jb.test.php` (usar `fixtures.php`, como
`bilhete-modalidades.test.php`).

- [x] Integração: `registrar` com M `123` responde erro "O palpite deve ter 4 dígitos: 123"; com
      G `26` recusa; com DG1/5 `05x05` recusa; com M válido continua gravando; com
      `qtd_max_palpites = 2` e 3 palpites recusa; `validar` devolve o mesmo erro sem gravar.
- [x] No `else` (JB comum, antes da cartela), quando não é cartela:
      `$palpites = PalpiteJb::validar(...)` e
      `JogoInstantaneo::validarQuantidade(count($palpites), $qtd_max)`. (Se o nome confundir, mover
      `validarQuantidade` para um helper comum; não duplicar a mensagem.)
- [x] Rodar `tests/integration/bilhete-modalidades.test.php` e `bilhete-repetir.test.php`: o
      `repetir` devolve palpites gravados que precisam continuar passando.

### 3. Colocação × `premiacao_maxima` (ALTA 2)

**Arquivos:** `BilheteRestService.php` (novo `validarColocacaoDaExtracao($sorteio_id, $col_ini, $col_fim)`
chamado no `else` do JB comum, fora da cartela); `tests/integration/bilhete-palpite-jb.test.php`.

- [x] Integração: extração com `premiacao_maxima = 5`; aposta 1º ao 5º grava; 1º ao 6º e 6º ao 6º
      são recusados com "Colocação inválida: esta extração paga do 1º ao 5º."; colocação inicial
      maior que a final é recusada; Quininha (cartela) não é afetada.
- [x] Implementar com `SELECT e.premiacao_maxima FROM mov_sorteio ms JOIN cad_extracao e ...`
      (pode juntar com a consulta de `validarJogoDaExtracao` para uma ida só ao banco).
- [x] Conferir em `tests/bilhete-premio-colocacao-10.test.php` se algum caso assume colocação 10
      em extração de 5 e ajustar a fixture.

### 4. Cotação 0 (MÉDIA)

**Arquivos:** `BilheteRestService.php` (novo `validarSemCotacaoZero($modalidade_id, $sigla, $palpites)`
depois do `PalpiteJb`); a lógica de expansão de compostos pode ficar em `PalpiteJb` como
`componentes(string $sigla, string $palpite): array` (fim do palpite para MC/MCD/CD, arranjos para
MI/CI/MCI), espelhando `buscarPalpitesCotados` do app.

- [x] Unitário de `PalpiteJb::componentes`: MC `1234` → milhar `1234` e centena `234`; CI `123` →
      as 6 centenas.
- [x] Integração: `cfg_palpite_cotado` com M `1234` cotação 0 → venda de M `1234` recusada com
      "Número 1234 indisponível"; cotação 50 → grava; `ativo = 'N'` → grava; MC `51234` com
      centena `234` a 0 → recusada.
- [x] Implementar.

### 5. `cfg_extracao_modalidade` (MÉDIA)

**Arquivos:** `BilheteRestService.php` (`validarModalidadeNaExtracao`), `ModalidadeRestService.php:276-280`;
`tests/integration/bilhete-palpite-jb.test.php` e um caso no teste do `disponiveis`, se existir
(senão, `tests/integration/sorteio-rest.test.php`).

- [x] Integração: sem linhas na extração → vende qualquer modalidade e `disponiveis` lista todas;
      com linha só para M → vende M e recusa C com "Modalidade não disponível nesta extração.";
      `disponiveis` lista só M.
- [x] Regra SQL comum:
      `NOT EXISTS (SELECT 1 FROM cfg_extracao_modalidade WHERE extracao_id = :e) OR EXISTS (... AND modalidade_id = :m)`.
- [x] Implementar nos dois lugares.

### 6. `premiacao_maxima` no `abertos` (contrato)

**Arquivos:** `app/service/jb/SorteioDisponibilidade.php:32-46` (`listarAbertos`, acrescentar
`e.premiacao_maxima`), `app/service/rest/SorteioRestService.php:16`; `tests/integration/sorteios-abertos.test.php`.

- [x] Teste: cada sorteio do `abertos` traz `premiacao_maxima` inteiro.
- [x] Implementar (cast para `int` na resposta).

### 7. Docs

- [x] `docs/references/api-contract.md`: novos erros do `registrar`/`validar` e o campo
      `premiacao_maxima` do `abertos`; `../app-zooloo/docs/references/backend-zooloo.md` igual.
- [x] `docs/product-specs/dominio.md`: "o servidor valida o formato do palpite do JB" e a regra
      "sem linha = todas" de `cfg_extracao_modalidade`; `schema-banco.md`, se descreve a tabela.
- [x] `docs/references/auditoria-paridade-2026-12-06.md`, Conclusão: trocar "a venda limita a
      colocação por ela (`BilheteRestService.php:844`)" por "a venda limita a colocação por ela
      (`validarColocacaoDaExtracao`)" e citar este plano.
- [x] Auditoria do app: marcar ALTA 1 e 2 e os itens de MÉDIA resolvidos.
- [x] `composer check`; mover para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria app-zooloo × app-base.
- 2026-12-14: concluído na branch `fix/app-venda-validacoes`. Desvios do plano:
  - Tarefa 1: `PalpiteJb::validar(sigla, tamanhoMax, palpites)` sem `qtdColocacaoPremio` (não
    entra em nenhuma regra de formato). Mensagens sem ponto final, no formato "<motivo>: <palpite>".
  - Tarefa 3: `validarColocacaoDaExtracao(col_ini, col_fim, premiacao_maxima)` recebe o valor já
    lido; `validarJogoDaExtracao` virou `validarExtracao`, uma consulta só para jogo da extração,
    `premiacao_maxima` e `cfg_extracao_modalidade`. Colocação inicial < 1 também é recusada.
  - Tarefa 4: em vez de `PalpiteJb::componentes` (geraria até 5040 arranjos numa MI de 10
    dígitos), `PalpiteJb::casaCotado` compara cada cotado a 0% com o palpite, como o
    `buscarPalpitesCotados` do app. Os cotados vêm de `ModalidadeRestService::palpitesCotados`
    (mesma origem do `palpites_cotados` do `listar`). O caso "MC `51234`" do plano não é palpite
    válido (MC tem 4 dígitos); o teste usa MC `6789` com a centena `789` a 0%.
  - Tarefa 5: regra SQL em `ModalidadeRestService::sqlModalidadeNaExtracao`, usada nos dois lugares.
  - `tests/integration/fixtures.php`: `premiacao_maxima` padrão da extração de teste passou de 1
    para 5 (os testes vendem do 1º ao 5º).
  - Revisão do Codex (gpt-6-astra, medium): com "sem linha = todas", o `disponiveis` passaria a
    listar modalidades de outros jogos (Quininha num sorteio JB). Corrigido: filtra
    `int_jogo.filtro_banca` = `cad_extracao.filtro_banca`, como o `registrar`; teste cobre.
  - `composer check` passa de 300 s (timeout padrão do Composer) por causa da suíte de
    integração; rodado com `COMPOSER_PROCESS_TIMEOUT=0`.
