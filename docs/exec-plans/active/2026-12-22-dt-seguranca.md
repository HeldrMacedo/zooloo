---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-seguranca
tags: [divida-tecnica, p0]
---

# Configuração de produção e acesso ao REST

## Objetivo

Coordenar TTL com o app em dt-sessao. Planejar rotação com o responsável pelo ambiente antes da publicação.

**Arquivos e pontos de intervenção** — app/config/application.php, app/service/auth/ApplicationAuthenticationRestService.php, app/service/rest/RestEndpoints.php, rest.php.

## Passos e critérios de aceite

### 1. B02

- [ ] Inventariar leitores de chaves e seed, migrar para variáveis obrigatórias, fornecer exemplo sem valores e planejar rotação com reautenticação e recuperação.
- [ ] **Aceite** — Inicialização de produção recusa segredo ausente. Validar credencial nova e rejeição da anterior em homologação sem registrar valores.

### 2. B03 · B61

- [ ] Separar configurações por ambiente, desligar debug, listar origens permitidas e revisar vínculo terminal/serial no login e refresh e auditoria de refresh/logoutAll.
- [ ] **Aceite** — Testar origem permitida e desconhecida, exceção sem detalhes internos, renovação com o mesmo terminal e revogação auditada sem tokens.

### 3. B04

- [ ] Confirmar com produto se há cadastro anônimo legítimo. Se dispensado, desabilitar registro e bloquear a ação direta de SystemRegistrationForm.
- [ ] **Aceite** — Visitante não cria conta pela tela nem pela ação. Administrador autorizado mantém cadastro.

### 4. B05

- [ ] Manter VendasJbRestService fora de RestEndpoints. Se houver consumidor aprovado, aplicar escopo derivado de _auth aos três métodos antes de habilitar.
- [ ] **Aceite** — Cobrir 404 atual. Antes de eventual liberação testar dois vendedores, áreas diferentes e filtros vendedor, area e combo conflitantes.

### 5. B12

- [ ] Inventariar usos dos dois serviços SystemUser e scripts de rest/ do template. Remover apenas os sem consumidores, preservando o roteador rest.php.
- [ ] **Aceite** — Comparar allowlist antes e depois e exercitar login, refresh e me.

### 6. B44

- [ ] Decidir em ADR entre manter 86400 s e reduzir o TTL, considerando POS sem rede. Alinhar constante, docblock, documentação e skill do app.
- [ ] **Aceite** — Verificar exp menos emissão em login e refresh e navegação em ambos os lados da expiração.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
