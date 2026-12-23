---
created: 2026-12-22
updated: 2026-12-23
status: concluido
branch: codex/dt-seguranca
tags: [divida-tecnica, p0]
---

# Configuração de produção e acesso ao REST

## Objetivo

Coordenar TTL com o app em dt-sessao. Planejar rotação com o responsável pelo ambiente antes da publicação.

**Arquivos e pontos de intervenção** — app/config/application.php, app/service/auth/ApplicationAuthenticationRestService.php, app/service/rest/RestEndpoints.php, rest.php.

## Passos e critérios de aceite

### 1. B02

- [x] Inventariar leitores de chaves e seed, migrar para variáveis obrigatórias, fornecer exemplo sem valores e planejar rotação com reautenticação e recuperação.
- [x] **Aceite** — Inicialização de produção recusa segredo ausente. Validar credencial nova e rejeição da anterior em homologação sem registrar valores.
  Testado localmente em modo produção; homologação real NÃO TESTADA (sem ambiente), ver B72.

### 2. B03 · B61

- [x] Separar configurações por ambiente, desligar debug, listar origens permitidas e revisar vínculo terminal/serial no login e refresh e auditoria de refresh/logoutAll.
- [x] **Aceite** — Testar origem permitida e desconhecida, exceção sem detalhes internos, renovação com o mesmo terminal e revogação auditada sem tokens.

### 3. B04

- [x] Confirmar com produto se há cadastro anônimo legítimo. Se dispensado, desabilitar registro e bloquear a ação direta de SystemRegistrationForm.
- [x] **Aceite** — Visitante não cria conta pela tela nem pela ação. Administrador autorizado mantém cadastro.

### 4. B05

- [x] Manter VendasJbRestService fora de RestEndpoints. Se houver consumidor aprovado, aplicar escopo derivado de _auth aos três métodos antes de habilitar.
- [x] **Aceite** — Cobrir 404 atual. Antes de eventual liberação testar dois vendedores, áreas diferentes e filtros vendedor, area e combo conflitantes.

### 5. B12

- [x] Inventariar usos dos dois serviços SystemUser e scripts de rest/ do template. Remover apenas os sem consumidores, preservando o roteador rest.php.
- [x] **Aceite** — Comparar allowlist antes e depois e exercitar login, refresh e me.

### 6. B44

- [x] Decidir em ADR entre manter 86400 s e reduzir o TTL, considerando POS sem rede. Alinhar constante, docblock, documentação e skill do app.
- [x] **Aceite** — Verificar exp menos emissão em login e refresh e navegação em ambos os lados da expiração.
  `exp - iat` e os dois lados testados no backend e nos testes do app; navegação no aparelho NÃO TESTADA (B76).

## Decisões (dono do produto, 2026-12-23)

- **B04:** não há cadastro anônimo legítimo. Registro desligado; o administrador cadastra em `UsuarioForm`.
- **B44:** access token fica em 24 h ([ADR-002](../../design-docs/adr/ADR-002-ttl-access-token-24h.md)).
- **B61:** a renovação recusa terminal bloqueado, excluído, com serial trocado ou de outro vendedor.
- **B02/B03:** sem `APP_ENV` vale produção; segredos em `.env` fora do git.
- **B05:** sem consumidor. `VendasJbRestService` continua fora de `RestEndpoints` (404).

## Desvios

- `.htaccess` na raiz (404 para arquivos ocultos): o `.env` ficaria público, e `.git` já estava (200).
- `rest/request.php` ficou: `test-login-api.php` e `test-vendasjb-api.php` (B50) o usam.
- As duas telas de `phpinfo` deixaram de mostrar o ambiente, que agora tem segredos.
- Auditoria em `error_log`, sem tabela nova; motivo e hora da revogação já ficam em `mob_auth_token`.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-23 — Passos 1 a 6 implementados com teste antes. Servidor embutido em modo produção cobre CORS,
  erro sem detalhe, segredo ausente, rotação de seed e `REST_KEY`, 404 e cadastro anônimo
  (`tests/integration/seguranca-rest.test.php`).
- 2026-12-23 — Apache local: login, refresh, recusa com terminal bloqueado, reativação, `me` (422 esperado: usuário sem vendedor), `logoutAll`,
  seed e chave antigos em 401, `/.env` e `/.git` em 404. Painel: visitante cai no login sem "Criar conta";
  administrador cadastrou usuário. Registros de teste removidos.
- 2026-12-23 — Revisão Codex, rodada 1: corrigidos `phpinfo`, erro de banco no refresh e login e IP da auditoria;
  achados anteriores ao plano em B74 e B75.
- 2026-12-23 — Revisão Codex, rodada 2: código aprovado; dois ajustes de documentação (recriar também o `php`,
  ressalva da revogação no ADR-002) feitos.
- 2026-12-23 — `composer check` verde (227 unitários, 463 de integração, docs sem erro). Sem mudança de schema. Pendências
  em B72 a B76. Plano concluído.
