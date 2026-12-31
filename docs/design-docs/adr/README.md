# Decisões de arquitetura (ADRs)

Uma decisão por arquivo: `ADR-NNN-assunto.md`, com as seções Contexto, Decisão, Consequências
e Alternativas consideradas (mesmo formato de `../app-zooloo/templates/nova-decisao-arquitetural.md`).
ADR aceita não é editada — se a decisão mudar, crie outra e marque a antiga como substituída.

- [ADR-001](ADR-001-dinheiro-numeric-no-banco-dinheiro-no-php.md) — dinheiro fica `numeric` no
  banco e passa pela classe `Dinheiro` no PHP.
- [ADR-002](ADR-002-ttl-access-token-24h.md) — access token do app vale 24 horas.
- [ADR-003](ADR-003-pix-bilhete-so-depois-de-pago.md) — no Pix, o bilhete só nasce depois do pagamento.
- [ADR-004](ADR-004-push-do-site.md) — aviso do site por Web Push, com `minishlink/web-push`.
- [ADR-005](ADR-005-carteira-do-site.md) — carteira do site: centavos inteiros, lançamentos só de inserção, saque e estorno à mão.
- [ADR-006](ADR-006-aposta-do-site-nas-tabelas-da-banca.md) — aposta do site é bilhete do vendedor SITE, nas tabelas da banca, com segurança por linha.
