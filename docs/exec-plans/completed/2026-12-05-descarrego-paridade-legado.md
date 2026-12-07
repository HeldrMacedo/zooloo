---
created: 2026-12-05
status: concluido
branch: main (sem branch; commit só quando o usuário pedir)
---

# Descarrego: paridade com o legado allsystem

## Objetivo

Alinhar `app/control/descarrego/DescarregoList.php` às regras da tela `descarrego-jb` do legado
(`DescarregojbService`, `DescarregojbResource`, `descarrego-jb.component.ts`). A análise
comparativa encontrou divergências; cada uma ganha teste em `tests/integration/descarrego.test.php`
antes da correção.

## Divergências e decisão

1. **Sorteio fechado** — legado esconde Processar / Processar Todas / PDF quando
   `mov_sorteio.situacao <> 'A'`. Novo: esconder os botões e negar no servidor
   ("Sorteio encerrado: o descarrego não pode mais ser processado.").
2. **Total do rodapé** — legado soma todas as linhas; novo somava só a página. Novo: total geral
   da consulta inteira, independente da paginação.
3. **Área no processamento** — legado processa todas as áreas (`area` fixo em `null` no
   service). Novo: Processar / Processar agrupado / Processar Todas ignoram o filtro de área. O
   filtro de área continua valendo para a consulta.
4. **Nenhuma linha afetada** — legado responde erro ("Erro ao processar!"). Novo: mesma mensagem.
5. **Faltando no novo**:
   - PDF (nome da banca, "Descarrego: <extração>", #/Jogo/Valor, TOTAL), só nos pendentes com
     sorteio aberto;
   - contagem regressiva "Xh Ym Zs para encerrar" até a `hora_limite` da extração, só quando a
     data consultada é hoje;
   - log da ação (legado `register_log`: acao `Descarrego`, historico `Processar` /
     `Processado Agrupado` / `Processar Todas` / `Processar Todas Agrupado`, usuário, IP). Novo
     grava em `system_change_log` (conexão `log`), visível no log de alterações do painel;
   - trava do processamento agrupado: mais de 10 linhas para um palpite lança
     "Erro na consulta de descarrego, resultado = N".
6. **Combo de extração** — legado lista só extrações ativas (`findAllExtracaoJb`). Novo: ativas
   e do JB (`filtro_banca = 1`).
7. **Usuário gravado no histórico** — legado grava id e nome do usuário logado. Novo lia chaves de
   sessão inexistentes (`name`, `userlogin`) e caía em "Admin"; passa a usar `username`.
8. **Gerente** — a tela é somente leitura para o gerente; os botões de ação (Processar,
   Processar Todas, PDF) somem em vez de serem negados só no clique.

Sem mudança: área obrigatória (legado exige área para quem não vê "TODAS"; no novo só o gerente
restrito tem escopo, e ele já precisa escolher uma das suas áreas).

## Passos

- [x] Testes que falham para cada divergência (RED).
- [x] Correções em `DescarregoList` (GREEN): 36 testes em `tests/integration/descarrego.test.php`.
- [x] Extra: Buscar recarrega a tela (colunas e botões saem do construtor, que via o filtro antigo).
- [x] Docs: `comparativo-allsystem-zooloo.md`, `QUALITY_SCORE.md`, `tech-debt.md` (processamento
      que marca canceladas, herdado do legado, ficou como TODO de produto).
- [x] `composer check`: lint, unitários (203) e docs verdes; integração 291/299 — as 8 falhas são
      de rest caixa/coleta/fechamento e já existiam antes deste trabalho.
- [ ] Conferir no navegador a contagem regressiva e o download do PDF.
