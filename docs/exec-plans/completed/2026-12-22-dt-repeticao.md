---
created: 2026-12-22
updated: 2026-12-25
status: concluido
branch: codex/dt-repeticao
tags: [divida-tecnica, p1]
---

# Preservar a intenção da aposta repetida

## Objetivo

Definir com app dt-repeticao o formato bruto antes da migration. Só ativar a resposta nova após o app estimar Por Cada corretamente.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/migrations/, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B25

- [x] Mapear entrada antes da divisão por extrações. Propor campos opcionais para rateado, valor_digitado, agrupamento e rateio entre extrações. Persistir dados originais separadamente do valor oficial e manter nulos históricos.
- [x] **Aceite** — Em registrar → repetir testar Por Cada e Por Todos, várias colocações, extrações, centavos, cartela e bilhete legado. Preservar o total sob as mesmas regras, avisar perdas históricas e revalidar limites atuais.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-24 — O rateio entre extrações passou a ser dividido no servidor (`ratear_sorteios`, plano `dt-produto-venda`). `repetir` junta as
  partes que diferem em um centavo, com aviso. Continua pendente guardar valor digitado, modo e agrupamento.
- 2026-12-25 — Decisões do responsável pelo produto (Helder), antes da migration:
  1. Quatro colunas anuláveis em `mov_jb_sorteio` (`rateado`, `valor_digitado numeric(20,10)`, `rateio_grupo`,
     `rateio_extracoes`), sem preencher o histórico.
  2. O pedido do `registrar` não muda: o servidor já recebe os dados e deriva o grupo do rateio.
  3. A resposta nova só sai quando o app pede `formato: 2` em `repetir`; sem o campo, nada muda.
  4. Bilhete dividido entre extrações volta com o valor digitado e a chave "Ratear" ligada, com aviso.
  5. Carrinho que já tem itens, ou bilhete com itens divididos e não divididos: volta o valor de uma extração,
     com aviso, sem mexer na chave nem nos itens que já estavam no carrinho.
  6. Bilhete sem os dados novos mantém a conversão atual, com aviso fixo (só no `formato: 2`).
- 2026-12-25 — Backend: migration aplicada em `applications` e `teste`, `registrar` grava a aposta original e
  `repetir` responde o formato 2. Testes do formato 2 falharam antes e passaram depois.
- 2026-12-25 — Divergências do plano: executado na `main`, sem criar a branch do cabeçalho. `repetir` ganhou também
  `avisos_sem_divisao` (limite de hoje quando a divisão não cabe no carrinho), pedido pela revisão. A chave
  "Ratear" do app passou a acompanhar o carrinho entre as telas.
- 2026-12-25 — Ensaio no aparelho (SM-A715F, app 1.0.0) com operador, área e extrações de teste no banco de dev,
  apagados depois. Vendidos de novo pelo app e conferidos no banco, linha a linha com o original: Por Cada
  R$ 2,00 do 1º ao 5º, dois palpites, duas extrações (R$ 40,00) e R$ 10,00 divididos em três (3,34 + 3,33 + 3,33).
  Só até o carrinho: bilhete antigo, bilhete misto e carrinho já ocupado, com os avisos. Cartela e limite
  alterado têm só teste automático. O painel não mudou e não foi aberto.
- 2026-12-25 — Lint, análise estática, cobertura (232 + 564 testes) e docs verdes. Codex, 3 rodadas: 4 achados
  corrigidos (grupos iguais em extrações diferentes fundidos; aviso falso pela ordem das extrações; limite do valor
  por extração sem aviso; bilhete misto com modalidade inativa). Descartado: arredondar a estimativa com fração de
  centavo (a tela de prêmios faz a mesma conta e o total oficial é o do servidor). Mantido: com o carrinho ocupado,
  um valor digitado até alguns centavos acima do limite dividido pode mostrar um aviso de limite a mais.
