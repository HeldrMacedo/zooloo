---
created: 2026-12-07
status: concluido
branch: fix/auditoria-resultado
---

# Auditoria de paridade: lançamento de resultado

## Objetivo

Fechar as falhas do lançamento de resultado apontadas na
[auditoria de paridade](../../references/auditoria-paridade-2026-12-06.md): ALTA 1, 10 e 11, os itens
MÉDIA de Resultado (mínimo de prêmios ao encerrar e texto livre) e o log de lançar, limpar e
encerrar (BAIXA). Vale para JB (`ResultadoForm`) e para Quininha, Seninha e Lotinha
(`*ResultadoForm` em `app/control/quininha|seninha|lotinha/`).

O assert de extração da Quininha está no plano
[2026-12-07-auditoria-correcoes-rapidas](../completed/2026-12-07-auditoria-correcoes-rapidas.md).

## Decisões

1. **Regras comuns num helper só.** Os quatro forms repetem `podeLancar` e a validação das
   dezenas. A regra nova fica em `app/lib/util/ResultadoLancamento.php` (métodos estáticos, sem
   banco) e os forms passam a chamá-la. Os `podeLancar`/`validarNumerosSorteados` dos forms
   viram delegações ou somem, junto com os testes unitários que os chamam.
2. **Mínimo de prêmios igual ao legado** (`permitirBotaoSalvar`, `resultadojb.componet.ts:395-404`):
   o JB só salva com exatamente `premiacao_maxima` milhares, e o encerrar confere de novo (protege
   resultado parcial gravado antes desta mudança).
3. **Correção de sorteio encerrado só por Master e Administrador** (decisão do usuário em
   2026-12-07), com motivo obrigatório e log. O Gerente não corrige. Recusada se algum prêmio do
   sorteio já foi pago (`mov_jb_sorteio.pago_em IS NOT NULL`): desfazer pagamento fica fora deste
   plano.
4. **Log em `system_change_log`** (conexão `log`), no mesmo formato do `DescarregoList::registrarLog`
   (`DescarregoList.php:646-673`): `operation` = `Resultado`, `columnname` = `Lançar`, `Limpar`,
   `Encerrar` ou `Corrigir`, `oldvalue`/`newvalue` com os números.

## Critérios de aceite

- [x] Nenhum dos quatro forms aceita resultado antes de `data_sorteio + hora_sorteio` no horário de
      America/Sao_Paulo (hoje compara só a hora).
- [x] JB: salvar e encerrar exigem exatamente `premiacao_maxima` milhares; cada item é `^\d{4}$`;
      `12345`, `1234;5678` e letras são recusados com mensagem clara, sem erro SQL.
- [x] Qui/Sen/Lot: recusam dezena repetida e fora de `01..qtd_dezenas_grade`.
- [x] Master e Administrador corrigem o resultado de sorteio encerrado (JB e loterias), com motivo
      e log; a trigger reapura os ganhadores; o Gerente não vê a ação e recebe erro pela URL.
- [x] Lançar, limpar, encerrar e corrigir gravam log em `system_change_log`.
- [x] Docs atualizados (domínio, comparativo, auditoria, `tech-debt.md`).
- [x] `composer check` verde e `composer test:integration` sem falhas novas.

## Tarefas

### 1. Helper `ResultadoLancamento::podeLancar` com data (ALTA 1)

**Arquivos:** criar `app/lib/util/ResultadoLancamento.php` e `tests/resultado-lancamento.test.php`;
modificar `ResultadoForm.php:383-386`, `QuininhaResultadoForm.php:108-114`,
`SeninhaResultadoForm.php:107-113`, `LotinhaResultadoForm.php:106-112` e os chamadores no `onSave`.

- [x] Testes unitários (falham sem a classe):
      - sorteio de amanhã às 14:00, agora hoje às 15:00: `false` (o caso da auditoria);
      - sorteio de hoje às 14:00, agora 13:59:59: `false`; agora 14:00:00: `true`;
      - sorteio de ontem às 23:00, agora hoje às 00:10: `true`;
      - `hora_sorteio` vazia: compara só a data (hoje `true`, amanhã `false`).
- [x] Implementar:

      ```php
      final class ResultadoLancamento
      {
          public const FUSO = 'America/Sao_Paulo';

          /** O resultado só entra depois do sorteio: data + hora, no fuso da banca. */
          public static function podeLancar(string $dataSorteio, ?string $horaSorteio, DateTimeImmutable $agora): bool
          {
              $fuso = new DateTimeZone(self::FUSO);
              $sorteio = new DateTimeImmutable($dataSorteio . ' ' . ($horaSorteio ?: '00:00:00'), $fuso);
              return $agora->setTimezone($fuso) >= $sorteio;
          }

          public static function agora(): DateTimeImmutable
          {
              return new DateTimeImmutable('now', new DateTimeZone(self::FUSO));
          }
      }
      ```

- [x] Nos quatro `onSave`: `if (!ResultadoLancamento::podeLancar($sorteio->data_sorteio, $sorteio->hora_sorteio, ResultadoLancamento::agora()))`
      com a mensagem "O sorteio só pode ser lançado após DD/MM/AAAA às HH:MM:SS". Apagar os
      `podeLancar` dos forms e ajustar `tests/zquininha-resultado.test.php`,
      `tests/zseninha-resultado.test.php` e `tests/zzlotinha-resultado.test.php`.
- [x] Incluir `ResultadoLancamento` em `tests/coverage-targets.php` se o padrão do repo pedir.

### 2. Milhares do JB: formato e quantidade (MÉDIA, Resultado)

**Arquivos:** `ResultadoLancamento.php`, `tests/resultado-lancamento.test.php`,
`ResultadoForm.php:380-404` (`onSave`) e `:497-512` (`onConfirmCloseDraw`).

- [x] Testes de `ResultadoLancamento::validarMilhares(string $texto, int $quantidade): string`:
      - `'1234,5678,0000,9999,0001'` com 5 devolve o mesmo texto normalizado (sem espaços);
      - `'12345,...'`, `'1234;5678'`, `'12a4'` e item vazio (`'1234,,5678'`) lançam
        `BusinessException` com o item problemático na mensagem;
      - 3 milhares com quantidade 5 lança "Informe os 5 prêmios";
      - 6 milhares com quantidade 5 lança a mesma mensagem.
- [x] Implementar: `explode(',')`, `trim` de cada item, `preg_match('/^\d{4}$/')` por item,
      `count === $quantidade`.
- [x] `onSave`: montar o texto (campo livre ou `premio_1..10`, como hoje) e passar por
      `validarMilhares($texto, (int) $sorteio->extracao->premiacao_maxima)` antes do `store()`.
- [x] `onConfirmCloseDraw`: trocar o `empty($sorteio->numeros_sorteados)` por
      `validarMilhares($sorteio->numeros_sorteados ?? '', premiacao_maxima)`.
- [x] Teste de integração em `tests/integration/resultado-loterias.test.php` (criado no plano de
      correções rápidas; criar aqui se ainda não existir): extração JB com `premiacao_maxima = 5`
      e sorteio de ontem; salvar com 3 milhares é recusado; encerrar sorteio com 3 milhares
      gravadas por SQL é recusado e a situação continua `'A'`.

### 3. Dezenas de Quininha, Seninha e Lotinha (ALTA 10)

**Arquivos:** `ResultadoLancamento.php`, `tests/resultado-lancamento.test.php`,
`*ResultadoForm.php` (`validarNumerosSorteados` e `onSave`).

A grade vem de `cad_modalidade.qtd_dezenas_grade` (hoje 80 para Quininha e Seninha e 25 para a
Lotinha).

- [x] Testes de `ResultadoLancamento::validarDezenas(string $texto, int $quantidade, int $grade): string`:
      - `'05,05,10,20,30'` (5, 80) lança "Dezena repetida: 05";
      - `'00,10,20,30,40'` e `'81,10,20,30,40'` (5, 80) lançam "fora da faixa 01 a 80";
      - `'26,...'` com grade 25 lança;
      - 4 dezenas com quantidade 5 lança;
      - `'1,2,3,4,5'` lança (2 dígitos por dezena, igual a hoje);
      - válido devolve normalizado.
- [x] Implementar com `array_count_values` para a repetida e `(int)` entre 1 e `$grade`.
- [x] Cada form busca a grade com
      `SELECT MAX(m.qtd_dezenas_grade) FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id WHERE j.filtro_banca = :filtro`
      (método estático `grade()` no form, dentro da transação do `onSave`) e chama
      `validarDezenas($texto, self::DEZENAS, $grade)`. Sem modalidade cadastrada: recusar com
      "Cadastre a modalidade antes de lançar o resultado".
- [x] Apagar os `validarNumerosSorteados` dos forms e ajustar os três testes unitários.

### 4. Log de lançar, limpar e encerrar (BAIXA)

**Arquivos:** `ResultadoLancamento.php` (ou classe própria `ResultadoLog` em `app/lib/util/` se o
helper ficar com banco), os quatro forms.

- [x] Teste de integração: lançar, limpar e encerrar um sorteio de teste e conferir três linhas em
      `system_change_log` (conexão `log`) com `operation = 'Resultado'`, `primarykey = sorteio_id` e
      os números em `newvalue`.
- [x] Implementar `registrar(string $acao, MovSorteio $sorteio, string $antes, string $depois)`
      copiando o formato de `DescarregoList::registrarLog` (`tablename = 'mov_sorteio'`).
- [x] Chamar nos `onSave`, `onConfirmClear` e `onConfirmCloseDraw` dos quatro forms, depois do
      `store()` e antes do `TTransaction::close()`.

### 5. Correção de sorteio encerrado por Master e Administrador (ALTA 11)

**Arquivos:** os quatro forms (ação nova `onCorrigir` + `onConfirmCorrigir`), `EscopoAcesso`
(só leitura do perfil), teste de integração.

Fatos já conferidos: `func_trg_mv_sorteio_regular` zera e reapura os ganhadores sempre que
`numeros_sorteados` muda, inclusive com o sorteio fechado; `func_trg_mv_sorteio_cria_novo_sorteio_aberto`
só age na transição `A → F`, então corrigir um sorteio `F` não cria sorteio novo.

- [x] Conferir que `func_trg_mv_sorteio_qui_sen` e `func_trg_mv_sorteio_lotinha` também reapuram
      com o sorteio `F` (ler a função no banco). Se não reapurarem, parar e registrar aqui antes de
      seguir para as loterias.
- [x] Testes de integração (JB): sorteio encerrado com uma aposta que ganhou no 1º; Master corrige
      a 1ª milhar; conferir que a aposta deixa de ganhar (`mov_jb_sorteio.sorteado = 'N'`) e que há
      log `Corrigir` com o motivo. Repetir como Administrador. Gerente recebe "Só Master e
      Administrador corrigem sorteio encerrado". Sorteio com prêmio pago (`pago_em` preenchido por
      SQL) é recusado.
- [x] Implementar no `ResultadoForm`: botão "Corrigir resultado" visível só com
      `situacao = 'F'` e `in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true)`;
      `onCorrigir` pede o
      motivo (`TInputDialog`) e `onConfirmCorrigir` revalida o perfil no servidor, recusa se houver
      prêmio pago, valida com `validarMilhares`, grava e registra o log com o motivo.
- [x] Repetir nos três forms de loteria com `validarDezenas`.

### 6. Docs

- [x] `docs/product-specs/dominio.md`: regra do lançamento (data + hora, todos os prêmios, quem
      corrige sorteio encerrado).
- [x] Comparativo e auditoria: marcar ALTA 1, 10, 11 e os itens MÉDIA/BAIXA resolvidos.
- [x] `tech-debt.md`: registrar "desfazer pagamento ao corrigir sorteio" se a decisão 3 ficar como
      está.
- [x] `composer check`; mover este plano para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria.
- 2026-12-15: tarefas 1 a 6 feitas. Diferenças em relação ao texto do plano:
  - `validarDezenas` reusa `CartelaDezenas::validar` (mesma regra da venda), então a mensagem é
    "Dezena 81 fora da cartela (01 a 80)". A grade vem de `Modalidade::gradeDaBanca`, não de um
    método em cada form.
  - Gravação, trava e log em `ResultadoGravacao` e correção em `ResultadoCorrecao` (`app/service/jb/`),
    comuns aos quatro forms. O diálogo de correção pede os números e o motivo; o form principal continua só leitura.
  - Prêmio pago é conferido por `sorteado_pago = 'S'`, não por `pago_em`: pagamentos antigos não têm
    data.
  - As loterias também conferem tudo ao encerrar, e encerrar de novo é recusado (repetiria o log).
  - O `ResultadoForm` recusa sorteio de outra banca (POST forjado), como os outros três já faziam.
  - Triggers de Quininha/Seninha e Lotinha conferidas: reapuram com o sorteio `F`.
  - **Defeito achado pelos testes:** o Adianti grava `''` como NULL, e depois de "Limpar" a trigger
    não zerava os ganhadores nem apurava o lançamento seguinte. Corrigido pela migration
    `2026-12-15_mov_sorteio_numeros_sem_nulo.sql`.
- 2026-12-15: revisão Codex (`gpt-6.3-astra`, médio). Corrigidos, com teste que falhava antes:
  - salvar ou limpar reabria um sorteio que outro usuário acabava de encerrar (o `store()` grava todos
    os campos): `ResultadoGravacao::travar`, que também acerta o `oldvalue` de correções simultâneas;
  - sorteio aberto com prêmio já pago podia ter os números trocados ou limpos;
  - `PagamentoPremio::pagar` lia os ganhadores antes de esperar uma correção em andamento (pagamento
    parcial, risco de deadlock): trava os itens primeiro, na mesma ordem;
  - extração JB com `premiacao_maxima = 0` encerrava sem números.

  Não aplicados: gravar o log na transação `permission` (a decisão 4 manda a conexão `log`, como no
  Descarrego; resta uma janela mínima em que o log fica e a alteração não). Foram para o
  `tech-debt.md`: data de sorteio encerrado em `VendasPorSorteioList` e `ganhou_premio_total` antigo.
- 2026-12-15: diálogo de correção conferido no painel (Administrador): erro mantém o diálogo aberto,
  sucesso fecha, recarrega o form e grava o log.
