---
created: 2026-12-03
status: concluido
branch: feat/jogos-instantaneos
app: (a criar em ../app-zooloo/docs/exec-plans/active/ depois do contrato da Task 3)
---

# Jogos instantâneos (Milhar, Centena, Dezena e Grupo): backend igual ao legado

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development ou
> superpowers:executing-plans. Passos com checkbox (`- [ ]`).

**Goal:** vender pelo app os quatro jogos instantâneos: **Milhar Instantânea** (MINST, já existe
no legado), **Centena Instantânea** (CINST), **Dezena Instantânea** (DINST) e **Grupo
Instantâneo** (GINST). O sorteio é feito pelo banco no ato da venda, com a trava de prêmio da
banca, e o bilhete já volta com os números sorteados e o prêmio. As pules de referência estão
nesta pasta: `MILHAR-INSTANTÂNEA.pdf`, `CENTENA-INSTANTÂNEA.pdf`, `DEZENA-INSTANTÂNEA.pdf` e
`GRUPO-INSTANTÂNEO.pdf`.

**Architecture:** a regra de dinheiro continua nas triggers que vieram do legado
(`func_trg_mov_jb_sorteio_instantaneo` cria o sorteio, `func_sorteio_milhar_instanaea`
sorteia, `func_trg_mv_sorteio_regular` apura). Uma migration cadastra os três jogos novos em
`int_jogo`, generaliza as triggers da MINST para os quatro jogos (função
`func_jogo_instantaneo(sigla)`) e corrige o que quebra no zooloo: fuso, concorrência, extração
duplicada e laço sem fim. Os quatro jogos dividem **uma** extração instantânea, e cada item
vendido ganha o próprio sorteio de milhares; Centena, Dezena e Grupo são apurados como C, D e G
sobre essas milhares. No PHP, a classe pura `JogoInstantaneo` valida o item. O `registrar`
deixa de exigir `sorteio_id` para os instantâneos e o `detalhe` passa a devolver os números
sorteados. Os quatro jogos viram um tipo de jogo próprio, **Mod. Instantânea**
(`int_jogo.filtro_banca = 5`), como Quininha, Seninha e Lotinha: somem do cadastro normal de
modalidades e do Jogo do Bicho no app. O painel ganha o menu **JB → Instantânea**, onde o admin
configura multiplicador, quantidade de prêmios, limite de palpite, limite de descarga e a trava
da banca de cada modalidade instantânea. A extração instantânea sai das telas de resultado.

**Tech Stack:** PHP 8.2, Adianti 8.1, PostgreSQL 15, harness próprio (`tests/*.test.php`,
`tests/integration/*.test.php`).

## Como o legado funciona (levantado em 2026-12-03)

No allsystem só existe a **Milhar Instantânea** (`int_jogo` 22, `MINST`), e a regra toda está em
triggers. Centena, Dezena e Grupo instantâneos não existem no allsystem: vêm das pules acima,
que são do sistema que a banca usa hoje. O Java não tem endpoint de venda: o POS gravava direto
no banco. As fontes são `../jballsystem/allsystem/scripts_banco_dados/mudanca_05_milhar_instantanea/`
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
   (ramo genérico: um `mov_jb_sort_palpite` por palpite, recortado de `tamanho_max` em
   `tamanho_max`, colocações vindas do cliente) e, se a sigla é `MINST`, chama
   `func_sorteio_milhar_instanaea`. Essa função sorteia 10 milhares aleatórias e grava em
   `numeros_sorteados`, o que dispara a apuração normal do JB em `func_trg_mv_sorteio_regular`
   (`MINST`: palpite = milhar; `C`: palpite = 3 últimos dígitos; `D`: 2 últimos; `G`: grupo, em
   `int_grupo.grupo`, `char(2)` de `01` a `25`).
4. **Trava da banca.** O sorteio é refeito enquanto valer
   `soma_premios_hoje_mudou AND (soma_premios_MINST_hoje > limite_min_sorteio_diario OR previsao_premio_do_item > limite_min_sorteio_colocacao_diario)`.
   Sorteio sem ganhador sempre passa. Limite nulo vira 0, ou seja: sem limites cadastrados a
   MINST nunca paga. No legado, os nomes na tela são "Máximo de prêmios diários" e "Máximo de
   prêmios por poule".
5. **Painel legado.** `cfg_parametros.ativo_instantaneo` só esconde o jogo no combo da modalidade
   (nenhuma trigger confere). Os dois limites aparecem só quando o jogo é MINST. Sorteio `'F'`
   não pode ser cancelado sem uma permissão especial, e bilhete premiado nunca pode. Relatórios
   tratam a extração instantânea como qualquer outra.
6. **Outras funções do banco.** Só cinco funções citam `MINST`: as quatro acima e
   `func_trg_cad_modalidade_mist`. `func_trg_mov_jb_sorteio_previsao` não tem ramo para os jogos
   instantâneos: cai no cálculo genérico (multiplicador da própria modalidade × valor), que
   serve para os quatro.

## Pules de referência (PDFs nesta pasta, 2026-12-03)

As quatro pules saíram do POS que a banca usa hoje, num terminal de demonstração:

| Pule | Jogo | Palpites | Linha da aposta | Total |
|---|---|---|---|---|
| 000001 | MILHAR INSTANTÂNEA | `2545, 6545` | `MINS 1` | R$ 1,00 |
| 000002 | CENTENA INSTANTÂNEA | `667, 498, 846` | `CINS 1 - 2,00` | R$ 6,00 |
| 000003 | DEZENA INSTANTÂNEA | `85, 94` | `DINS 1 ao 5` | R$ 5,00 |
| 000004 | GRUPO INSTANTÂNEO | `15` | `GINS 1` | R$ 1,00 |

O que elas mostram:

- **Cinco prêmios**, não dez: o bloco "Resultado JI" lista 5 milhares com o grupo
  (`1 - 8219 05` ... `5 - 4435 09`; milhar terminada em `00` mostra grupo `25`). A Dezena foi
  jogada do 1º ao 5º, então a colocação vai até 5.
- **O resultado é sempre de milhares**, nos quatro jogos. Centena, Dezena e Grupo conferem a
  parte final da milhar ou o grupo, como no JB comum.
- **Palpites:** Milhar com 4 dígitos, Centena com 3, Dezena com 2, Grupo com 2 (`15`). Vários
  palpites por item, separados por vírgula.
- **Colocação e valor** iguais aos jogos normais: `1`, `1 ao 5`, valor por palpite (`- 2,00`) ou
  total.
- **Cabeçalho:** "Pule - Sorteio" / "000002 Instantâneo" (no lugar da extração e da data do
  sorteio).
- **Rodapé do resultado:** "Não foi desta vez! Tente a sorte novamente!" e "Prêmio: R$ 0,00".
  O texto do brinde ("ATENÇÃO, TODOS AS APOSTAS A PARTIR DE 5,00...") é a mensagem fixa da banca;
  nenhum brinde foi anexado.
- As siglas impressas (`MINS`, `CINS`, `DINS`, `GINS`) são o nome curto da modalidade no outro
  sistema. Aqui a sigla do jogo é `MINST`/`CINST`/`DINST`/`GINST`; o que sai na pule é a
  `apresentacao` da modalidade cadastrada pela banca.

## Como o app legado (app-base) vende (levantado em 2026-12-03)

`D:\desenvolvimento\app-base` é o APK descompilado do POS (`cambista.sportingplay...jbmobile`).
Ele fala com outro backend (`/Jogo.svc/`, campos `bit*`/`vch*`/`tny*`), então o contrato não se
copia. O que vale é o comportamento que o vendedor conhece. Lá o jogo também se chama
**"rapidinha"** ou **"JI"**.

- **Entrada própria.** O item de menu `INS` abre a lista de modalidades só com tipos
  instantâneos (`a3/k.java:46`). Na lista normal eles nunca aparecem. O carrinho instantâneo só
  aceita tipos instantâneos: **não mistura** com outros jogos (`a3/t.java:146-202`), mas aceita
  instantâneos diferentes entre si.
- **Sem escolha de sorteio nem de data.** A data fica travada em hoje (`PreviewJogoActivity.java:1438`).
  Extração e tipo precisam ter a mesma flag instantânea. Senão: "Extração (X) inválida para
  relizar apostas rapidinha." (`mago/.../repetir/h.java:670`).
- **Janela de venda** por localidade (`strHoraCobrancaInicialJI` / `strHoraCobrancaFinalJI`,
  `a5/w.java:111`). Fora dela: "Limite horario venda excedido". O allsystem não tem esse campo.
- **Palpite, colocação e valor:** sem validação própria de JI no app. Segue a configuração do tipo
  de jogo. A colocação fica escolhida pelo vendedor, como nos jogos normais.
- **Brinde** nunca é oferecido nem anexado em bilhete instantâneo (`i5/a0.java:350,756,829`).
- **Envio:** mesmo POST de aposta, com `bitInstantaneo = true` e sem modo offline. O loader diz
  "Aguarde o sorteio ...". Se a resposta não trouxer os números, o app mostra "Falha ao receber
  jogo." e só deixa **invalidar**. O **reenvio fica oculto**, porque reenviar sortearia de novo
  (`PreviewJogoActivity.java:637-645`).
- **Resposta usada:** `arrJI` (lista de `vchNumero` + `vchGrupo`, um por prêmio) e `numValorPremio`
  (prêmio total do bilhete). `intTipoRetornoJogoInstantaneo` e `strMsgPremioJogoInstantaneo` vêm na
  resposta, mas o app não lê.
- **Comprovante** (`helper/comprovante/s.java:424-463`), depois das apostas e do "Vale o impresso"
  (as pules acima confirmam o formato):

  ```
  Resultado JI:
  1 - 4821 06
  2 - 0937 10
  ...
  parabéns !                                    (prêmio > 0)
  Não foi desta vez! Tente a sorte novamente!   (prêmio 0)
  Prêmio: R$ 0,00
  ```

  Com `bitPuleReduzidaJI` ligado, o comprovante sai sem "Aut:", sem rodapé e sem a frase.
- **Reimpressão** vem pronta do servidor. Cancelamento e resultados: nada específico no app.

## Estado do zooloo hoje

- As triggers 2–4 já estão nos bancos `applications` e `teste` (vieram com o dump). O ramo
  `MINST` existe em `func_trg_mv_sorteio_regular` e em `func_trg_mv_jb_sorteio_atualiza_palpites`
  (migration `2026-11-29_modalidade_base_deterministica.sql`).
- `int_jogo` vai até o 37 (`LOT`). Centena, Dezena e Grupo instantâneos não existem.
- Nenhum dos dois bancos tem modalidade de jogo instantâneo nem extração instantânea.
- O app marca MINST como `nao_suportada` (`../app-zooloo/app/aposta/modalidades.tsx`).
- `BilheteRestService::registrar` exige `sorteio_id` de um sorteio aberto, o que derruba a MINST.
- `int_jogo` 22 tem `informar_valores_modalidade = 'N'`. Com isso o `ModalidadeForm` desabilita o
  multiplicador, e sem multiplicador o prêmio fica 0.
- O banco roda em UTC: a trigger grava `data_sorteio = now()::date`, que vira o dia seguinte
  depois das 21h em São Paulo.

## Decisões (recomendação; confirmar com o usuário antes da Task 1)

1. **Sem `sorteio_id` do app.** O item instantâneo pode vir sem `sorteio_id`, porque o backend
   escolhe a extração instantânea. Se vier um, é ignorado (como no legado, a trigger sobrescreve).
2. **Bilhete instantâneo só com instantâneos.** Se o bilhete misturar um jogo instantâneo com
   outro jogo, a venda é recusada. Instantâneos diferentes entre si (Milhar + Grupo, por exemplo)
   podem ir no mesmo bilhete, como no carrinho do app-base. Cada item ganha o próprio sorteio, e
   o PHP regrava `mov_jb.sorteios_ids` com todos.
3. **Ligados/desligados juntos** por `cfg_parametros.ativo_instantaneo`: `'N'` = os quatro
   desligados, sem linha = ligados. É o `parametro` do tipo de jogo 5 em
   `ModalidadeRestService::JOGOS`, então vale a mesma regra de `jogoDesligado` dos outros jogos.
   Vale também o `int_jogo.ativo` de cada jogo e a modalidade ativa. Diferente do legado, o
   backend confere na venda.
4. **Sem janela de venda nesta entrega**, como no allsystem: a extração tem 23:59 só por
   formalidade. O app-base tinha uma janela por localidade (`strHoraCobrancaInicialJI/FinalJI`),
   mas o allsystem não tem onde cadastrá-la. Vai para `tech-debt.md`, e entra num plano próprio se
   a banca pedir. Dia fechado (`FechamentoDia`) e versão mínima do app continuam valendo.
5. **Palpites por jogo**, sem repetir no item:
   - Milhar: 4 dígitos (`/^\d{4}$/`), `0000` a `9999`;
   - Centena: 3 dígitos (`/^\d{3}$/`);
   - Dezena: 2 dígitos (`/^\d{2}$/`);
   - Grupo: 2 dígitos de `01` a `25` (`/^(0[1-9]|1\d|2[0-5])$/`). O app manda `05`, não `5`: a
     apuração compara com `int_grupo.grupo`, que é `char(2)`.

   **Colocação:** de 1 até a `qtd_premios` da modalidade (decisão 8), escolhida pelo app como
   nos jogos normais. O legado não validava nada disso, mas a trigger recorta o texto de `tamanho_max` em
   `tamanho_max` e quebraria com outro formato.
6. **Trava da banca igual ao legado**, inclusive "sem limite = nunca paga". Os limites ficam em
   cada modalidade. Para ninguém cair nisso sem saber, o painel passa a exigir os dois limites
   (> 0) ao salvar uma modalidade instantânea.
7. **Soma diária por jogo.** A trava compara o limite da modalidade com a soma de prêmios de hoje
   do **mesmo jogo** (todas as modalidades MINST juntas, todas as CINST juntas...). Para a MINST
   isso é exatamente o legado. A alternativa (somar os quatro jogos juntos) faria uma Dezena
   premiada travar a Milhar.
8. **Quantidade de prêmios por modalidade**, configurada pelo admin na tela JB → Instantânea:
   coluna nova `cad_modalidade.qtd_premios` (`smallint`, de 1 a 10, padrão 5, como nas pules; o
   legado sorteava sempre 10). A função sorteia `qtd_premios` milhares para o item, e a colocação
   vai até esse número. Cada jogo tem uma modalidade só (o cadastro não deixa repetir), então dá
   para ter, por exemplo, Milhar com 5 prêmios e Grupo com 3.
9. **Uma extração para os quatro jogos**, chamada `INSTANTANEO` / `INSTANT`, com
   `premiacao_maxima = 10` (o teto da apuração; quem decide é a `qtd_premios`). A pule mostra
   "Sorteio Instantâneo", sem nome de extração. A extração continua com `filtro_banca = 1`:
   `func_trg_mv_sorteio_regular` escolhe a apuração pelo `filtro_banca` da extração, e a do JB é
   a que confere M/C/D/G.
10. **Cancelamento pelo app: proibido** para bilhete com jogo instantâneo ("o sorteio já foi
    feito"). Sem isso, o vendedor poderia cancelar só os bilhetes perdedores. No legado só um
    perfil especial cancelava. Cancelamento pelo painel fica como está.
11. **Correções no banco**, aceitas como desvio do legado:
    - data e hora do sorteio em America/Sao_Paulo;
    - lock transacional para a soma diária não correr entre duas vendas simultâneas;
    - teto de 1000 tentativas, depois erro e a venda não grava (hoje o laço pode não terminar);
    - milhar sorteada de `0000` a `9999` (o legado nunca sorteava `0000`);
    - não criar uma segunda extração instantânea.
12. **Fora das telas de resultado:** a extração instantânea sai da `ResultadoList` do painel (onde
    lançar resultado reapuraria as vendas do dia) e do `ResultadoRestService::recentes` (seria um
    sorteio por bilhete). Relatórios de venda, caixa e prêmio continuam incluindo os
    instantâneos, como no legado.
13. **Resultado no retorno da venda, no formato da pule.** Cada sorteio do `detalhe` traz
    `numeros_sorteados` como lista de `{posicao, numero, grupo, grupo_descricao}` (o mesmo
    `ResultadoSorteio::numeros` dos resultados). O bilhete ganha `premio_total`, a soma de
    `sorteado_valor` (o `numValorPremio` do legado). Se o sorteio falhar, a venda inteira é
    desfeita e o app recebe erro: não existe bilhete instantâneo gravado sem números.
14. **Reenvio do app** usa a mesma `chave_idempotencia` e recebe o mesmo bilhete e os mesmos
    números. É o equivalente seguro ao "reenvio oculto" do app-base. O app nunca gera chave nova
    para um bilhete instantâneo que falhou por rede.
15. **Ids dos jogos novos:** `int_jogo` 38 `CINST` (CENTENA INSTANTANEA), 39 `DINST` (DEZENA
    INSTANTANEA) e 40 `GINST` (GRUPO INSTANTANEO). A migration falha se um desses ids já estiver
    ocupado por outro jogo.
16. **Tipo de jogo próprio: `filtro_banca = 5`, "Mod. Instantânea".** A migration grava
    `int_jogo.filtro_banca = 5` nos jogos 22, 38, 39 e 40 (a extração fica em 1, decisão 9). É o
    mesmo jeito que Quininha (2), Seninha (3) e Lotinha (4) se separam do JB, e resolve de uma
    vez:
    - o cadastro normal de modalidades (`ModalidadeList`/`ModalidadeForm`, que filtram
      `filtro_banca = 1`) deixa de mostrar e de oferecer os jogos instantâneos;
    - `ModalidadeRestService::listar(filtro_banca 1)` deixa de devolvê-los ao app;
    - `ModalidadeRestService::JOGOS` ganha `5 => ['sigla' => 'INST', 'nome' => 'Mod. Instantânea', 'parametro' => 'ativo_instantaneo']`,
      e `jogos()` passa a oferecer esse tipo na Home do app quando há modalidade instantânea
      ativa e o parâmetro não é `'N'`;
    - `listar(filtro_banca 5)` devolve só as modalidades instantâneas, com `qtd_premios`.

    Desvio do legado (lá a MINST era `filtro_banca` 1): relatórios que filtram por tipo de jogo
    passam a mostrar os instantâneos no tipo 5, não no Jogo do Bicho. Sem filtro de tipo, entram
    no total como antes. Os combos de tipo dos relatórios ganham a opção "Mod. Instantânea"
    (Task 5).
17. **Menu JB → Instantânea** (`InstantaneaModalidadeList` e `InstantaneaModalidadeForm`, no
    padrão de `LotinhaModalidadeList`/`LotinhaModalidadeForm`). Campos: jogo (só 22, 38, 39 e 40
    ainda sem modalidade, como no `ModalidadeForm`), apresentação, ordem, ativo, multiplicador,
    quantidade de prêmios, limite de palpite, limite de descarga, máximo de prêmios diários e
    máximo de prêmio por poule. Os dois últimos são a trava da banca (decisão 6) e são
    obrigatórios: sem eles a modalidade nunca paga. O limite de palpite já é conferido na venda
    (`validarLimitePalpite`); o de descarga não tem trigger no banco e serve às telas de descarga
    do painel, como nas outras modalidades.

## Respostas do usuário (2026-12-05)

Prevalecem sobre as decisões acima e sobre o texto das Tasks; ajustar cada Task ao executá-la.

1. O sorteio nasce ao finalizar a compra: um `mov_sorteio` na extração instantânea, já com os
   números e já fechado (`'F'`), para as triggers gravarem o resto e os relatórios identificarem
   a aposta. Ele não entra na regra dos 7 sorteios abertos. **Um sorteio por item**, igual ao
   legado (confirmado em 2026-12-05).
2. Carrinho próprio, como JB, Lotinha, Quininha e Seninha: o bilhete instantâneo não mistura com
   outros tipos de jogo.
3. Confirmada.
4. **Muda a decisão 9.** A extração instantânea não é criada pela trigger de modalidade. O
   `ExtracaoForm` ganha um toggle "Extração instantânea"; ligado, o cadastro fica igual ao legado
   (`hora_limite` 23:59, todos os dias, `premiacao_maxima` 10, `filtro_banca` 1). Só pode existir
   uma extração instantânea (validação no form e índice único parcial no banco).
5. Palpites com os dígitos da decisão 5. Colocação limitada pela `qtd_premios` da modalidade (no
   jogo normal o limite é a `premiacao_maxima` da extração). **Novo:** coluna
   `cad_modalidade.qtd_max_palpites` (nula = sem limite): quantos números o item aceita. Exemplo:
   Milhar em branco aceita quantas milhares quiser; Grupo com 1 aceita um grupo só.
6. Igual ao legado.
7. Igual ao legado (para a MINST a soma é do próprio jogo; Centena, Dezena e Grupo seguem o mesmo
   critério, cada um com a sua soma).
8. Confirmada.
9. Respondida no item 4.
10. App não cancela bilhete instantâneo. No painel, só Master e Administrador cancelam (o Gerente
    não).
11. Igual ao legado, mantendo só as correções que evitam erro: fuso SP, teto de tentativas e
    lock (confirmado em 2026-12-05). A milhar `0000` continua fora do sorteio, como no legado
    (**mudou depois do code review, 2026-12-05:** o sorteio vai de `0000` a `9999`; ver
    `2026-12-05-instantaneos-correcoes-review.md`); a
    extração duplicada é barrada pelo toggle (item 4).
12. **Muda a decisão 12.** O sorteio instantâneo aparece na lista de resultados e nos relatórios,
    como no legado, inclusive no app (`ResultadoRestService::recentes`). No painel, o resultado
    da extração instantânea é somente leitura (confirmado em 2026-12-05).
13. Confirmada.
14. Igual ao legado (reenvio com a mesma `chave_idempotencia` devolve o mesmo bilhete).
15. Confirmada.
16. Confirmada.
17. Confirmada (campos ganham também "quantidade máxima de palpites", item 5).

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
- **Apuração de Centena, Dezena e Grupo:** confere os 3 últimos dígitos, os 2 últimos e o grupo
  da milhar sorteada, com o grupo em dois dígitos. Testes na Task 1 (Dezena e Grupo com todos os
  palpites possíveis sempre ganham na 1ª colocação).
- **Modalidade instantânea sem limites** (nulos): a venda grava, nunca é premiada e o painel não
  deixa salvar sem os limites. Testes nas Tasks 1 e 5.
- **Duas vendas instantâneas ao mesmo tempo:** a segunda espera o lock e enxerga a soma da
  primeira. Não dá para testar no harness. Revisar o `pg_advisory_xact_lock` na Task 1.
- **Reenvio com a mesma `chave_idempotencia`:** devolve o mesmo bilhete e os mesmos números, sem
  sortear de novo. Teste na Task 3.
- **Bilhete instantâneo cancelado pelo painel:** a apuração já ocorreu no insert. O
  `cancelado = 'S'` não desfaz o prêmio gravado, igual ao legado. Registrar em `tech-debt.md`.
- **Mudança do `filtro_banca` dos jogos para 5:** nenhuma trigger usa `int_jogo.filtro_banca`
  (conferido em 2026-12-03: as que usam `filtro_banca` leem o da extração), mas as views
  `vw_premiojb` e `vw_vendajb` expõem o do jogo e os relatórios filtram por ele. Rodar a suíte
  inteira e conferir os relatórios na Task 5.
- **Corpos copiados das triggers grandes** (`func_trg_mv_jb_sorteio_atualiza_palpites`,
  `func_trg_mv_sorteio_regular`): o diff contra `pg_get_functiondef` do banco `teste` tem que
  mostrar só as linhas dos jogos instantâneos.

---

### Task 1: Migration — jogos novos e triggers dos instantâneos

> **Feito em 2026-12-05** (ajustado às respostas do usuário). Arquivo real:
> `app/migrations/2026-12-05_jogos_instantaneos.sql`. Diferenças do texto abaixo: a extração
> instantânea **não** nasce com a modalidade (trigger `trg_cad_modalidade_mist` removida; índice
> único `uq_cad_extracao_instantanea`; o toggle no `ExtracaoForm` fica para a Task 5); coluna nova
> `qtd_max_palpites`; milhar de 0001 a 9999 como no legado; `sorteio_numero = jb_sorteio_id`
> (com `jb_id` dois itens no mesmo bilhete quebravam a unique `(extracao_id, sorteio_numero)`);
> teto de **100** tentativas (cada tentativa apura o sorteio inteiro, ~0,1 s; 1000 dava minutos);
> as duas triggers grandes são alteradas por troca de texto sobre `pg_get_functiondef`. A trigger
> ainda grava `mov_jb.sorteios_ids` só com o sorteio do item: **a Task 3 precisa regravar** com
> todos (cuidado com o `varchar(100)`). Aposta que sempre premia acima da trava (ex.: as 100
> dezenas com limite por poule baixo) esgota as tentativas e a venda falha: a Task 3 traduz o erro.

**Files:**
- Create: `app/migrations/2026-12-03_jogos_instantaneos.sql`
- Test: `tests/integration/jogos-instantaneos-banco.test.php`
- Modify: `app/model/entities/Modalidade.php` (constantes)
- Modify: `docs/references/schema-banco.md`

**Interfaces:**
- Produces (banco):
  - `int_jogo` 38 `CINST`, 39 `DINST`, 40 `GINST`, copiando de 22 o que não muda
    (`qtd_colocacao_premio`, `habilitar_edicao_regular`) e com `tamanho_max` 3, 2, 2 e
    `descricao_grupo` CENTENA, DEZENA, GRUPO.
  - `int_jogo.filtro_banca = 5` nos jogos 22, 38, 39 e 40 (decisão 16).
  - `cad_modalidade.qtd_premios smallint NOT NULL DEFAULT 5 CHECK (qtd_premios BETWEEN 1 AND 10)`
    (decisão 8). As outras modalidades ficam com 5 e ignoram a coluna.
  - Extração instantânea criada com `premiacao_maxima = 10`.
  - `func_jogo_instantaneo(text) RETURNS boolean`: `trim(sigla) IN ('MINST','CINST','DINST','GINST')`.
  - `func_trg_cad_modalidade_mist()`, `func_trg_mov_jb_sorteio_instantaneo()` e
    `func_sorteio_milhar_instanaea(int)` substituídas: valem para os quatro jogos e ganham fuso SP,
    lock, teto, `0000`, `qtd_premios` milhares e a guarda contra duplicar.
  - `func_trg_mv_jb_sorteio_atualiza_palpites()` e `func_trg_mv_sorteio_regular()` substituídas
    com o corpo atual mais as linhas dos jogos novos.
  - `UPDATE int_jogo SET informar_valores_modalidade = 'S' WHERE jogo_id IN (22, 38, 39, 40)`.
- Produces (PHP): `Modalidade::CENTENA_INSTANTANEA = 38`, `DEZENA_INSTANTANEA = 39`,
  `GRUPO_INSTANTANEO = 40` e `Modalidade::INSTANTANEOS = [22, 38, 39, 40]`.
- Produces (fixture para as Tasks 3 e 4): `ji_com_modalidade(int $jogoId, callable $fn, array $campos = [])`.
  Cria a modalidade do jogo instantâneo no banco `teste` (a trigger cria a extração), roda
  `$fn($pdo, $modalidadeId, $extracaoId)` e limpa no `finally`.

- [x] **Step 1: Testes (falham primeiro)** em `tests/integration/jogos-instantaneos-banco.test.php`:

```php
<?php

declare(strict_types=1);

/**
 * Triggers dos jogos instantâneos (MINST, CINST, DINST, GINST) contra o banco `teste`: sorteio
 * criado no ato, data local, apuração por tipo, trava da banca e extração única.
 * Ver docs/exec-plans/active/2026-12-03-milhar-instantanea.md.
 */

/** Multiplicador padrão do teste por jogo: o prêmio esperado de um palpite certo. */
const JI_MULTIPLICADOR = [22 => 4000, 38 => 600, 39 => 60, 40 => 18];

/** Modalidade instantânea com limites folgados; $fn($pdo, $modalidadeId, $extracaoId). */
function ji_com_modalidade(int $jogoId, callable $fn, array $campos = []): void
{
    $pdo = fx_pdo();
    $antes = (int) $pdo->query("SELECT COUNT(*) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
    $c = array_merge([
        'multiplicador' => JI_MULTIPLICADOR[$jogoId], 'limite_min_sorteio_diario' => 1000000,
        'limite_min_sorteio_colocacao_diario' => 1000000, 'qtd_premios' => 5,
    ], $campos);
    $stmt = $pdo->prepare(
        "INSERT INTO cad_modalidade (jogo_id, ordem, apresentacao, multiplicador, ativo,
                limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_premios)
         VALUES (:jogo, 99, 'TESTE INSTANTANEO', :mult, 'S', :dia, :col, :qtd) RETURNING modalidade_id"
    );
    $stmt->execute([':jogo' => $jogoId, ':mult' => $c['multiplicador'],
                    ':dia' => $c['limite_min_sorteio_diario'],
                    ':col' => $c['limite_min_sorteio_colocacao_diario'],
                    ':qtd' => $c['qtd_premios']]);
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
 * Grava um bilhete instantâneo direto no banco (sem PHP), como o POS do legado. Devolve jb_sorteio_id.
 * As colunas de mov_jb não foram conferidas: ajustar às NOT NULL reais do banco `teste` (\d mov_jb).
 */
function ji_venda_sql(PDO $pdo, int $modalidadeId, array $palpites, float $valor = 1.00): int
{
    $vendedor = fx_vendedor($pdo);
    $jbId = (int) $pdo->query(
        "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, sorteios_ids, sorteios_quantidade, vendedor_id,
                bilhete_numero, data_hora, total_bilhete, comissao_valor, comissao_pago, string_autorizacao,
                cancelado, reimpressao)
         SELECT v.area_id, v.coletor_id, NULL, '0', 1, v.vendedor_id, 1, now(), {$valor}, 0, 'N', 'TESTEINST', 'N', 0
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

function ji_sorteio_da_venda(PDO $pdo, int $jbSorteioId): array
{
    return $pdo->query(
        "SELECT ms.*, js.sorteado, js.sorteado_valor, js.previsao_premio, e.premiacao_maxima
           FROM mov_jb_sorteio js
           JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
           JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
          WHERE js.jb_sorteio_id = {$jbSorteioId}"
    )->fetch(PDO::FETCH_ASSOC);
}

/** $n primeiros números com $digitos dígitos (0000..0399, 000..399, 00..99). */
function ji_numeros(int $digitos, int $n): array
{
    return array_map(fn ($i) => str_pad((string) $i, $digitos, '0', STR_PAD_LEFT), range(0, $n - 1));
}

/** Palpites que dão chance real de ganhar em poucas vendas: Dezena e Grupo sempre ganham. */
function ji_muitos_palpites(int $jogoId): array
{
    return match ($jogoId) {
        22 => ji_numeros(4, 400),
        38 => ji_numeros(3, 400),
        39 => ji_numeros(2, 100),
        40 => array_map(fn ($g) => str_pad((string) $g, 2, '0', STR_PAD_LEFT), range(1, 25)),
    };
}

/** O palpite que a 1ª milhar premia, conforme o tipo do jogo. */
function ji_parte_premiada(int $jogoId, string $milhar): string
{
    return match ($jogoId) {
        22 => $milhar,
        38 => substr($milhar, 1),
        39 => substr($milhar, 2),
        40 => str_pad((string) ResultadoSorteio::grupo($milhar), 2, '0', STR_PAD_LEFT),
    };
}

test('instantâneo banco: venda cria sorteio fechado com qtd_premios milhares, data de hoje em São Paulo', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ['1234']));
        assertSameValue($extracaoId, (int) $s['extracao_id']);
        assertSameValue('F', $s['situacao']);
        assertSameValue(10, (int) $s['premiacao_maxima']);
        $hojeSp = $pdo->query("SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date::text")->fetchColumn();
        assertSameValue($hojeSp, $s['data_sorteio']);
        $numeros = explode(',', $s['numeros_sorteados']);
        assertSameValue(5, count($numeros));
        foreach ($numeros as $n) {
            assertTrue((bool) preg_match('/^\d{4}$/', $n), "milhar inválida: {$n}");
        }
    });
});

test('instantâneo banco: quantidade de prêmios vem da modalidade', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ['15']));
        assertSameValue(3, count(explode(',', $s['numeros_sorteados'])));
    }, ['qtd_premios' => 3]);
});

test('instantâneo banco: os quatro jogos são do tipo 5 e a extração continua no JB', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        assertSameValue([5], array_map('intval', $pdo->query(
            'SELECT DISTINCT filtro_banca FROM int_jogo WHERE jogo_id IN (22, 38, 39, 40)'
        )->fetchAll(PDO::FETCH_COLUMN)));
        assertSameValue(1, (int) $pdo->query("SELECT filtro_banca FROM cad_extracao WHERE extracao_id = {$extracaoId}")->fetchColumn());
    });
});

foreach ([22 => 'Milhar', 38 => 'Centena', 39 => 'Dezena', 40 => 'Grupo'] as $jogoId => $nome) {
    test("instantâneo banco: {$nome} com limites folgados ganha e o prêmio bate com a 1ª milhar", function () use ($jogoId) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($jogoId) {
            $palpites = ji_muitos_palpites($jogoId);
            $ganhou = null;
            for ($i = 0; $i < 30 && $ganhou === null; $i++) {
                $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, $palpites));
                if ($s['sorteado'] === 'S') $ganhou = $s;
            }
            assertTrue($ganhou !== null, '30 vendas sem nenhum prêmio');
            $primeira = explode(',', $ganhou['numeros_sorteados'])[0];
            assertTrue(in_array(ji_parte_premiada($jogoId, $primeira), $palpites, true),
                'só a 1ª colocação foi jogada: a 1ª milhar tem que premiar um palpite');
            assertSameValue((float) JI_MULTIPLICADOR[$jogoId], (float) $ganhou['sorteado_valor']);
        });
    });
}

test('instantâneo banco: Dezena e Grupo com todos os palpites ganham na primeira venda', function () {
    foreach ([39, 40] as $jogoId) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($jogoId) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ji_muitos_palpites($jogoId)));
            assertSameValue('S', $s['sorteado'], "jogo {$jogoId}");
        });
    }
});

test('instantâneo banco: prêmio por poule acima do limite nunca ganha', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        for ($i = 0; $i < 5; $i++) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ji_muitos_palpites(39)));
            assertSameValue('N', $s['sorteado'], 'previsão 60 > limite 10: não pode ganhar');
            assertSameValue(0.0, (float) $s['sorteado_valor']);
        }
    }, ['limite_min_sorteio_colocacao_diario' => 10]);
});

test('instantâneo banco: sem limites cadastrados nunca ganha (igual ao legado)', function () {
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        for ($i = 0; $i < 5; $i++) {
            $s = ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $modalidadeId, ji_muitos_palpites(40)));
            assertSameValue('N', $s['sorteado']);
        }
    }, ['limite_min_sorteio_diario' => null, 'limite_min_sorteio_colocacao_diario' => null]);
});

test('instantâneo banco: soma diária é por jogo (Dezena premiada não trava o Grupo)', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $dezena) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($dezena) {
            // Dezena com limite diário 60: o primeiro prêmio de 60 esgota o dia da Dezena.
            $pdo->exec("UPDATE cad_modalidade SET limite_min_sorteio_diario = 60 WHERE modalidade_id = {$dezena}");
            assertSameValue('S', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $dezena, ji_muitos_palpites(39)))['sorteado']);
            assertSameValue('N', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $dezena, ji_muitos_palpites(39)))['sorteado']);
            assertSameValue('S', ji_sorteio_da_venda($pdo, ji_venda_sql($pdo, $grupo, ji_muitos_palpites(40)))['sorteado']);
        });
    });
});

test('instantâneo banco: modalidades de outro jogo instantâneo não criam outra extração', function () {
    ji_com_modalidade(22, function () {
        ji_com_modalidade(38, function (PDO $pdo) {
            ji_com_modalidade(40, function (PDO $pdo) {
                assertSameValue(1, (int) $pdo->query(
                    "SELECT COUNT(*) FROM cad_extracao WHERE extracao_instantanea = 'S'"
                )->fetchColumn());
            });
        });
    });
});
```

  O teste da soma diária depende de a soma do dia começar zerada para a Dezena. Se o banco
  `teste` tiver vendas instantâneas de hoje sobrando de outro teste, a limpeza do
  `ji_com_modalidade` não basta: conferir.

- [x] **Step 2: Rodar e ver falhar.** Os jogos 38–40 não existem, então quase tudo falha. O
  `run.php` não filtra arquivo; para rodar um só:
  `docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'init.php'; require 'tests/integration/fixtures.php'; require 'tests/integration/jogos-instantaneos-banco.test.php'; exit(runTests());\""`
  (os testes das Tasks 3 e 4 também precisam de `bilhete-modalidades.test.php` e
  `bilhete-dezenas.test.php` por causa de `bm_terminal` e `bd_com_sorteio`). Suíte inteira:
  `composer test:integration`.

- [x] **Step 3: Migration** `app/migrations/2026-12-03_jogos_instantaneos.sql`. As três funções
  pequenas vão inteiras abaixo. As duas grandes (`func_trg_mv_jb_sorteio_atualiza_palpites` e
  `func_trg_mv_sorteio_regular`) entram com o corpo copiado de `pg_get_functiondef` do banco
  `teste`, mudando só o que está descrito depois do bloco.

```sql
-- Jogos instantâneos: Milhar (MINST, do allsystem), Centena (CINST), Dezena (DINST) e Grupo
-- (GINST). As triggers da MINST (mudanca_05_milhar_instantanea) passam a valer para os quatro.
-- Regra de prêmio e trava da banca iguais ao legado; muda só: data/hora em America/Sao_Paulo
-- (o banco roda em UTC), lock da soma diária entre vendas simultâneas, teto de tentativas,
-- milhar 0000 sorteável, quantidade de prêmios por modalidade (cad_modalidade.qtd_premios),
-- soma diária por jogo e extração instantânea única. Os quatro jogos viram o tipo de jogo 5
-- ("Mod. Instantânea"), separados do cadastro de modalidades do JB.
-- Plano: docs/exec-plans/active/2026-12-03-milhar-instantanea.md
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-03_jogos_instantaneos.sql

DO $$
DECLARE
    r record;
BEGIN
    FOR r IN SELECT * FROM (VALUES
        (38, 'CINST', 'CENTENA INSTANTANEA', 'CENTENA', 3),
        (39, 'DINST', 'DEZENA INSTANTANEA',  'DEZENA',  2),
        (40, 'GINST', 'GRUPO INSTANTANEO',   'GRUPO',   2)) v(id, sigla, descricao, grupo, tamanho)
    LOOP
        IF EXISTS (SELECT 1 FROM int_jogo WHERE jogo_id = r.id AND trim(abreviacao) <> r.sigla) THEN
            RAISE EXCEPTION 'int_jogo % já é usado por outro jogo', r.id;
        END IF;
        INSERT INTO int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max,
                              ativo, qtd_colocacao_premio, informar_valores_modalidade, habilitar_edicao_regular)
        SELECT r.id, 5, r.grupo, r.descricao, r.sigla, r.tamanho,
               'S', j.qtd_colocacao_premio, 'S', j.habilitar_edicao_regular
          FROM int_jogo j WHERE j.jogo_id = 22
        ON CONFLICT (jogo_id) DO NOTHING;
    END LOOP;
    PERFORM setval('int_jogo_jogo_id_seq', (SELECT max(jogo_id) FROM int_jogo));
END $$;

-- Tipo de jogo próprio, "Mod. Instantânea" (5): some do cadastro normal de modalidades e do JB
-- no app. A extração instantânea continua em 1, porque a apuração do JB é a que confere M/C/D/G.
-- O multiplicador é o prêmio: o painel não pode desabilitá-lo.
UPDATE int_jogo SET filtro_banca = 5, informar_valores_modalidade = 'S' WHERE jogo_id IN (22, 38, 39, 40);

-- Quantidade de prêmios sorteados por item, configurada na tela JB > Instantânea.
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS qtd_premios smallint NOT NULL DEFAULT 5;
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_modalidade_qtd_premios') THEN
        ALTER TABLE cad_modalidade ADD CONSTRAINT ck_modalidade_qtd_premios CHECK (qtd_premios BETWEEN 1 AND 10);
    END IF;
END $$;

CREATE OR REPLACE FUNCTION public.func_jogo_instantaneo(sigla text)
 RETURNS boolean
 LANGUAGE sql
 IMMUTABLE
AS $function$
    SELECT coalesce(trim(sigla) IN ('MINST', 'CINST', 'DINST', 'GINST'), false)
$function$;

CREATE OR REPLACE FUNCTION public.func_trg_cad_modalidade_mist()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
BEGIN
    IF TG_OP = 'INSERT'
       AND EXISTS (SELECT 1 FROM int_jogo j WHERE j.jogo_id = new.jogo_id AND func_jogo_instantaneo(j.abreviacao))
       AND NOT EXISTS (SELECT 1 FROM cad_extracao WHERE extracao_instantanea = 'S') THEN
        INSERT INTO public.cad_extracao
            (filtro_banca, descricao, descricao_mobile, hora_limite, segunda, terca, quarta, quinta,
             sexta, sabado, domingo, premiacao_maxima, ultimo_sorteio_numero, gerar_restante, ativo,
             dia_sorteio_inicial, extracao_instantanea)
        VALUES (1, 'INSTANTANEO', 'INSTANT', '23:59', 'S', 'S', 'S', 'S', 'S', 'S', 'S', 10, 0,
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
         WHERE m.modalidade_id = new.modalidade_id AND func_jogo_instantaneo(j.abreviacao)) THEN

        SELECT min(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S' INTO v_extracao_id;
        IF v_extracao_id IS NULL THEN
            RAISE EXCEPTION 'Jogo instantâneo sem extração instantânea cadastrada';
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

-- Nome herdado do legado (as triggers chamam por ele); sorteia milhares para os quatro jogos.
CREATE OR REPLACE FUNCTION public.func_sorteio_milhar_instanaea(varjbsortid integer)
 RETURNS character varying
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_sorteio_id   integer;
    v_jogo_id      integer;
    v_premios      integer;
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
    -- Quantidade de prêmios da modalidade, nunca acima do teto da extração (a apuração vai até 10).
    SELECT mjs.sorteio_id, cm.jogo_id, least(cm.qtd_premios, coalesce(e.premiacao_maxima, 10)),
           coalesce(cm.limite_min_sorteio_diario, 0),
           coalesce(cm.limite_min_sorteio_colocacao_diario, 0), mjs.previsao_premio
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id
      JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id AND func_jogo_instantaneo(ij.abreviacao)
      JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
      JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
     WHERE mjs.jb_sorteio_id = varjbsortid
      INTO v_sorteio_id, v_jogo_id, v_premios, v_limite_dia, v_limite_col, v_previsao;

    IF v_sorteio_id IS NULL THEN
        RETURN v_ganhador;
    END IF;

    -- Uma venda instantânea por vez: a soma de prêmios do dia é a trava da banca.
    PERFORM pg_advisory_xact_lock(hashtext('func_sorteio_milhar_instanaea'));

    -- Soma do dia só do mesmo jogo (todas as modalidades dele): é a soma do legado para a MINST.
    SELECT coalesce(sum(mjs.sorteado_valor), 0)
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id AND cm.jogo_id = v_jogo_id
      JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
     WHERE ms.data_sorteio = v_hoje
      INTO v_soma_ini;

    LOOP
        v_tentativas := v_tentativas + 1;
        IF v_tentativas > 1000 THEN
            RAISE EXCEPTION 'Jogo instantâneo: não foi possível sortear dentro do limite da banca';
        END IF;

        SELECT string_agg(lpad(floor(random() * 10000)::int::text, 4, '0'), ',')
          FROM generate_series(1, v_premios) INTO v_numeros;
        -- Dispara func_trg_mv_sorteio_regular, que apura as vendas deste sorteio.
        UPDATE mov_sorteio SET numeros_sorteados = v_numeros WHERE sorteio_id = v_sorteio_id;

        SELECT coalesce(sum(mjs.sorteado_valor), 0)
          FROM mov_jb_sorteio mjs
          JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id AND cm.jogo_id = v_jogo_id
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

  Depois do bloco, as duas funções grandes:

  - **`func_trg_mv_jb_sorteio_atualiza_palpites`:** trocar
    `if (jogo_abrev = 'MINST') then` por `if (public.func_jogo_instantaneo(jogo_abrev)) then`.
    Conferir no corpo que CINST, DINST e GINST caem no mesmo ramo genérico da MINST (um
    `mov_jb_sort_palpite` por palpite, recortado por `tamanho_max`, prêmio = multiplicador da
    modalidade). Se algum ramo especial pegar por `jogo_id` ou sigla, ajustar e explicar no
    comentário da migration.
  - **`func_trg_mv_sorteio_regular`:** na lista de conferência por colocação, ao lado das linhas
    de `C`, `D` e `G`, somar:

    ```sql
    or (trim(ijog.abreviacao) = 'CINST' and substring(nsorteado.elem from 2 FOR 3) = mov_jb_sort_palpite.palpite::text)
    or (trim(ijog.abreviacao) = 'DINST' and substring(nsorteado.elem from 3 FOR 2) = mov_jb_sort_palpite.palpite::text)
    or (trim(ijog.abreviacao) = 'GINST' and nsorteado.grupo::text = mov_jb_sort_palpite.palpite::text)
    ```

    O laço `FOR i IN 1..10` e a leitura das colocações já aceitam menos de 10 números (o resto
    fica sem prêmio). Conferir.

  Observação para quem implementa: no legado, o `UPDATE ... = ''` zera a apuração (o ramo
  `DELETE/UPDATE` de `func_trg_mv_sorteio_regular` reseta `sorteado` quando os números mudam).
  O teste "prêmio por poule acima do limite" confere que `sorteado_valor` volta a 0 após a recusa.

- [x] **Step 4: Aplicar nos dois bancos:**
  `docker exec -i applications_db psql -U postgres -d teste -v ON_ERROR_STOP=1 < app/migrations/2026-12-03_jogos_instantaneos.sql`
  (repetir com `-d applications`). Rodar duas vezes no `teste` para provar que é idempotente.
- [x] **Step 5:** constantes em `Modalidade.php` (ver Interfaces) e
  `parent::addAttribute('qtd_premios')`.
- [x] **Step 6: Rodar os testes:** PASS. Rodar também `composer test:integration` inteiro: as
  duas funções grandes servem a todos os jogos.
- [x] **Step 7:** `schema-banco.md`: linha da migration, os jogos 38–40, `filtro_banca` 5,
  `cad_modalidade.qtd_premios` e um parágrafo "Jogos instantâneos" (um sorteio `'F'` por item,
  `qtd_premios` milhares, extração em `filtro_banca` 1, apuração como M/C/D/G, trava da banca
  por jogo, lock, fuso).
- [x] **Step 8: Commit** `feat(instantaneos): centena, dezena e grupo instantâneos e triggers com fuso de São Paulo, lock e extração única`.

### Task 2: `JogoInstantaneo` (validação pura)

> **Feito em 2026-12-05.** Além do texto abaixo: `validarQuantidade(int $qtd, ?int $max)`
> (`qtd_max_palpites`, item 5 das respostas), item sem palpite recusado e milhar `0000` recusada
> na MINST (o sorteio vai de 0001 a 9999, como no legado: ela nunca premiaria). A colocação vai
> até a `qtd_premios` da modalidade.

**Files:**
- Create: `app/service/jb/JogoInstantaneo.php`
- Test: `tests/jogo-instantaneo.test.php`

**Interfaces:**
- Produces:
  - `JogoInstantaneo::SIGLAS = ['MINST', 'CINST', 'DINST', 'GINST']`
  - `JogoInstantaneo::eh(string $sigla): bool`
  - `JogoInstantaneo::validarPalpites(string $sigla, array $palpites): array`: devolve os palpites
    como vieram (strings) ou lança `BusinessException`.
  - `JogoInstantaneo::validarColocacao(int $ini, int $fim, int $max): void`
  - `JogoInstantaneo::FILTRO_BANCA = 5`
  - `JogoInstantaneo::extracaoId(PDO $conn): int`: menor extração instantânea, ou
    `BusinessException('Jogos instantâneos não estão configurados.')`.
  - Liga/desliga não fica aqui: é `ModalidadeRestService::jogoDesligado($conn, 5)` (Task 4).

- [x] **Step 1: Testes (falham primeiro):**

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/service/jb/JogoInstantaneo.php';

test('JogoInstantaneo: reconhece as quatro siglas', function () {
    foreach (['MINST', 'CINST', 'DINST', 'GINST', ' MINST '] as $s) {
        assertTrue(JogoInstantaneo::eh($s), $s);
    }
    assertTrue(!JogoInstantaneo::eh('M'));
    assertTrue(!JogoInstantaneo::eh('G'));
});
test('JogoInstantaneo: aceita o formato de cada jogo', function () {
    assertSameValue(['0000', '1234'], JogoInstantaneo::validarPalpites('MINST', ['0000', '1234']));
    assertSameValue(['667', '498'], JogoInstantaneo::validarPalpites('CINST', ['667', '498']));
    assertSameValue(['00', '85'], JogoInstantaneo::validarPalpites('DINST', ['00', '85']));
    assertSameValue(['01', '15', '25'], JogoInstantaneo::validarPalpites('GINST', ['01', '15', '25']));
});
test('JogoInstantaneo: recusa palpite fora do formato do jogo', function () {
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['123']), 'Milhar inválida: 123');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['12a4']), 'Milhar inválida: 12a4');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', [' 1234']), 'Milhar inválida');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('CINST', ['1234']), 'Centena inválida: 1234');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('DINST', ['5']), 'Dezena inválida: 5');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['26']), 'Grupo inválido: 26');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['00']), 'Grupo inválido: 00');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['5']), 'Grupo inválido: 5');
});
test('JogoInstantaneo: recusa palpite repetido no item', function () {
    assertThrows(fn () => JogoInstantaneo::validarPalpites('MINST', ['1234', '1234']), 'Milhar repetida: 1234');
    assertThrows(fn () => JogoInstantaneo::validarPalpites('GINST', ['15', '15']), 'Grupo repetido: 15');
});
test('JogoInstantaneo: colocação de 1 até o máximo da extração', function () {
    JogoInstantaneo::validarColocacao(1, 5, 5);
    assertThrows(fn () => JogoInstantaneo::validarColocacao(0, 1, 5), 'Colocação inválida');
    assertThrows(fn () => JogoInstantaneo::validarColocacao(1, 6, 5), 'Colocação inválida');
    assertThrows(fn () => JogoInstantaneo::validarColocacao(5, 2, 5), 'Colocação inválida');
});
```

- [x] **Step 2: Rodar e ver falhar:**
  `docker exec -i applications_www sh -lc "cd /var/www/html && php -r \"require 'tests/bootstrap.php'; require 'tests/jogo-instantaneo.test.php'; exit(runTests());\""`
- [x] **Step 3: Implementar:**

```php
<?php

/**
 * Jogos instantâneos (Milhar, Centena, Dezena e Grupo): o banco sorteia milhares no ato da venda
 * (func_sorteio_milhar_instanaea) e apura como M, C, D e G. Aqui só a validação do item que a
 * trigger não faz: ela recorta os palpites pelo tamanho_max do jogo.
 */
final class JogoInstantaneo
{
    public const SIGLAS = ['MINST', 'CINST', 'DINST', 'GINST'];

    /** int_jogo.filtro_banca dos quatro jogos: o tipo de jogo "Mod. Instantânea". */
    public const FILTRO_BANCA = 5;

    /** Formato do palpite e nome usado nas mensagens ([nome, inválido, repetido]). */
    private const PALPITE = [
        'MINST' => ['/^\d{4}$/', 'Milhar inválida', 'Milhar repetida'],
        'CINST' => ['/^\d{3}$/', 'Centena inválida', 'Centena repetida'],
        'DINST' => ['/^\d{2}$/', 'Dezena inválida', 'Dezena repetida'],
        // int_grupo.grupo é char(2): o grupo 5 vem como "05".
        'GINST' => ['/^(0[1-9]|1\d|2[0-5])$/', 'Grupo inválido', 'Grupo repetido'],
    ];

    public static function eh(string $sigla): bool
    {
        return in_array(trim($sigla), self::SIGLAS, true);
    }

    public static function validarPalpites(string $sigla, array $palpites): array
    {
        [$formato, $invalido, $repetido] = self::PALPITE[trim($sigla)];
        $vistos = [];
        foreach ($palpites as $p) {
            $p = (string) $p;
            if (!preg_match($formato, $p)) {
                throw new BusinessException("{$invalido}: {$p}");
            }
            if (isset($vistos[$p])) {
                throw new BusinessException("{$repetido}: {$p}");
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
            throw new BusinessException('Jogos instantâneos não estão configurados.');
        }
        return (int) $id;
    }
}
```

- [x] **Step 4: Rodar:** PASS. Conferir que o autoload do Adianti acha `app/service/jb/` (as outras
  classes da pasta já são carregadas assim).
- [x] **Step 5: Commit** `feat(instantaneos): validação do item dos jogos instantâneos`.

### Task 3: Venda pelo `registrar`, `detalhe` com números e contrato

> **Feito em 2026-12-05** (ajustado às respostas do usuário). Diferenças do texto abaixo:
> `prepararJogo` (usado também pelo `validar`) carrega a modalidade antes do sorteio e devolve
> `instantaneo`; a mistura com outros jogos é recusada no `registrar` e vira `erro_geral` no
> `validar`; `qtd_max_palpites` é conferida (`JogoInstantaneo::validarQuantidade`); o teto de
> tentativas da trava vira a mensagem "Não foi possível fazer o sorteio desta aposta dentro do
> limite da banca. Diminua o valor ou a quantidade de palpites."; `premio_total` soma com
> `Dinheiro`; `bd_com_parametros` substitui o `bji_com_instantaneo`. 13 testes em
> `tests/integration/bilhete-instantaneo.test.php`. `ModalidadeRestService::JOGOS` já tem o tipo 5,
> então `jogos()` mostra "Mod. Instantânea" quando há modalidade ativa (Task 4 cuida do `listar`).

**Files:**
- Modify: `app/service/rest/BilheteRestService.php` (`registrar`, `detalhe`, `cancelar`)
- Test: `tests/integration/bilhete-instantaneo.test.php`
- Modify: `docs/references/api-contract.md`, `../app-zooloo/docs/references/backend-zooloo.md`

**Interfaces:**
- Consumes: `JogoInstantaneo::*` (Task 2) e `ji_com_modalidade` (Task 1, mesmo runner).
- Produces (contrato):
  - `registrar`: o item com modalidade de jogo instantâneo (MINST, CINST, DINST, GINST) aceita
    `sorteio_id` ausente ou 0.
  - `detalhe.sorteios[]` ganha `instantanea: bool`,
    `numeros_sorteados: {posicao: int, numero: string, grupo: int|null, grupo_descricao: string|null}[]`
    (vazio se ainda não sorteado; formato de `ResultadoSorteio::numeros`) e
    `sorteado_colocacao: string`. O `detalhe` ganha `premio_total: float` (soma de
    `sorteado_valor` dos sorteios).
  - Erros novos: `Jogo instantâneo não está liberado para venda.`,
    `Jogo instantâneo é vendido em bilhete separado.`, `Milhar inválida: X`,
    `Centena inválida: X`, `Dezena inválida: X`, `Grupo inválido: X` (e os "repetida/repetido"),
    `Colocação inválida: ...`, `Jogos instantâneos não estão configurados.`,
    `Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.`

- [x] **Step 1: Testes (falham primeiro)** em `tests/integration/bilhete-instantaneo.test.php`.
  Usar `bm_terminal` e `fx_vendedor` como em `bilhete-dezenas.test.php`:

```php
<?php

declare(strict_types=1);

/** Venda dos jogos instantâneos pelo BilheteRestService contra o banco `teste`. */

function bji_registrar(array $jogos, ?string $chave = null): array
{
    $pdo = fx_pdo();
    $vendedor = fx_vendedor($pdo);
    $data = ['terminal_id' => bm_terminal($pdo, $vendedor), 'jogos' => $jogos];
    if ($chave !== null) $data['chave_idempotencia'] = $chave;
    return BilheteRestService::registrar(['_auth' => ['id' => $vendedor['usuario_id']], 'data' => $data]);
}

function bji_item(int $modalidadeId, array $palpites = ['1234'], int $colFim = 1): array
{
    return ['modalidade_id' => $modalidadeId, 'palpites' => $palpites, 'colocacao_inicial' => 1,
            'colocacao_final' => $colFim, 'valor_palpite' => 1.00, 'rateado' => true];
}

/** Liga/desliga cfg_parametros.ativo_instantaneo durante $fn e restaura. */
function bji_com_instantaneo(string $valor, callable $fn): void
{
    $pdo = fx_pdo();
    $tinha = $pdo->query('SELECT COUNT(*) FROM cfg_parametros')->fetchColumn() > 0;
    if (!$tinha) $pdo->exec("INSERT INTO cfg_parametros (ativo_instantaneo) VALUES ('S')");
    $antes = $pdo->query('SELECT ativo_instantaneo FROM cfg_parametros LIMIT 1')->fetchColumn();
    $pdo->exec('UPDATE cfg_parametros SET ativo_instantaneo = ' . $pdo->quote($valor));
    try {
        $fn();
    } finally {
        $tinha ? $pdo->exec('UPDATE cfg_parametros SET ativo_instantaneo = ' . $pdo->quote((string) $antes))
               : $pdo->exec('DELETE FROM cfg_parametros');
    }
}

test('bilhete instantâneo: Milhar vende sem sorteio_id e já devolve os 5 números', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId)]);
        $s = $r['sorteios'][0];
        assertTrue($s['instantanea']);
        assertSameValue(5, count($s['numeros_sorteados']));
        $n = $s['numeros_sorteados'][0];
        assertSameValue(1, $n['posicao']);
        assertTrue((bool) preg_match('/^\d{4}$/', $n['numero']));
        assertSameValue(ResultadoSorteio::grupo($n['numero']), $n['grupo']);
        assertSameValue('MINST', $s['modalidade_sigla']);
        assertTrue(in_array($s['sorteado'], ['S', 'N'], true));
        assertSameValue((float) $s['sorteado_valor'], (float) $r['premio_total']);
    });
});

test('bilhete instantâneo: Centena, Dezena e Grupo vendem com os palpites das pules', function () {
    foreach ([38 => ['667', '498', '846'], 39 => ['85', '94'], 40 => ['15']] as $jogoId => $palpites) {
        ji_com_modalidade($jogoId, function (PDO $pdo, int $modalidadeId) use ($palpites) {
            $r = bji_registrar([bji_item($modalidadeId, $palpites, 5)]);
            assertTrue($r['sorteios'][0]['instantanea']);
            assertSameValue(5, count($r['sorteios'][0]['numeros_sorteados']));
        });
    }
});

test('bilhete instantâneo: Milhar e Grupo no mesmo bilhete, dois sorteios, sorteios_ids com os dois', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $milhar) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($milhar) {
            $r = bji_registrar([bji_item($milhar, ['1111']), bji_item($grupo, ['15'])]);
            $ids = array_map(fn ($s) => $s['sorteio_id'], $r['sorteios']);
            assertSameValue(2, count(array_unique($ids)));
            $jb = $pdo->query("SELECT sorteios_ids, sorteios_quantidade FROM mov_jb WHERE jb_id = {$r['jb_id']}")->fetch(PDO::FETCH_ASSOC);
            sort($ids);
            assertSameValue(implode(',', $ids), $jb['sorteios_ids']);
            assertSameValue(2, (int) $jb['sorteios_quantidade']);
        });
    });
});

test('bilhete instantâneo: reenvio com a mesma chave não sorteia de novo', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        $chave = 'inst-' . bin2hex(random_bytes(6));
        $a = bji_registrar([bji_item($modalidadeId)], $chave);
        $b = bji_registrar([bji_item($modalidadeId)], $chave);
        assertTrue($b['reenvio']);
        assertSameValue($a['sorteios'][0]['numeros_sorteados'], $b['sorteios'][0]['numeros_sorteados']);
    });
});

test('bilhete instantâneo: desligado em cfg_parametros não vende nenhum dos quatro', function () {
    ji_com_modalidade(39, function (PDO $pdo, int $modalidadeId) {
        bji_com_instantaneo('N', function () use ($modalidadeId) {
            assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['85'])]), 'Jogo instantâneo não está liberado para venda.');
        });
    });
});

test('bilhete instantâneo: misturar com Jogo do Bicho é recusado', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        bd_com_sorteio(1, function (PDO $pdo, int $sorteioId) use ($modalidadeId) {
            $milhar = (int) $pdo->query("SELECT modalidade_id FROM cad_modalidade WHERE jogo_id = 2 AND ativo = 'S' LIMIT 1")->fetchColumn();
            $jb = bji_item($milhar) + ['sorteio_id' => $sorteioId];
            assertThrows(fn () => bji_registrar([$jb, bji_item($modalidadeId)]), 'Jogo instantâneo é vendido em bilhete separado.');
        });
    });
});

test('bilhete instantâneo: palpite fora do formato e colocação 6 são recusados', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['123'])]), 'Milhar inválida: 123');
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['1234'], 6)]), 'Colocação inválida');
    });
    ji_com_modalidade(40, function (PDO $pdo, int $modalidadeId) {
        assertThrows(fn () => bji_registrar([bji_item($modalidadeId, ['5'])]), 'Grupo inválido: 5');
    });
});

test('bilhete instantâneo: vendedor não cancela pelo app', function () {
    ji_com_modalidade(38, function (PDO $pdo, int $modalidadeId) {
        $r = bji_registrar([bji_item($modalidadeId, ['667'])]);
        $vendedor = fx_vendedor($pdo);
        $antes = $pdo->query("SELECT pode_cancelar FROM cad_vendedor WHERE vendedor_id = {$vendedor['vendedor_id']}")->fetchColumn();
        $pdo->exec("UPDATE cad_vendedor SET pode_cancelar = 'S' WHERE vendedor_id = {$vendedor['vendedor_id']}");
        try {
            assertThrows(
                fn () => BilheteRestService::cancelar(['_auth' => ['id' => $vendedor['usuario_id']], 'bilhete_id' => $r['jb_id']]),
                'Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.'
            );
        } finally {
            $pdo->exec("UPDATE cad_vendedor SET pode_cancelar = " . $pdo->quote((string) $antes) . " WHERE vendedor_id = {$vendedor['vendedor_id']}");
        }
    });
});
```

  Se `fx_vendedor` não devolver `vendedor_id`, ajustar pela assinatura real em `fixtures.php`.

- [x] **Step 2: Rodar e ver falhar.**
- [x] **Step 3: `registrar`.** No laço dos jogos, carregar a modalidade **antes** de validar o
  sorteio e separar o ramo instantâneo:

```php
                $modalidade_id = (int) ($jogo['modalidade_id'] ?? 0);
                if (!$modalidade_id) throw new Exception('modalidade_id inválido');
                $jogo_info = self::getJogoDaModalidade($modalidade_id);
                $instantaneo = JogoInstantaneo::eh($jogo_info['abreviacao']);

                if ($instantaneo)
                {
                    $conn = TTransaction::get();
                    if (trim((string) $jogo_info['jogo_ativo']) !== 'S'
                        || ModalidadeRestService::jogoDesligado($conn, JogoInstantaneo::FILTRO_BANCA))
                    {
                        throw new BusinessException('Jogo instantâneo não está liberado para venda.');
                    }
                    // O sorteio nasce na venda (func_trg_mov_jb_sorteio_instantaneo); aqui só
                    // confere que a extração existe. Colocação até a qtd_premios da modalidade.
                    $sorteio_id = 0;
                    JogoInstantaneo::extracaoId($conn);
                    $palpites   = JogoInstantaneo::validarPalpites($jogo_info['abreviacao'], $palpites);
                    JogoInstantaneo::validarColocacao($col_ini, $col_fim, (int) $jogo_info['qtd_premios']);
                    $temInstantaneo = true;
                }
                else
                {
                    if (!$sorteio_id) throw new Exception('sorteio_id inválido');
                    self::validarSorteioAberto($sorteio_id, $vendedor->area_id);
                    $temOutroJogo = true;
                }
                self::validarLimitePalpite($sorteio_id, $modalidade_id, $vendedor->area_id, $valor_palpite);
```

  `getJogoDaModalidade` passa a devolver também `m.qtd_premios`. Como o ramo usa
  `jogoDesligado(5)`, este passo já soma a linha 5 em `ModalidadeRestService::JOGOS`
  (decisão 16); `jogos()`/`listar()` ficam para a Task 4. Conferir que `validarJogoLigado`
  (Quininha/Seninha/Lotinha) não pega o tipo 5 por engano.
  Manter as validações atuais de modalidade inativa, `SEM_APURACAO`, `validarJogoDaExtracao` (só
  fora do ramo instantâneo: a extração é `filtro_banca` 1 e o jogo é 5) e cartela. Depois do laço:
  `if (!empty($temInstantaneo) && !empty($temOutroJogo)) throw new BusinessException('Jogo instantâneo é vendido em bilhete separado.');`.
  No `$sorteiosMap`, um item instantâneo não pode ser agrupado com outro pela chave 0. Usar uma
  lista própria (`$instantaneos[] = [...]`) e gravar cada item com `sorteio_id = 0`; a trigger
  troca. Depois de gravar todas as linhas, regravar o cabeçalho:

```php
            if (!empty($temInstantaneo))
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

  `$jb->sorteios_ids` inicial para bilhete instantâneo: `'0'` (é sobrescrito).
- [x] **Step 4: `detalhe`.** No SELECT, somar `ms.numeros_sorteados`, `js.sorteado_colocacao`,
  `e.extracao_instantanea` e `e.filtro_banca`. No `array_map`:

```php
                        'instantanea'            => trim((string) $s['extracao_instantanea']) === 'S',
                        // Mesmo formato dos resultados: o app imprime "1 - 4821 06" como na pule.
                        'numeros_sorteados'      => ResultadoSorteio::numeros($s['numeros_sorteados'], (int) $s['filtro_banca']),
                        'sorteado_colocacao'     => trim((string) ($s['sorteado_colocacao'] ?? '')),
```

  No retorno do `detalhe`, somar
  `'premio_total' => round(array_sum(array_map(fn ($s) => (float) $s['sorteado_valor'], $sorteios)), 2)`.
  Os campos novos valem para todo bilhete. Num sorteio de JB ainda aberto, `numeros_sorteados` vem `[]`.

- [x] **Step 5: `cancelar`.** Depois de conferir dono e "já cancelado":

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
                throw new BusinessException('Bilhete instantâneo não pode ser cancelado: o sorteio já foi feito.');
            }
```

- [x] **Step 6: Rodar** `bilhete-instantaneo` e a suíte de bilhete inteira (`bilhete-*.test.php`): PASS.
- [x] **Step 7: Contrato.** Em `api-contract.md`, na seção do `BilheteRestService`: os quatro
  jogos instantâneos sem `sorteio_id`, bilhete só de instantâneos, formato de palpite por jogo,
  colocação de 1 até a `qtd_premios` da modalidade, campos novos do `detalhe` (valem para todo bilhete), erros
  novos e cancelamento proibido. Avisar em `../app-zooloo/docs/references/backend-zooloo.md`.
  Notas para o app, tiradas do app-base e das pules:
  - tipo de jogo próprio na Home ("Mod. Instantânea", `filtro_banca` 5, vindo de `jogos`) e
    carrinho só de instantâneos (podem misturar entre si); as modalidades vêm de
    `listar(filtro_banca 5)` e não aparecem mais no Jogo do Bicho;
  - sem escolha de sorteio; colocação até a `qtd_premios` da modalidade;
  - Grupo com dois dígitos (`05`);
  - loader "Aguarde o sorteio...";
  - em erro de rede, reenviar com a mesma `chave_idempotencia`;
  - pule com "Pule - Sorteio" / "{bilhete} Instantâneo", o bloco "Resultado JI"
    (`posicao - numero grupo`), a frase "parabéns !" ou "Não foi desta vez! Tente a sorte
    novamente!" e "Prêmio: R$ {premio_total}".
- [x] **Step 8: Commit** `feat(instantaneos): venda dos jogos instantâneos pelo app com resultado no ato`.

### Task 4: Listagens para o app (tipo "Mod. Instantânea", modalidades e resultados)

> **Feito em 2026-12-05.** Diferenças do texto abaixo, pela resposta 12 (2026-12-05): o sorteio
> instantâneo **continua** nos resultados do app (`ResultadoSorteio::listar` não filtra a extração
> instantânea) e cada resultado ganha `instantanea: bool`. O teste de resultados confere que o
> sorteio da venda aparece no `recentes` com `instantanea: true`. `listar` também devolve
> `qtd_max_palpites` (`int|null`, resposta 5). O commit saiu como
> `feat(instantaneos): modalidades instantâneas no app e sorteio instantâneo nos resultados`.

**Files:**
- Modify: `app/service/rest/ModalidadeRestService.php` (`JOGOS`, `jogos`, `listar`)
- Modify: `app/service/jb/ResultadoSorteio.php` (`listar`)
- Test: `tests/integration/bilhete-instantaneo.test.php` (acrescentar) e `tests/integration/resultado-rest.test.php`

**Interfaces:**
- Produces (contrato):
  - `jogos` devolve `{filtro_banca: 5, sigla: 'INST', nome: 'Mod. Instantânea'}`, depois de
    Lotinha, quando há modalidade instantânea ativa em jogo ativo e `ativo_instantaneo` não é
    `'N'` (a linha 5 de `JOGOS` entrou na Task 3).
  - `listar(filtro_banca 1)` não devolve mais os jogos instantâneos (saem pelo `filtro_banca` 5
    do `int_jogo`, sem filtro novo no PHP).
  - `listar(filtro_banca 5)` devolve só as modalidades instantâneas, com o campo novo
    `qtd_premios: int` (vale em todo `listar`; nos outros jogos vem 5 e o app ignora).
  - `ResultadoSorteio::listar` ignora `e.extracao_instantanea = 'S'`.

- [x] **Step 1: Testes (falham primeiro):**

```php
test('modalidades: instantâneos não aparecem no Jogo do Bicho, só no tipo 5', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $milhar) {
        ji_com_modalidade(40, function (PDO $pdo, int $grupo) use ($milhar) {
            $ids = fn (int $filtro) => array_column(ModalidadeRestService::listar(['filtro_banca' => $filtro]), 'modalidade_id');
            assertTrue(!in_array($milhar, $ids(1), true));
            assertTrue(!in_array($grupo, $ids(1), true));
            assertSameValue([$milhar, $grupo], array_values(array_intersect($ids(5), [$milhar, $grupo])));
            $mod = array_values(array_filter(ModalidadeRestService::listar(['filtro_banca' => 5]),
                fn ($m) => $m['modalidade_id'] === $grupo))[0];
            assertSameValue(5, $mod['qtd_premios']);
        });
    });
});

test('jogos: Mod. Instantânea aparece com modalidade ativa e some quando desligada', function () {
    $tem = fn () => in_array(5, array_column(ModalidadeRestService::jogos([]), 'filtro_banca'), true);
    ji_com_modalidade(39, function () use ($tem) {
        bji_com_instantaneo('S', function () use ($tem) {
            $inst = array_values(array_filter(ModalidadeRestService::jogos([]), fn ($j) => $j['filtro_banca'] === 5))[0];
            assertSameValue(['filtro_banca' => 5, 'sigla' => 'INST', 'nome' => 'Mod. Instantânea'], $inst);
        });
        bji_com_instantaneo('N', fn () => assertTrue(!$tem()));
    });
});

test('resultados: sorteio instantâneo não aparece nos recentes', function () {
    ji_com_modalidade(22, function (PDO $pdo, int $modalidadeId, int $extracaoId) {
        fx_vincular_area($pdo, $extracaoId, fx_vendedor($pdo)['area_id']);
        bji_registrar([bji_item($modalidadeId)]);
        $hoje = $pdo->query("SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date::text")->fetchColumn();
        $lista = ResultadoSorteio::listar($pdo, (int) fx_vendedor($pdo)['area_id'], $hoje, 1);
        assertSameValue([], array_values(array_filter($lista, fn ($r) => $r['extracao_id'] === $extracaoId)));
    });
});
```

  O teste de `jogos` só confere a ausência quando desligado se não houver outra modalidade
  instantânea ativa no banco `teste`; conferir antes.

- [x] **Step 2: Rodar e ver falhar.**
- [x] **Step 3:** em `ModalidadeRestService`: `jogos()` já percorre `JOGOS`, então basta a linha 5
  (Task 3) e ajustar o docblock ("JB, Quininha, Seninha, Lotinha, Mod. Instantânea"). Em
  `listar`, somar `m.qtd_premios` no SELECT e `'qtd_premios' => (int) $row['qtd_premios']` no
  retorno; o `WHERE j.filtro_banca = :filtro` já separa os instantâneos. Em
  `ResultadoSorteio::listar`, `AND e.extracao_instantanea = 'N'` no WHERE.
- [x] **Step 4: Rodar:** PASS. Rodar também `bilhete-modalidades.test.php` e
  `sorteio-rest.test.php`: o JB perdeu a MINST da lista.
- [x] **Step 5:** `api-contract.md`: `jogos` (tipo 5), `listar` (`filtro_banca` 5, `qtd_premios`,
  instantâneos fora do 1) e `recentes` (sem a instantânea). Avisar em
  `../app-zooloo/docs/references/backend-zooloo.md`: o app deixa de marcar MINST como
  `nao_suportada` no JB (ela não vem mais ali) e ganha o card "Mod. Instantânea" na Home.
- [x] **Step 6: Commit** `feat(instantaneos): tipo de jogo Mod. Instantânea para o app e resultados sem a extração instantânea`.

### Task 5: Painel — menu JB → Instantânea, modalidades do JB, resultado, extração e relatórios

> **Feito em 2026-12-05** (ajustado às respostas do usuário). Diferenças do texto abaixo:
> - **Extração instantânea por toggle (resposta 4).** O `ExtracaoForm` ganhou o combo "Extração
>   instantânea" (só no cadastro; na edição vale o do banco e o campo fica bloqueado). Ligado, grava
>   os valores do legado (`ExtracaoForm::VALORES_INSTANTANEA`: 23:59, prêmio máximo 10,
>   `gerar_restante` N, todos os dias) e recusa uma segunda ("Já existe uma extração instantânea:
>   ..."), além do índice `uq_cad_extracao_instantanea`. A `ExtracaoList` **não** mudou: a
>   extração instantânea aparece nela (é cadastrada ali). A modalidade não cria extração.
> - **Resultado só leitura (resposta 12).** A `ResultadoList` lista o sorteio instantâneo e o combo
>   de extração inclui a instantânea; o `ResultadoForm` recusa salvar, limpar e encerrar com
>   "Resultado do sorteio instantâneo não pode ser alterado.".
> - `InstantaneaModalidadeForm` com `qtd_max_palpites` (resposta 17; vazio = sem limite), jogo
>   num `TCombo` montado por SQL (instantâneos ativos sem modalidade) e bloqueado na edição; sem
>   campo `ordem` (novo = `MAX(ordem) + 1`). `IntJogo::FILTRO_BANCA_INSTANTANEO = 5`.
> - Migration com a data real: `2026-12-05_instantanea_programas.sql`, aplicada em `applications`
>   e `teste`. Master e Administrador: lista e formulário; Gerente: só a lista, em
>   `EscopoAcesso::SOMENTE_LEITURA_GERENTE` (também em `2026-11-29_perfis_acesso.sql` e no teste
>   de perfis).
> - **Cancelamento pelo painel (resposta 10):** o painel ainda não cancela bilhete nenhum
>   (`ConsultaVendasList` sem cancelar, ver comparativo). A regra "só Master e Administrador
>   cancelam bilhete instantâneo" ficou em `tech-debt.md` para quando o cancelamento existir.
> - Relatórios: só o `GeralFinanceiroList` tem combo de tipo por `filtro_banca`; ganhou
>   `5 => 'MOD. INSTANTÂNEA'`. O rótulo `4 => 'BILHETINHO'` (o filtro 4 é Lotinha) é anterior e
>   ficou como está. `PremiacaoList` só trata Quininha/Seninha por `jogo_id`; os instantâneos
>   mostram a colocação como o JB.
> - O `ef_post` dos testes manda `calculo_id` 1: `cad_extracao.calculo_id` é NOT NULL e o
>   formulário envia vazio quando o combo não é escolhido (erro de banco; anterior a este plano).

**Files:**
- Create: `app/control/instantanea/InstantaneaModalidadeList.php`
- Create: `app/control/instantanea/InstantaneaModalidadeForm.php`
- Create: `app/migrations/2026-12-03_instantanea_programas.sql` (`system_program` e
  `system_group_program`)
- Modify: `menu.xml` (JB → Instantânea)
- Modify: `app/control/modalidade/ModalidadeForm.php` (recusar jogo instantâneo no `onSave`)
- Modify: `app/control/resultado/ResultadoList.php`
- Modify: `app/control/extracao/ExtracaoList.php`
- Modify: combos de tipo de jogo dos relatórios (`GeralFinanceiroList`, `PremiacaoList`,
  `ConsultaVendasList`, `BilheteList`, `GeralCaixaJbList` e `VendasJbRestService`: conferir quais
  filtram por `filtro_banca`)
- Test: `tests/integration/instantanea-modalidade-form.test.php` (novo),
  `tests/integration/modalidade-form.test.php`, `tests/integration/resultado-list.test.php`,
  `tests/integration/extracao-list.test.php` (seguir o padrão de cada arquivo)

**Interfaces:**
- Consumes: `Modalidade::INSTANTANEOS`, `cad_modalidade.qtd_premios` (Task 1),
  `JogoInstantaneo::FILTRO_BANCA` (Task 2).
- Produces: menu **JB → Instantânea** abrindo `InstantaneaModalidadeList`.

- [x] **Step 1: Testes (falham primeiro):**
  - `instantanea-modalidade-form`:
    - o combo de jogo só oferece 22, 38, 39 e 40 ainda sem modalidade;
    - salvar sem `limite_min_sorteio_diario` ou sem `limite_min_sorteio_colocacao_diario` lança
      "Informe o máximo de prêmios diários e o máximo de prêmio por poule.";
    - `qtd_premios` fora de 1 a 10 lança "Quantidade de prêmios deve ser de 1 a 10.";
    - multiplicador vazio ou 0 lança "Informe o multiplicador.";
    - com tudo preenchido, salva e grava multiplicador, `qtd_premios`, `limite_palpite`,
      `limite_descarga` e os dois limites da trava;
    - a lista só traz modalidades de jogo instantâneo.
  - `modalidade-form`: o combo de jogo do cadastro normal não oferece 22, 38, 39 nem 40, a
    `ModalidadeList` não lista modalidade instantânea, e o `onSave` com `jogo_id` 22 forjado lança
    "Modalidade instantânea é cadastrada em JB > Instantânea.".
  - `resultado-list`: a criteria da lista não traz sorteio da extração instantânea.
  - `extracao-list`: a lista não traz a extração instantânea (ela é criada e mantida pelo banco).
- [x] **Step 2: Rodar e ver falhar.** O cadastro normal já esconde os instantâneos depois da
  Task 1 (filtra `filtro_banca = 1`); o teste prova isso e o `onSave` forjado é o que falha.
- [x] **Step 3: `InstantaneaModalidadeList`.** Copiar a estrutura de `LotinhaModalidadeList` com
  criteria `jogo_id IN (SELECT jogo_id FROM int_jogo WHERE filtro_banca = 5)`. Colunas: jogo,
  apresentação, multiplicador, quantidade de prêmios, limite de palpite, limite de descarga,
  máximo de prêmios diários, máximo por poule, ativo. Título "Modalidades instantâneas".
- [x] **Step 4: `InstantaneaModalidadeForm`.** Copiar a estrutura de `LotinhaModalidadeForm`.
  Campos e rótulos:
  - `jogo_id` (`TDBCombo` de `IntJogo` com `filtro_banca = 5`, `ativo = 'S'` e sem modalidade;
    no `onEdit`, somar o jogo atual ao combo, como faz o `ModalidadeForm`);
  - `apresentacao`, `ordem`, `ativo`;
  - `multiplicador` ("Multiplicador", obrigatório, > 0: é o prêmio por real apostado);
  - `qtd_premios` ("Quantidade de prêmios", `TSpinner` de 1 a 10, padrão 5);
  - `limite_palpite` ("Limite de palpite") e `limite_descarga` ("Limite de descarga");
  - `limite_min_sorteio_diario` ("Máximo de prêmios diários") e
    `limite_min_sorteio_colocacao_diario` ("Máximo de prêmio por poule"), obrigatórios e > 0,
    com a dica "Acima disso o sorteio instantâneo é refeito até sair sem prêmio."

  O `onSave` valida, abre `TTransaction::open('permission')`, grava com `Modalidade` e volta para
  a lista. A primeira modalidade salva cria a extração instantânea pela trigger
  (`func_trg_cad_modalidade_mist`); a tela não mexe em `cad_extracao`.
- [x] **Step 5: `ModalidadeForm`.** No `onSave`, se o `jogo_id` estiver em
  `Modalidade::INSTANTANEOS`, lançar "Modalidade instantânea é cadastrada em JB > Instantânea.".
  O combo e a `ModalidadeList` não mudam (o `filtro_banca = 1` já basta).
- [x] **Step 6: Menu e permissão.** Em `menu.xml`, dentro de JB, depois de Modalidade:

```xml
            <menuitem label="Instantânea">
                <icon>fas:bolt fa-fw</icon>
                <action>InstantaneaModalidadeList</action>
            </menuitem>
```

  Migration `2026-12-03_instantanea_programas.sql` (idempotente, só no banco `applications`, que
  é o da conexão `permission`): inserir `InstantaneaModalidadeList` e `InstantaneaModalidadeForm`
  em `system_program` e ligar aos mesmos grupos de `LotinhaModalidadeList` em
  `system_group_program`. Seguir o modelo de `docs/exec-plans/completed/2026-11-29-perfis-master-admin-gerente.md`
  e registrar em `schema-banco.md`.
- [x] **Step 7: `ResultadoList`.** Linha 52: `WHERE filtro_banca = 1 AND extracao_instantanea = 'N'`.
  No combo (linha 71): `AND filtro_banca = 1` passa a ser
  `AND filtro_banca = 1 AND extracao_id NOT IN (SELECT extracao_id FROM cad_extracao WHERE extracao_instantanea = 'S')`.
- [x] **Step 8: `ExtracaoList`.** Linha 48: somar `new TFilter('extracao_instantanea', '=', 'N')`.
- [x] **Step 9: Relatórios.** Onde houver combo de tipo de jogo que filtra por
  `int_jogo.filtro_banca`, somar a opção `5 => 'Mod. Instantânea'`. Onde algum relatório fixar
  `filtro_banca = 1` para dizer "Jogo do Bicho", decidir caso a caso se os instantâneos entram
  e anotar no Log de progresso. `PremiacaoList` monta a colocação de Quininha/Seninha por
  `jogo_id`: conferir que os instantâneos mostram a colocação como o JB.
- [x] **Step 10: Rodar:** PASS.
- [x] **Step 11: Commit** `feat(instantaneos): menu JB > Instantânea, cadastro normal sem instantâneos e relatórios com o tipo 5`.

### Task 6: Docs, smoke e fechamento

**Files:**
- Modify: `docs/product-specs/dominio.md` (seção "Jogos instantâneos": os quatro jogos, tipo
  "Mod. Instantânea" (`filtro_banca` 5), sorteio no ato, quantidade de prêmios por modalidade,
  apuração como M/C/D/G, trava por jogo, limites, cancelamento proibido, bilhete separado,
  cadastro em JB → Instantânea)
- Modify: `docs/references/comparativo-allsystem-zooloo.md` (MINST: paridade feita; CINST,
  DINST e GINST: além do allsystem, vindos das pules)
- Modify: `docs/exec-plans/tech-debt.md`
- Modify: `docs/exec-plans/README.md`

> **Feito em 2026-12-05.** Smoke no `applications` sem `curl`: os serviços REST foram chamados
> direto no container com o usuário do vendedor de dev (sem senha à mão). Extração
> instantânea criada pelo toggle do `ExtracaoForm` (decisão 4), não pela modalidade. Plano do
> app: `../app-zooloo/docs/exec-plans/active/2026-12-05-jogos-instantaneos.md`.

- [x] `tech-debt.md`, itens novos:
  - Bilhete instantâneo cancelado pelo painel mantém o prêmio já apurado (igual ao legado).
  - Lock global serializa todas as vendas instantâneas da banca. Revisar se o volume crescer.
  - `cfg_area_extracao` não se aplica aos instantâneos: vendem em toda área (igual ao legado).
  - Janela de venda dos instantâneos por área (o app-base tinha
    `strHoraCobrancaInicialJI/FinalJI`; o allsystem não tem).
  - Pule reduzida (`bitPuleReduzidaJI` no app-base): decisão do app, sem campo no backend.
  - Liga/desliga é um só para os quatro jogos (`ativo_instantaneo`); para desligar um jogo só,
    usar `int_jogo.ativo` ou a modalidade.
  - Relatórios filtrados por tipo mostram os instantâneos no tipo 5, não no Jogo do Bicho
    (desvio do legado, decisão 16).
- [x] Smoke em `applications`: no painel, conferir que JB → Modalidade não oferece os jogos
  instantâneos. Em JB → Instantânea, cadastrar uma modalidade de cada jogo com multiplicador,
  quantidade de prêmios, limite de palpite, limite de descarga e os dois limites da trava, e
  conferir que nasce uma única extração instantânea, com `premiacao_maxima` 10. Ligar
  `ativo_instantaneo` e conferir que `jogos` no `rest.php` traz "Mod. Instantânea" e que
  `listar(filtro_banca 1)` não traz os instantâneos. Vender por `curl` no `rest.php`, com o token
  de um vendedor de teste, as quatro apostas das pules (Milhar `2545, 6545`; Centena
  `667, 498, 846`; Dezena `85, 94` do 1º ao 5º; Grupo `15`) e conferir `numeros_sorteados` e
  `premio_total` no retorno.
- [x] `composer check` verde no container `applications_www`.
- [x] Plano para `completed/`, `README.md` atualizado e plano do app criado em
  `../app-zooloo/docs/exec-plans/active/` apontando para o contrato.
- [x] Commit `docs(instantaneos): domínio, paridade e dívidas dos jogos instantâneos`.

## Log de progresso

- 2026-12-03: legado levantado (triggers da `mudanca_05`, dump `jb2`, telas Angular). Plano
  escrito. App legado (`app-base`, APK descompilado) levantado: confirma bilhete separado e
  sem escolha de sorteio; trouxe o formato do resultado no pule, o "não reenviar" e a janela de
  venda (fica como dívida).
- 2026-12-03: escopo ampliado para Centena, Dezena e Grupo instantâneos, a partir das quatro
  pules em PDF nesta pasta. Elas mostram 5 prêmios (o legado sorteava 10), resultado sempre em
  milhares e palpites de 3, 2 e 2 dígitos. Conferido no banco `teste`: só cinco funções citam
  `MINST`, `func_trg_mov_jb_sorteio_previsao` cai no ramo genérico e `int_grupo.grupo` é
  `char(2)`. Aguardando confirmação das decisões 1–15 (atenção às novas: 5 prêmios, soma diária
  por jogo, uma extração para os quatro e ids 38–40).
- 2026-12-03: os jogos instantâneos viram o tipo de jogo "Mod. Instantânea"
  (`int_jogo.filtro_banca` 5, extração continua em 1). Saem do cadastro normal de modalidades
  e do Jogo do Bicho no app; o painel ganha JB → Instantânea (multiplicador, quantidade de
  prêmios, limite de palpite, limite de descarga e trava da banca) e a modalidade ganha
  `qtd_premios` (substitui os 5 prêmios fixos). Conferido: `limite_descarga` não tem trigger no
  banco e `limite_palpite` já é conferido no `registrar`. Aguardando confirmação das decisões
  1–17.
- 2026-12-05: decisões respondidas pelo usuário (seção "Respostas do usuário"). Mudanças: um
  sorteio por item como no legado; extração instantânea por toggle no `ExtracaoForm` (uma só);
  coluna `qtd_max_palpites`; Gerente não cancela bilhete instantâneo; sorteio instantâneo aparece
  nos resultados (painel só leitura). Plano dos perfis concluído e commitado na `main` antes da
  branch `feat/jogos-instantaneos`.
- 2026-12-05: **Task 1 concluída.** Migration `2026-12-05_jogos_instantaneos.sql` aplicada em
  `applications` e `teste` (duas vezes no `teste`); `tests/integration/jogos-instantaneos-banco.test.php`
  com 16 testes; `Modalidade` com as constantes e os atributos novos; `schema-banco.md`.
  `composer check` verde (225 testes de integração).
- 2026-12-05: **Task 2 concluída.** `JogoInstantaneo` (formato, repetição, quantidade máxima,
  colocação, extração) e `tests/jogo-instantaneo.test.php` (7 testes). `composer check` verde.
- 2026-12-05: **Task 3 concluída.** Venda pelo `registrar` sem `sorteio_id`, carrinho próprio,
  `detalhe` com `numeros_sorteados` e `premio_total`, `cancelar` bloqueado, contrato e aviso ao
  app. 13 testes em `bilhete-instantaneo.test.php`. `composer check` verde (238 de integração).
- 2026-12-05: **Task 4 concluída.** `listar` com `filtro_banca` 5 (com `qtd_premios` e
  `qtd_max_palpites`), instantâneos fora do JB, `jogos` com "Mod. Instantânea" por último e
  `recentes` com o sorteio instantâneo marcado (`instantanea`). Contrato e aviso ao app.
  `composer check` verde (241 de integração).
- 2026-12-05: **Task 5 concluída.** JB → Instantânea (`InstantaneaModalidadeList`/`Form`),
  migration `2026-12-05_instantanea_programas.sql`, toggle de extração instantânea no
  `ExtracaoForm`, resultado instantâneo só leitura, `ModalidadeForm` recusa jogo instantâneo e
  `GeralFinanceiroList` com o tipo 5. `composer check` verde (256 de integração).
- 2026-12-05: **Task 6 concluída.** `dominio.md` (seção Jogos instantâneos), comparativo
  (MINST paridade; CINST, DINST e GINST além do legado), dívidas novas em `tech-debt.md`, plano
  do app criado. Smoke em `applications`: JB → Modalidade sem instantâneos; quatro modalidades
  cadastradas em JB → Instantânea; extração instantânea única (segunda recusada) com
  `premiacao_maxima` 10; `jogos` traz "Mod. Instantânea"; `listar(1)` sem instantâneos; venda
  das quatro apostas das pules com 5 milhares sorteadas cada e `premio_total` 0 (nenhum
  acerto, conferido à mão). `composer check` verde (256 de integração). Plano concluído.
- 2026-12-05 (antes do PR): code review em `1da82e4..3407108`. Correções
  no plano `2026-12-05-instantaneos-correcoes-review.md` (`int_grupo` sem o final 00, `0000` no
  sorteio, `sorteios_ids` text, cobertura total, chave obrigatória, resultado em toda área).
