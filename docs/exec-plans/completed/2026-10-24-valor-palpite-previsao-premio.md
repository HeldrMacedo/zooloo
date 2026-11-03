# Valor do palpite, prêmio previsto e detalhe da Consulta de Vendas

Data: 2026-10-24

## Problema

1. **Consulta de Vendas — detalhe errado.** `vw_vendajb` tem uma linha por item
   (`mov_jb_sorteio`), então o NSU se repete. `ConsultaVendasList::onView` buscava
   `WHERE nsu = :nsu LIMIT 1` e sempre abria o primeiro item do bilhete (ex.: NSU 3 mostrava
   sempre o palpite 1762). O legado abre a linha clicada.
2. **Prêmio previsto (e prêmio pago) inflado.** As triggers `func_trg_mov_jb_sorteio_previsao` e
   `func_trg_mv_jb_sorteio_atualiza_palpites` calculam `multiplicador × valor_palpites`, e no
   legado `valor_palpites` é o valor de **uma aposta numa colocação**. O
   `BilheteRestService::registrar` gravava o valor digitado no app, sem dividir pelas colocações
   nem pelas apostas geradas (invertidas, MC, MCD, CD). Ex.: Milhar 1º ao 5º, 2 palpites,
   R$ 2,00 → legado previa R$ 800, zooloo previa (e pagaria) R$ 4.000.
3. **Rateado × por cada.** O app oferece as duas opções, mas não as enviava; o backend sempre
   cobrava como rateado, divergindo do total mostrado no app em "por cada".
4. A trigger de previsão do banco `applications` não tratava a Lotinha (jogo 37) como
   bilhetinho (`multiplicador_colocacao_01`), diferente do legado.

## Regra (conferida contra o banco `jb`)

Ver [dominio.md § Valor do palpite](../../product-specs/dominio.md).

## Passos

- [x] Detalhe da Consulta de Vendas por `jb_sorteio_id` + teste.
- [x] `ApostaValorCalculator` (cálculo puro) + testes.
- [x] `BilheteRestService::registrar` usa a calculadora e aceita `rateado` (padrão `true`).
- [x] Migration `app/migrations/2026-10-24_previsao_lotinha.sql` (jogo 37 na trigger de previsão).
- [x] App: envia `rateado` e imprime `total_sorteio` na pule.
- [x] Docs: api-contract, dominio (regra), schema-banco, tech-debt; no app: backend-zooloo, regras-jogo.
- [x] `composer check` verde.

## Log de progresso

- 2026-10-24: tudo implementado. Calculadora validada contra o banco `jb`; trigger conferida com
  insert em transação revertida (Milhar 1º–5º, 2 palpites, R$ 2,00: previsão R$ 800).
  Migration aplicada em `applications` e `teste`. Bilhetes antigos não foram recalculados
  (ver tech-debt).
