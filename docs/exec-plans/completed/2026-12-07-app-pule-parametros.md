---
created: 2026-12-07
status: concluido
branch: feat/app-pule-parametros
---

# Auditoria app-base: textos do pule vindos de `cfg_parametros`

## Objetivo

ALTA 5 da
auditoria de paridade app-zooloo × app-base
(`../app-zooloo/docs/references/auditoria-paridade-app-base-2026-12-07.md`).
O app imprime fixos o nome da banca ("ZOOLOO - COMPROVANTE"), o prazo de reclamação
("Reclamações: 6 dia(s)") e a milhar brinde ("a partir de 5,00 ... no valor de 300,00")
(`../app-zooloo/utils/comprovante.ts:139,182-187`, `components/PuleTermica.tsx:244-249`). O backend
já tem esses parâmetros e usa `dias_prazo_premio` no pagamento (`PagamentoPremio::prazoDias`). Se a
banca mudar algum deles, o pule passa a contradizer o pagamento.

Plano do app que consome este: `../app-zooloo/docs/exec-plans/active/2026-12-07-pule-parametrizado-colunas.md`.

## Decisões

1. **Os textos vão no `detalhe` do bilhete** (`BilheteRestService::detalhe`, `:514-600`), num bloco
   `pule`. O `registrar` e o `porChave` já respondem com o `detalhe`, e a reimpressão é o próprio `detalhe` com `reimprimir=1`, então a venda,
   a venda pendente e a 2ª via recebem os mesmos textos sem chamada extra, e o pule reimpresso
   mostra o parâmetro vigente.
2. **Formato:**

   ```json
   "pule": {
     "nome_banca": "Zooloo",
     "dias_reclamacao": 6,
     "milhar_brinde": { "valor_minimo": "5.00", "valor_premio": "300.00" },
     "mensagens": ["...", "..."]
   }
   ```

   - `dias_reclamacao` = `PagamentoPremio::prazoDias` (mesma fonte do pagamento).
   - `milhar_brinde` é `null` quando `ativo_milharpremiada <> 'S'` ou quando falta valor.
     Rótulos do legado: `valor_milhar_brinde` = "Milhar Brinde a partir de:" e
     `valor_milharpremiada` = "Valor Milhar Premiada:" (`paramentros-update.component.html:174,258`).
   - Valores em string decimal (ADR-001 do backend: sem float).
   - `mensagens` = `mensagem_01..05` não vazias, na ordem.
   - O bilhete instantâneo recebe `milhar_brinde: null`: o app-base nunca dava brinde no JI
     (`../app-zooloo/docs/exec-plans/tech-debt.md`, seção "Jogos instantâneos").
3. **Mensagens no rodapé:** confirmar com o negócio se `mensagem_01..05` saíam no pule do legado
   (no app-base, o rodapé vinha da `ConfiguracaoLocalidade`). Se não saíam, o campo não entra no
   contrato. Registrar a decisão no log antes da tarefa 1.

## Critérios de aceite

- [x] `detalhe` (e com ele `registrar`, `porChave` e a reimpressão) devolve `pule` conforme a decisão 2.
- [x] Teste de integração cobre milhar brinde desligada, valores nulos e o instantâneo.
- [x] `api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` atualizados.
- [x] `composer check` verde.

## Tarefas

### 1. Bloco `pule`

**Arquivos:** criar `app/service/jb/PuleParametros.php` com
`public static function montar(PDO $conn, bool $instantaneo): array`; chamar no `detalhe`;
testes em `tests/integration/bilhete-pule-parametros.test.php`.

- [x] Integração:
  - com `nome_banca = 'Banca X'`, `dias_prazo_premio = 3`, `ativo_milharpremiada = 'S'`,
    `valor_milhar_brinde = 5` e `valor_milharpremiada = 300`, o `detalhe` traz exatamente o JSON
    da decisão 2;
  - com `ativo_milharpremiada = 'N'`, ou com um dos valores nulos, traz `milhar_brinde: null`;
  - bilhete instantâneo traz `milhar_brinde: null`;
  - `registrar` traz o mesmo bloco.
- [x] Implementar (uma consulta em `cfg_parametros ORDER BY parametros_id LIMIT 1`, como
      `prazoDias`; valores com `Dinheiro::de(...)->paraBanco()`).
- [x] Conferir no `ParametrosForm` que os três campos estão editáveis e salvam (há teste em
      `tests/integration/parametros-form.test.php`).

### 2. Docs

- [x] `api-contract.md` (`detalhe`, `registrar`, reimpressão) e `../app-zooloo/docs/references/backend-zooloo.md`.
- [x] `composer check`; mover para `completed/`.

## Log de progresso

- 2026-12-07: plano criado a partir da auditoria app-zooloo × app-base.
- 2026-12-14: decisão 3 — `mensagens` fora do contrato. No allsystem, `mensagem_01..05` só
  aparecem na entidade e na tela de parâmetros, sem consumidor; no app-base o rodapé do pule vinha da
  `ConfiguracaoLocalidade` (`vchMensagem`, `strMensagemImpressaoPule`). Se o negócio quiser, entra
  depois como campo novo no bloco.
- 2026-12-14: `milhar_brinde` também é `null` com `valor_milharpremiada` zero (a tela de sistema
  grava `0,00` por padrão; imprimir "no valor de 0,00" não faz sentido).
- 2026-12-14: `PuleParametros::montar` no `detalhe`; teste de integração; docs do contrato nos dois
  repos. `ParametrosForm`/`ParametrosSistemaForm` já editam e salvam os campos (teste existente).
- 2026-12-14: revisão Codex (gpt-6.3-astra, medium): um P3, leitura dupla de `cfg_parametros`
  (prazo e demais campos podiam vir de versões diferentes). Corrigido: uma consulta só.
  `composer check` verde (lint, 211 unitários, 351 integração, cobertura ≥ 90%).
