# Nota de qualidade por área

A (sólido, testado, documentado) a D (frágil, sem teste ou sem versionamento).
Última revisão: 2026-12-21. Detalhe de paridade: `docs/references/comparativo-allsystem-zooloo.md`.

| Área | Nota | Por quê | Próximo passo |
|---|---|---|---|
| Auth REST / JWT | A- | Rotação, replay detection, rate limit, testes | Alinhar TTL; segredos em env |
| REST de aposta (Bilhete/Sorteio/Modalidade) | B+ | Contrato e validação; `SorteioRestService` e `SorteioDisponibilidade` com integração no banco `teste` e gate de 90% | Concorrência do `registrar` em processos separados (CR-01, 2026-12-21: IDs entre vendedores, número diário, chave igual, fechamento, migration das sequências); descarte × venda nas duas ordens e repetição fiel (CR-07/09/10, 2026-12-21); faltam venda × resultado e venda × edição de cartela (tech-debt) |
| Cadastros | B- | Esqueleto completo; vários "parcial" na paridade | Fechar gaps do comparativo §1 |
| Resultado / premiação | C+ | Geração de sorteios versionada (migration 2026-11-15) e testada; apuração ainda em triggers não versionadas | Versionar schema completo; integração da apuração |
| Descarrego | B | Paridade com o legado (2026-12-05); 36 testes de integração no banco `teste` | Validar contagem/PDF no navegador |
| Bilhetinho | D | Stack não implementado | Exec-plan próprio |
| Relatórios | B- | Telas existem; totais e pagamentos (sem data, de terceiro, cancelado) conferidos entre painel, caixa e coleta (CR-12, 2026-12-21) | Reconciliar `GeralCaixaJbList` (data da venda) com o financeiro |
| Infra / CI | D | Sem CI, sem lint, segredos no código | Ver tech-debt "Crítico" |
| Base de conhecimento | B | Reorganizada em 2026-10-05; `docs:check` | Agente de doc-gardening |
