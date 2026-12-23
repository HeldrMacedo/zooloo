# ADR-002: access token do app vale 24 horas

- **Status:** aceita
- **Data:** 2026-12-23
- **Responsável:** dono do produto (decisão na execução do plano)
- **Plano:** [2026-12-22-dt-seguranca](../../exec-plans/completed/2026-12-22-dt-seguranca.md)

## Contexto

O desenho original falava em 15 minutos; o código sempre usou `ACCESS_TTL_SECONDS = 86400`. O app abre
sem rede enquanto o access token está dentro do `exp`, e há POS que ficam sem rede por horas.

## Decisão

Manter 86400 s para o access e 30 dias, com rotação, para o refresh. O cliente lê o `exp` do token e
não fixa duração.

## Consequências

- POS sem rede abre por até um dia depois da última renovação.
- Um access roubado serve por até 24 h, mas `rest.php` consulta `mob_auth_token` a cada chamada:
  `logoutAll`, troca de senha e logout (para os tokens enviados) valem na hora. Exceção conhecida: se a
  consulta à tabela falhar, o token ainda é aceito pela assinatura (B75 no `tech-debt.md`).
- Bloquear o terminal barra a venda na hora e a renovação na próxima tentativa. O access já emitido
  ainda consulta dados até expirar; para cortar tudo, revogar as sessões do usuário.

## Alternativas consideradas

- **8 h:** cobre um turno, mas POS sem rede por mais tempo deixaria de abrir.
- **15 min:** menor exposição, inviável para POS sem rede.
