# Planos de execução

Todo trabalho com mais de um passo tem um plano versionado aqui. O agente lê o plano antes
de codar e registra o progresso nele.

```
active/      em andamento (AAAA-MM-DD-assunto.md)
completed/   concluídos — histórico
tech-debt.md dívida técnica e TODOs conhecidos
```

## Formato mínimo de um plano

```markdown
---
created: AAAA-MM-DD
status: em-andamento | concluido
branch: nome-da-branch
---
# Título
## Objetivo
## Critérios de aceite
- [ ] ...
- [ ] composer check verde
## Passos
## Log de progresso
```

Feature que envolve o app: o plano nasce **aqui** (contrato primeiro) e o plano do app em
`../app-zooloo/docs/exec-plans/active/` aponta para ele.

## Ativos

Nenhum no momento.

Backlog de paridade: `docs/references/comparativo-allsystem-zooloo.md` §8.

## Concluídos recentes

- [2026-12-05-descarrego-paridade-legado](completed/2026-12-05-descarrego-paridade-legado.md) —
  Descarrego igual ao legado: botões só com sorteio aberto, Processar em todas as áreas, total
  geral, "Erro ao processar!" sem linhas, PDF, contagem até a hora limite, log e usuário logado
- [2026-12-05-instantaneos-correcoes-review](completed/2026-12-05-instantaneos-correcoes-review.md) —
  correções do code review dos jogos instantâneos: `int_grupo` com o final 00, milhar `0000` no
  sorteio, `sorteios_ids` text, chave obrigatória e resultado em toda área

- [2026-12-03-milhar-instantanea](completed/2026-12-03-milhar-instantanea.md) — jogos
  instantâneos (Milhar, Centena, Dezena e Grupo): sorteio no ato da venda, trava da banca, venda
  pelo app e cadastro em JB → Instantânea

- [2026-11-29-perfis-master-admin-gerente](completed/2026-11-29-perfis-master-admin-gerente.md) — perfis
  Master, Administrador e Gerente no painel, com escopo por área (`EscopoAcesso`) e REST com allowlist
- [2026-12-04-dinheiro](completed/2026-12-04-dinheiro.md) — dinheiro sem float no PHP (ADR-001):
  classe `Dinheiro` e guarda `tests/dinheiro-sem-float.test.php`
- [2026-12-04-pagamento-premio](completed/2026-12-04-pagamento-premio.md) — pagamento de bilhete
  premiado pelo app (`PremioRestService`) e painel, com prazo e idempotência
- [2026-12-03-resultados](completed/2026-12-03-resultados.md) — resultados por dia e por jogo
  para o app (`ResultadoRestService::recentes`)
- [2026-12-02-atualizacao-app](completed/2026-12-02-atualizacao-app.md) — versão mínima e
  atualização do app por APK (aplicar a migration antes de publicar o código)
- [2026-12-01-jogos-dezenas](completed/2026-12-01-jogos-dezenas.md) — Quininha, Seninha e Lotinha
  (cartela por modalidade, venda validada, sorteios por jogo, jogos da Home)
