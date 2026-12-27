---
created: 2026-12-22
updated: 2026-12-27
status: concluido
branch: main
tags: [divida-tecnica, p3]
---

# Limpeza do template e fontes de instruções

## Objetivo

Preservar configurações locais e arquivos do operador. Separar mudanças de template das de ferramenta.

**Arquivos e pontos de intervenção** — app/config/, app/database/, scripts/, .gitignore, .agents/skills/, .claude/skills/.

## Passos e critérios de aceite

### 1. B49 · B50 · B51

- [x] Mapear referências a unit_a, unit_b, sample, unit_database e bancos .db. Retirar apenas sobras comprovadas, migrar scripts manuais de login e vendas a testes sem credenciais e deixar de versionar .idea.
- [x] **Aceite** — Conferir checkout limpo, inicialização e testes sem bancos do template nem dependência de IDE.

### 2. B45

- [x] Comparar reversa-* e adianti-expert entre ferramentas. Escolher fonte canônica e manter instrução de descoberta ou sincronização verificável.
- [x] **Aceite** — Abrir por ambos os agentes e conferir mesma revisão e presença de adianti-expert.

## Decisões (2026-12-27, Claude Code, na execução do plano)

- **B45:** a fonte é `.agents/skills/`; `.claude/skills/` é cópia, conferida por `tests/repositorio.test.php`. Cópia e não link
  simbólico porque o repo também é usado no Windows, onde o Git pode gravar o link como arquivo de texto. `executar-task` fica só
  no Claude Code (é o comando que chama o Codex).
- **B49:** removidos `unit_a`, `unit_b`, `sample` e `unit_database` de `app/config/` e os cinco `.db` de `app/database/`.
  Nenhuma conexão usava os três bancos do framework (`communication`, `log`, `permission` são PostgreSQL).
- **B50:** o ciclo de login virou teste HTTP em `tests/integration/seguranca-rest.test.php`, com usuário e senha gerados na
  hora. As vendas já tinham teste: os três métodos de `VendasJbRestService` respondem 404 pelo REST. Sem uso, `rest/request.php` saiu.
- **B51:** `.idea/` fora do git e no `.gitignore`; os arquivos locais ficaram.

## Desvios

- `PalpiteCotadoList::onTurnOnOff` abria `unit_a`: ativar/desativar dava "no such table". Passou para `permission`, com teste.
- `system_unit.connection_name` segue `unit_a`/`unit_b` no banco e nos SQL do template. Só é lido com `multi_database` ligado
  (está `0`), e mudar dado do banco não estava no plano.
- Revisão do Codex: ação do palpite cotado por GET sem CSRF não foi tratada aqui; é o B93, que vale para o painel todo.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-27 — Executado. Testes novos falharam antes (config `sample.php`, skill ausente, "no such table") e passam depois. No
  painel, com registros de teste já apagados: login, ativar/desativar palpite cotado e a tela de bancos só com PostgreSQL. Checkout
  limpo sem `.idea` e sem `.db`: painel e REST respondem e os testes passam. Sem mudança de schema nem de contrato REST.
