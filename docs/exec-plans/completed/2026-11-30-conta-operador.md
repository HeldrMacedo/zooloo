---
created: 2026-11-30
status: concluido
branch: feat/conta-operador
---

# Conta do operador: troca de senha pelo app

Par do plano do app: `../app-zooloo/docs/exec-plans/completed/2026-11-26-conta-operador.md`.

## Decisões (2026-11-30, com o dono do produto)

- **Regra da senha:** simples. Mínimo 4 caracteres, máximo 72 (limite do bcrypt), diferente da
  atual. **Não** aplica `validate_strong_pass` (que vale só para o painel).
- **Sessões:** a troca revoga todos os tokens do usuário (`mob_auth_token`, motivo
  `password_change`) e devolve um par novo para o aparelho atual, que segue logado; os outros
  aparelhos caem no próximo request.
- **Só pelo app:** o endpoint exige token com binding de terminal (login mobile). Não há
  recuperação de senha sem login — fica com o admin no painel.
- **Circulares:** descartadas por ora. Nem o `jb` nem o allsystem têm tabela de circular; o app
  legado só listava `{titulo, mensagem}` de outro backend. Registrado em `tech-debt.md`.

## Contrato

`ApplicationAuthenticationRestService::trocarSenha` (Bearer). Params planos:
`senha_atual`, `nova_senha`. Resposta: `{ success, message, token, expires_at, refresh_token,
refresh_expires_at }`. Erros de validação: 422 (`BusinessException`). Muitas tentativas com senha
atual errada: 429 (bucket próprio no `AuthRateLimiter`, não bloqueia o login).

## Passos

1. [x] `validateToken` passa `terminal_id`/`serial` no `_auth` (para preservar o binding).
2. [x] `trocarSenha` + testes unitários em `tests/auth-rest-service.test.php`.
2b. [x] `VendedorRestService::me` com `BusinessException` (tela Meu perfil do app) +
   `tests/integration/vendedor-me.test.php`.
3. [x] Docs: `api-contract.md`, `../app-zooloo/docs/references/backend-zooloo.md`,
   `../app-zooloo/docs/design-docs/autenticacao.md`, `tech-debt.md` (circulares).
4. [x] `composer check`: lint, unitários e docs verdes; integração com as 8 falhas pré-existentes (iguais no `main`).

## Log

- 2026-11-30: plano criado; decisões acima. Endpoint, testes e docs feitos. Smoke no banco
  `teste` (senha errada recusada, troca grava hash, token novo válido com terminal). Suíte de
  integração tem 8 falhas **anteriores** a esta branch (caixa/coleta/fechamento) quando rodada
  depois das 21h de Brasília: banco em UTC, ver item `CURRENT_DATE` no `tech-debt.md`.
- 2026-11-30: troca de senha validada no aparelho. Confirmado em worktree do `main` que as 8 falhas
  de integração já existiam. Plano concluído.
