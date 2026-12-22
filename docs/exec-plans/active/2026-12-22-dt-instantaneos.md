---
created: 2026-12-22
updated: 2026-12-22
status: aguardando-decisao
branch: codex/dt-instantaneos
tags: [divida-tecnica, decisao]
---

# Regras de instantâneos e cancelamento

## Objetivo

Obter posição da banca por item. Tratar janela e pule junto ao app dt-produto-venda. Preservar comportamento vigente até aprovação.

**Arquivos e pontos de intervenção** — app/control/relatorio/, app/migrations/, app/service/rest/BilheteRestService.php.

## Passos e critérios de aceite

### 1. B14

- [ ] Comparar previsão por colocação e sorteado_valor total em func_sorteio_milhar_instanaea. Registrar qual grandeza limita a pule e como interage com a soma diária.
- [ ] **Aceite** — Simular acerto em uma e cinco colocações, abaixo e acima do teto e com saldo diário insuficiente.

### 2. B15 · B16

- [ ] Definir efeito do cancelamento sobre prêmio apurado, prêmio pago e caixa. Se aprovado, acrescentar ação a ConsultaVendasList com autorização no servidor e auditoria.
- [ ] **Aceite** — Para instantâneo testar Master e Administrador, negar Gerente inclusive em chamada direta. Cobrir repetição, dia fechado e prêmio pago.

### 3. B18 · B20 · B22

- [ ] Decidir janela local, abrangência de cfg_area_extracao e desligamento por jogo. Mapear efeito em oferta, registro e resultado antes de criar configuração.
- [ ] **Aceite** — Testar limites exatos de hora, duas áreas, quatro jogos e modalidade inativa sob chave global ligada e desligada.

### 4. B21 · B23

- [ ] Confirmar se a pule reduzida é opção local e se relatórios mantêm tipo 5. Documentar a escolha e impactos no app.
- [ ] **Aceite** — Comparar comprovante completo e reduzido com o mesmo bilhete e reconciliar total do relatório por tipo.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
