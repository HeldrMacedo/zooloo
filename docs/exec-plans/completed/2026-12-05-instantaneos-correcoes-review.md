---
created: 2026-12-05
status: concluido
branch: feat/jogos-instantaneos
---

# Jogos instantâneos: correções do code review

## Objetivo

Corrigir os achados do code review do plano
[2026-12-03-milhar-instantanea](2026-12-03-milhar-instantanea.md) (range
`1da82e4..3407108`) e liberar a milhar `0000` no sorteio instantâneo (muda a resposta 11 do
usuário: decisão do usuário em 2026-12-05).

## Critérios de aceite

- [x] `int_grupo` igual ao legado (`final_grupo_id` 0 a 99, 0 = grupo 25): a milhar terminada em
      `00` é apurada como grupo 25 e não desloca as colocações seguintes. Teste determinístico.
- [x] Sorteio instantâneo de `0000` a `9999`; a venda aceita a milhar `0000`.
- [x] `mov_jb.sorteios_ids` aceita bilhete instantâneo com muitos itens (coluna `text`).
- [x] Item que cobre todos os resultados do jogo (10000 milhares, 1000 centenas, 100 dezenas, 25
      grupos) é recusado no PHP: sempre ganharia e prenderia o lock esgotando as tentativas.
- [x] `ResultadoRestService::recentes` mostra os sorteios instantâneos sem exigir
      `cfg_area_extracao` (a venda não exige).
- [x] Extração instantânea com `ativo = 'N'` não vende.
- [x] Bilhete instantâneo exige `chave_idempotencia` (sem ela um reenvio sortearia de novo).
- [x] Migration falha com mensagem clara se já houver mais de uma extração instantânea; runbook
      com o `SELECT` de pré-checagem e a ordem de publicação (app antes da modalidade).
- [x] Docs corrigidos: contrato ("5 milhares", 0000, chave, área), domínio (previsão), rótulo
      "por aposta" no form, comentário do form, frontmatter do plano concluído.
- [x] `composer check` verde.

## Passos

1. Migration `2026-12-05_instantaneos_correcoes.sql`: `int_grupo` 0 (grupo 25) e sem o 100;
   `func_sorteio_milhar_instanaea` com `floor(random() * 10000)`; `sorteios_ids` para `text`;
   pré-checagem da extração duplicada na migration original.
2. `JogoInstantaneo`: libera `0000`, recusa cobertura total, `extracaoId` confere `ativo`.
3. `BilheteRestService::registrar`: chave obrigatória no bilhete instantâneo.
4. `ResultadoSorteio::listar`: extração instantânea sem o join de área.
5. Testes e docs.

## Log de progresso

- 2026-12-05: plano criado a partir do code review.
- 2026-12-05: migrations aplicadas em `applications` e `teste` (nova `2026-12-05_int_grupo_final_00.sql`;
  `2026-12-05_jogos_instantaneos.sql` com `0000`, `sorteios_ids text` e pré-checagem da extração
  duplicada). PHP: `JogoInstantaneo` (0000, cobertura total, extração ativa), chave obrigatória no
  `registrar`, `ResultadoSorteio::listar` sem área para a instantânea. Testes novos: final 00 sem
  deslocar colocação (determinístico), 0000, 25 itens em `sorteios_ids`, sem chave, extração
  inativa, cobertura total; o teste da trava sem saída passou a usar 99 dezenas do 1º ao 5º.
  APK antigo: resolvido por ordem de publicação no runbook (`schema-banco.md`), sem código.
  PDFs das pules movidos para `completed/` junto do plano. `composer check` verde (203 unitários,
  263 de integração).
