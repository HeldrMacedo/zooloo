# Domínio do negócio

Sistema de banca de Jogo do Bicho e derivados.

| Termo | Significado |
|---|---|
| **Área** | Zona geográfica/franquia da banca |
| **Extração** | Sorteio agendado (dias da semana e hora limite para apostas) |
| **Modalidade** | Tipo de aposta (Milhar, Centena, Dezena, Grupo, Duque, Terno...) |
| **Vendedor** | Ponto de venda de bilhetes, vinculado a uma Área |
| **Coletor / Gerente** | Supervisor de vendedores, vinculado a uma Área |
| **Terminal** | Dispositivo de venda (serial pré-cadastrado em `cad_terminal`) |
| **Bilhete / JB** | Registro de aposta (`mov_jb` = jogo do bicho, `mov_bilhetinho` = bilhetinho) |
| **Palpite** | Número apostado em um bilhete |
| **Sorteio** | Ocorrência de uma extração numa data (`mov_sorteio`). Cada extração mantém 7 sorteios abertos, nos dias da semana dela |
| **Resultado** | Números sorteados (`mov_sorteio.numeros_sorteados`) |
| **Cotação** | Multiplicador do prêmio por área/modalidade (`cfg_area_cotacao`) |
| **Comissão** | Percentual do vendedor sobre as vendas |
| **Descarga** | Limite de apostas por número para controle de risco (`cfg_extracao_descarga`) |

## Tipos de jogo (`int_jogo`)

Semeados na tabela `int_jogo` (exemplos):

- `BIL` — Bilhetinho
- `MBP` — Milhar Brinde Progressiva
- `QUI` — Quininha
- `SEN` — Seninha
- `LOT` — Lotinha
- `DD3Li` — Duque de Dezena 3 na Linha
- `TD3Li` — Terno de Dezena 3 na Linha

Formato de `palpites` por modalidade (visão do app): `../app-zooloo/docs/product-specs/regras-jogo.md`.

## Valor do palpite (`mov_jb_sorteio.valor_palpites`)

`valor_palpites` é o valor de **uma aposta numa colocação**. As triggers
`func_trg_mov_jb_sorteio_previsao` (previsão) e `func_trg_mv_jb_sorteio_atualiza_palpites`
(prêmio por colocação em `mov_jb_sort_palpite`) calculam `multiplicador × valor_palpites`, então
gravar o valor digitado sem dividir infla previsão **e** pagamento.

Quem calcula: `ApostaValorCalculator` (`app/service/jb/`), chamado por
`BilheteRestService::registrar`. Regra conferida contra o banco legado `jb` (~97% das linhas
batem; o resto são registros antigos com arredondamento diferente).

Entrada do app por item: `valor_palpite` (valor digitado por palpite) e `rateado`.

| Jogo | `total_sorteio` | `valor_palpites` |
|---|---|---|
| Número único (M, C, D, G, MI, CI, MC, MCI, MCD, CD, MB...) | `valor × palpites` (rateado) ou `valor × colocações × palpites` (por cada) | `total ÷ (apostas × colocações)` |
| Duque/Terno/Passe (`int_jogo.qtd_colocacao_premio > 1`) | `valor × palpites` | `total ÷ palpites` (colocações não dividem; o rateio é feito na apuração por `qtd_colocacao_premio`) |
| BIL, QUI, SEN, LOT | `valor × palpites` | `valor` |

- **colocações** = `colocao_final − colocao_inicial + 1`.
- **apostas** = linhas que a trigger gera em `mov_jb_sort_palpite`: 1 por palpite; MC e CD = 2;
  MCD = 3; MI/CI = permutações distintas de 4/3 dígitos; MCI = permutações de 4 + de 3.
- Exemplo: Milhar 1º ao 5º, 2 palpites, R$ 1,00 rateado: total R$ 2,00, `valor_palpites` 0,20,
  previsão `4000 × 0,20` = R$ 800 por colocação. Por cada: total R$ 10,00, `valor_palpites` 1,00.

## Venda antecipada

O vendedor pode apostar em sorteios de hoje ou de datas futuras (escolhe a data num calendário
no app). Um bilhete pode ter sorteios de várias datas: cada sorteio é validado e gravado com a
própria data. Cada extração ativa e não instantânea mantém **7 sorteios
abertos**, só nos dias da semana configurados (ex.: só sábado → 7 sábados seguidos), todos com a
hora limite cadastrada na extração. Ao lançar o resultado de um, nasce outro no próximo dia válido.

Um sorteio é **vendável** enquanto `data_sorteio + hora_limite` estiver no futuro (horário de
Brasília) e a extração estiver ativa e ligada à área do vendedor. A mesma regra vale para listar
e para registrar a venda (`SorteioDisponibilidade`). No painel, mover um sorteio para uma data em
que a extração já tem outro aberto é bloqueado. Detalhes técnicos:
[schema-banco.md](../references/schema-banco.md),
[api-contract.md](../references/api-contract.md).
