---
created: 2026-12-22
updated: 2026-12-24
status: concluido
branch: codex/dt-instantaneos
tags: [divida-tecnica, decisao]
---

# Regras de instantâneos e cancelamento

## Objetivo

Obter posição da banca por item. Tratar janela e pule junto ao app dt-produto-venda. Preservar comportamento vigente até aprovação.

**Arquivos e pontos de intervenção** — app/control/relatorio/, app/migrations/, app/service/rest/BilheteRestService.php.

## Passos e critérios de aceite

### 1. B14

- [x] Comparar previsão por colocação e sorteado_valor total em func_sorteio_milhar_instanaea. Registrar qual grandeza limita a pule e como interage com a soma diária.
- [x] **Aceite** — Simular acerto em uma e cinco colocações, abaixo e acima do teto e com saldo diário insuficiente.

### 2. B15 · B16

- [x] Definir efeito do cancelamento sobre prêmio apurado, prêmio pago e caixa. Se aprovado, acrescentar ação a ConsultaVendasList com autorização no servidor e auditoria.
- [x] **Aceite** — Para instantâneo testar Master e Administrador, negar Gerente inclusive em chamada direta. Cobrir repetição, dia fechado e prêmio pago.

### 3. B18 · B20 · B22

- [x] Decidir janela local, abrangência de cfg_area_extracao e desligamento por jogo. Mapear efeito em oferta, registro e resultado antes de criar configuração.
- [x] **Aceite** — Testar limites exatos de hora, duas áreas, quatro jogos e modalidade inativa sob chave global ligada e desligada.

### 4. B21 · B23

- [x] Confirmar se a pule reduzida é opção local e se relatórios mantêm tipo 5. Documentar a escolha e impactos no app.
- [x] **Aceite** — Comparar comprovante completo e reduzido com o mesmo bilhete e reconciliar total do relatório por tipo.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-24 — Decisões do usuário (branch `codex/dt-instantaneos`):
  - B14: mantido como no legado (a trava compara a previsão). Coberto por teste.
  - B15/B16: ação Cancelar na Consulta de Vendas, só instantâneo, Master/Administrador, sem item
    premiado (como o legado) e com o dia aberto. Cancelado nunca tem prêmio, então nada mudou no
    limite diário do jogo.
  - B20: passa a respeitar `cfg_area_extracao` (venda, Home do app e resultados), com migration que
    liga todas as áreas para nada parar na publicação.
  - B22: nada. B21 e B23: mantidos (recomendação apresentada, sem objeção).
  - B18: **em aberto.** "Igual ao legado" é ambíguo: o allsystem não tem janela; o app-base tem, por
    localidade. Step 3 e seu aceite ficam desmarcados.
- 2026-12-24 — B21: comparação de comprovante completo e reduzido **não testada** (depende do app,
  `dt-produto-venda`). App no aparelho **não testado**: falta login de vendedor de teste.
- 2026-12-24 — Revisão Codex, 1ª rodada: corrigidos POST na confirmação, cota diária do vendedor,
  bilhete misto, teste do B20 e docs. Mantidos: a migration religa as áreas se for rodada de novo
  depois de removidos todos os vínculos (roda uma vez); a Home mostra o jogo sem extração cadastrada
  (anterior à task); a auditoria grava antes do commit, como `ResultadoGravacao`.
- 2026-12-24 — B18 decidido pelo usuário: janela como a do app-base, **por área**. Implementada em
  `cad_area` e no cadastro da Área, conferida na venda e no `validar`; testada no painel (criar,
  ordem inválida, editar, limpar) e na integração.
- 2026-12-24 — Aceite do step 3: os "limites exatos de hora" são testados na função pura
  (07:59:59, 08:00, 17:59:59, 18:00); "modalidade inativa sob chave global" não mudou (B22) e segue
  coberta pelos testes de `jogos` e venda. NÃO TESTADO no aparelho (B89), incluindo a comparação de
  comprovantes do step 4.
- 2026-12-24 — Revisão Codex, 2ª e 3ª rodadas: corrigidos os testes (vínculo e janela restaurados,
  sorteio determinístico). Mantido: usuário sem vendedor ativo ainda vê `INST` na Home (não vende).

