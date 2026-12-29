# Nota de qualidade por área

A (sólido, testado, documentado) a D (frágil, sem teste ou sem versionamento).
Última revisão: 2026-12-29. Detalhe de paridade: `docs/references/comparativo-allsystem-zooloo.md`.

| Área | Nota | Por quê | Próximo passo |
|---|---|---|---|
| Auth REST / JWT | A- | Rotação, replay detection, rate limit, terminal conferido na renovação, segredos por ambiente, testes; falha técnica não vaza (B24, 2026-12-23) | Falha técnica no refresh encerra a sessão do app (B86); rotacionar segredos no ambiente publicado |
| REST de aposta (Bilhete/Sorteio/Modalidade) | B+ | Contrato e validação; mínimos, rateio entre extrações e milhar brinde no servidor (2026-12-24); `repetir` devolve a aposta como digitada (2026-12-25); `SorteioRestService` e `SorteioDisponibilidade` com integração no banco `teste` e gate de 90% | Concorrência do `registrar` em processos separados (CR-01, 2026-12-21: IDs entre vendedores, número diário, chave igual, fechamento, migration das sequências); descarte × venda nas duas ordens e repetição fiel (CR-07/09/10, 2026-12-21); venda × resultado, × cadastro do vendedor e × edição da extração (B70/B71, 2026-12-23); × troca de vendedor do usuário (B27, 2026-12-23); × edição de cartela nas duas ordens (B29/B30, 2026-12-24); limite diário do instantâneo com dois vendedores (B19, 2026-12-26) |
| Pix na venda (InfinitePay) | B- | Emissão só depois do `payment_check`, estorno, caixa e coleta com integração e gate de 90% (2026-12-26); InfinitePay simulada | Venda real de R$ 1,00 com estorno (B96) |
| Avisos ao vendedor | A- | Regra, REST e tela com integração e gate de 90%; trava entre leitura e edição testada; conferido no painel e em aparelho (B54, 2026-12-27) | Conferir um aviso real no app contra o alwaysdata |
| Cadastros | B- | Esqueleto completo; vários "parcial" na paridade; cálculo da extração e versão do app validados no servidor (B17, B60, 2026-12-24) | Fechar gaps do comparativo §1; permissões de reimpressão (B92) |
| Resultado / premiação | B- | Geração de sorteios testada; schema e triggers versionados em `docs/generated/schema.sql` e conferidos por teste (B01, 2026-12-23); reapuração com troca de ganhador testada nas quatro bancas (B58, 2026-12-23) | Integração da apuração por modalidade do JB |
| Descarrego | B | Paridade com o legado (2026-12-05); processar ignora canceladas e colocações não jogadas (2026-12-23); testes de integração no banco `teste` | Validar contagem/PDF no navegador |
| Bilhetinho | D | Stack não implementado | Exec-plan próprio |
| Relatórios | B- | Telas existem; totais e pagamentos (sem data, de terceiro, cancelado) conferidos entre painel, caixa e coleta (CR-12, 2026-12-21), com `GeralCaixaJbList` incluído e uma só regra de pagador (B34/B41, 2026-12-26); valores por `Dinheiro` (B35, 2026-12-23); consulta de Coleta com os mesmos valores do app (B65, 2026-12-26) | — |
| Visual do painel | A- | Tokens únicos em claro e escuro com teste do tema; 69 itens do menu conferidos em 1440 e 390 px; publicado no alwaysdata (2026-12-29) | Ver Administrador e Gerente no servidor (B107) |
| Infra / CI | B- | Workflow de PR com Postgres, PHPStan, integração e gate de cobertura por arquivo (2026-12-23), conferido em checkout limpo; segredos fora do código | Primeira execução no GitHub (B80); cobrir as telas de B78 |
| Base de conhecimento | B | Reorganizada em 2026-10-05; `docs:check`; skills iguais entre Claude Code e Codex, conferidas por teste (B45, 2026-12-27) | Agente de doc-gardening |
