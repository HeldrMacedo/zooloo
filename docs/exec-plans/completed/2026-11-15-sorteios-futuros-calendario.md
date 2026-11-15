---
created: 2026-11-15
status: concluido
branch: feat/sorteios-futuros-calendario
---
# Sorteios futuros + calendário no app — Plano de implementação

> **Para agentes:** SUB-SKILL OBRIGATÓRIA: superpowers:subagent-driven-development (recomendado)
> ou superpowers:executing-plans, tarefa por tarefa. Passos usam checkbox (`- [ ]`).

**Objetivo:** vendedor escolhe no app uma data (hoje ou futura) num calendário e vende para as
extrações abertas daquela data; o banco mantém 7 sorteios abertos por extração.

**Arquitetura:** uma função PL/pgSQL `func_mantem_sorteios_abertos` completa 7 sorteios abertos
nos dias da semana da extração, chamada pelas triggers de `cad_extracao` e `mov_sorteio`. A regra
"sorteio vendável" (aberto, extração ativa na área, `data_sorteio + hora_limite` > agora em
America/Sao_Paulo) mora num lugar só, `SorteioDisponibilidade`, usado por `abertos`, pelo novo
`datas` e por `validarSorteioAberto`. O app consome `datas` para alimentar um calendário
`react-native-calendars`.

**Stack:** PHP 8.2 / Adianti 8.1 / PostgreSQL 15 · Expo SDK 54 / RN 0.81 / Jest (`jest-expo`).

**Spec:** [docs/design-docs/2026-11-15-sorteios-futuros-calendario.md](../../design-docs/2026-11-15-sorteios-futuros-calendario.md)

**Repos:** backend `/home/helder/Desenvolvimento/zooloo` (tarefas 1–5), app
`/home/helder/Desenvolvimento/app-zooloo` (tarefas 6–10). Commits separados por repo.

## Pré-requisito de ambiente

O shell do agente não acessa o Docker (`permission denied ... docker.sock`). Antes da tarefa 1, o
usuário precisa: (a) colocar o usuário no grupo `docker` e reabrir a sessão, **ou** (b) rodar ele
mesmo os comandos `docker ...` com `! <comando>`. O Postgres é acessível do host:
`PGPASSWORD=postgres psql -h localhost -U postgres -d <banco>` (use `rtk proxy psql ...` para a
saída não ser comprimida).

## Restrições globais

- Fuso de "hoje"/"agora": sempre `America/Sao_Paulo` (no SQL: `NOW() AT TIME ZONE 'America/Sao_Paulo'`).
- Quantidade de sorteios abertos por extração: **7**, constante no topo da função PL/pgSQL.
- Hora limite de todo sorteio = `cad_extracao.hora_limite`.
- Extração instantânea (`extracao_instantanea = 'S'`) nunca ganha sorteios gerados.
- Nunca apagar sorteio com aposta (`mov_jb_sorteio` ou `mov_bilhetinho_sorteio`).
- Uma data por bilhete no app.
- Cobertura ≥ 90% (linhas, funções, statements; branches ≥ 90% no app) nos arquivos de lógica
  criados/alterados pela feature: backend `app/service/jb/SorteioDisponibilidade.php`,
  `app/service/rest/SorteioRestService.php`; app `app/aposta/preview.tsx`,
  `components/aposta/SeletorDataSorteio.tsx`, `utils/datasSorteio.ts`, `utils/comprovante.ts`,
  `services/apostaService.ts`.
- Mensagens ao usuário em português, exatamente como escritas neste plano.
- Testes do backend nunca tocam o banco `applications`; integração usa o banco `teste`.

## Foco de revisão (falhas que mais podem morder)

1. Relógio/fuso do celular diferente do servidor: app pede data que o servidor já considera
   passada → `abertos` recusa com "Data do sorteio não pode ser anterior a hoje" (tarefa 3) e o app
   ignora datas < hoje recebidas (tarefa 6).
2. Hora limite passa entre listar e confirmar → `validarSorteioAberto` recusa o sorteio de hoje
   vencido (tarefa 3, teste `estaVendavel falso para hoje após hora limite`).
3. Mudança de dias da semana numa extração com apostas futuras → sorteios com aposta ficam
   (tarefa 2, teste `mudar dias preserva sorteio com aposta`).
4. Sorteio encerrado fora de ordem (o 3º antes do 1º) → continua 7 abertos, sem data duplicada
   (tarefa 2, teste `encerrar fora de ordem não duplica`).
5. Dois sorteios abertos da mesma extração no mesmo dia → painel bloqueia e o índice único
   barra inserção direta (tarefas 2 e 4).

---

### Task 1: Infra de testes de integração e cobertura (backend)

**Arquivos:**
- Criar: `tests/integration/run.php`, `tests/integration/fixtures.php`,
  `tests/integration/smoke.test.php`, `scripts/coverage.php`, `tests/coverage-targets.php`
- Modificar: `Dockerfile`, `composer.json` (scripts), `ARCHITECTURE.md` (seção de testes),
  `.gitignore` se `tmp/` não estiver ignorado

**Interfaces:**
- Produz: `fx_pdo(): PDO` (conexão autocommit ao banco `teste`, lida de `app/config/teste.php`);
  `fx_vendedor(PDO $pdo): array` com chaves `usuario_id`, `area_id`, `vendedor_id` (primeiro
  `cad_vendedor` ativo; lança `RuntimeException('banco teste sem cad_vendedor ativo')` se não
  houver); `fx_criar_extracao(PDO $pdo, array $campos): int` (insere em `cad_extracao` com
  defaults `filtro_banca=1`, `descricao='TESTE-INT-'.uniqid()`, todos os dias `'N'`,
  `premiacao_maxima=1`, `ultimo_sorteio_numero=0`, `ativo='S'`, `extracao_instantanea='N'`,
  `hora_limite='23:59:59'`, `dia_sorteio_inicial` = hoje; `$campos` sobrescreve; devolve
  `extracao_id`); `fx_vincular_area(PDO $pdo, int $extracaoId, int $areaId): void`;
  `fx_limpar_extracao(PDO $pdo, int $extracaoId): void` (apaga `mov_jb` ligados aos sorteios da
  extração, `mov_sorteio`, `cfg_area_extracao` e por fim `cad_extracao`);
  `fx_abertos(PDO $pdo, int $extracaoId): array` (linhas `sorteio_id, data_sorteio, sorteio_numero,
  hora_sorteio` com `situacao='A'`, ordenadas por data).
- Produz: `composer test:integration` e `composer coverage`.

- [ ] **Passo 1:** No `Dockerfile`, após o `pecl install mongodb`, instalar e habilitar pcov:
  `pecl install pcov && docker-php-ext-enable pcov` e um ini com `pcov.enabled=1` e
  `pcov.directory=/var/www/html/app`. Usuário reconstrói: `docker compose build www && docker compose up -d www`.
- [ ] **Passo 2:** `tests/integration/run.php`: requer `tests/bootstrap.php`, depois `init.php`
  (Adianti real, banco `teste` via `DATABASE_NAME`), depois `fixtures.php` e cada
  `tests/integration/*.test.php` em ordem; `exit(runTests())`. Não definir mocks Adianti aqui.
- [ ] **Passo 3:** `smoke.test.php` com `test('integração: conecta no banco teste', ...)` que
  afirma `current_database()` = `'teste'` via `fx_pdo()` e que `fx_vendedor()` devolve `area_id > 0`.
- [ ] **Passo 4:** `scripts/coverage.php`: falha com "pcov não instalado" se `extension_loaded('pcov')`
  for falso; roda `tests/run.php` e `tests/integration/run.php` em subprocessos, cada um com
  `\pcov\start()`/`\pcov\collect(\pcov\inclusive, $alvos)` gravando `tmp/coverage-<suite>.json`
  (use um wrapper `tests/coverage-wrap.php <runner>` que registra `register_shutdown_function`
  para coletar); une as duas coletas (linha coberta se algum hit > 0; executável se aparece em
  qualquer coleta); imprime `% linhas` por arquivo de `tests/coverage-targets.php`; sai ≠ 0 se
  algum runner falhou ou algum alvo < 90.
- [ ] **Passo 5:** `tests/coverage-targets.php` devolve
  `['app/service/jb/SorteioDisponibilidade.php', 'app/service/rest/SorteioRestService.php']`
  (o primeiro ainda não existe: o script deve tratar arquivo inexistente como 0% e falhar).
- [ ] **Passo 6:** `composer.json`: `"test:integration": "php tests/integration/run.php"`,
  `"coverage": "php scripts/coverage.php"`, e `check` = `@lint`, `@coverage`, `@docs:check`
  (coverage já roda as duas suítes).
- [ ] **Passo 7:** Rodar `docker exec -i applications_www sh -lc "cd /var/www/html && composer test:integration"`.
  Esperado: `[PASS] integração: conecta no banco teste`.
- [ ] **Passo 8:** Atualizar a seção de testes do `ARCHITECTURE.md` (duas suítes, banco `teste`,
  pcov, gate de 90% nos alvos). Commit: `test: suíte de integração e gate de cobertura com pcov`.

### Task 2: Manter 7 sorteios abertos por extração (banco)

**Arquivos:**
- Criar: `app/migrations/2026-11-15_sorteios_abertos.sql`, `tests/integration/sorteios-abertos.test.php`
- Modificar: `docs/references/schema-banco.md`

**Interfaces:**
- Consome: fixtures da tarefa 1.
- Produz: `func_mantem_sorteios_abertos(p_extracao_id integer) RETURNS integer` (quantidade
  criada); índice `uq_mov_sorteio_aberto_extracao_data` em `mov_sorteio (extracao_id, data_sorteio) WHERE situacao = 'A'`.

- [ ] **Passo 1: Testes que falham** em `sorteios-abertos.test.php` (cada teste cria sua extração
  com `fx_criar_extracao` e limpa em `finally` com `fx_limpar_extracao`):
  - `criar extração só sábado gera 7 sábados seguidos`: 7 abertos, todos com
    `EXTRACT(DOW)=6`, diferença de exatamente 7 dias entre consecutivos, primeiro ≥ hoje.
  - `criar extração seg–sex gera 7 dias úteis sem pular`: 7 abertos, nenhum sáb/dom, nenhum dia
    útil faltando entre o primeiro e o último, datas distintas e crescentes.
  - `números dos sorteios seguem a ordem das datas`: `sorteio_numero` estritamente crescente
    junto com a data e `cad_extracao.ultimo_sorteio_numero` = maior número.
  - `hora_sorteio igual à hora limite da extração` para os 7.
  - `hoje após a hora limite é pulado`: extração todos os dias com `hora_limite='00:00:01'` →
    primeiro aberto = amanhã. Com `'23:59:59'` → primeiro = hoje.
  - `extração instantânea não gera sorteio`: 0 abertos.
  - `encerrar sorteio gera mais um no próximo dia válido`: só sábado; `UPDATE situacao='F'` no
    primeiro → continuam 7 abertos e o novo é o sábado seguinte ao último anterior.
  - `encerrar fora de ordem não duplica`: encerra o 3º → 7 abertos, datas distintas.
  - `mudar dias apaga só sorteios sem aposta do dia desmarcado`: seg–sex → tira segunda →
    nenhuma segunda aberta, 7 abertos, todos ter–sex.
  - `mudar dias preserva sorteio com aposta`: insere `mov_jb` + `mov_jb_sorteio` mínimos numa
    segunda aberta antes de desmarcar segunda → essa segunda continua aberta.
  - `mudar hora limite atualiza hora dos abertos futuros`.
  - `desativar extração apaga abertos sem aposta` (comportamento existente preservado).
  - `índice impede dois abertos da mesma extração na mesma data`: `INSERT` direto duplicando a
    data de um aberto lança `PDOException` com `uq_mov_sorteio_aberto_extracao_data` na mensagem.
  Se o `UPDATE ... situacao='F'` falhar nas triggers de apuração por falta de
  `numeros_sorteados`, preencha-o como `app/control/resultado/ResultadoForm.php` faz ao lançar
  resultado.
- [ ] **Passo 2:** `composer test:integration` → os testes acima FALHAM (hoje só 1 sorteio é criado).
- [ ] **Passo 3: Migration.** Em `2026-11-15_sorteios_abertos.sql`, numa transação:
  1. `DO` bloco que aborta com `RAISE EXCEPTION 'Sorteios abertos duplicados (extracao_id/data): %'`
     listando os pares se existir `situacao='A'` duplicado por `(extracao_id, data_sorteio)`.
  2. Índice único parcial acima.
  3. `func_mantem_sorteios_abertos`: sai com 0 se extração não existe, `ativo <> 'S'`,
     instantânea, ou sem nenhum dia `'S'`. Número de partida = `GREATEST(ultimo_sorteio_numero,
     MAX(sorteio_numero))`. Algoritmo da data (fixado pela spec):
     ```
     v_data := GREATEST(MAX(data_sorteio) + 1 da extração (qualquer situação),
                        dia_sorteio_inicial, hoje_sp)
     enquanto abertos < 7:
        enquanto dias[dow(v_data)+1] <> 'S' ou (v_data = hoje_sp e hora_limite <= agora_sp):
           v_data := v_data + 1      -- no máximo 14 voltas; se estourar, sai
        insere (extracao, v_data, hora_limite, num+1, 'A', ''); num++; abertos++
        v_data := v_data + 1
     se criou algum: UPDATE cad_extracao SET ultimo_sorteio_numero = num
     ```
     `dias = array[domingo, segunda, terca, quarta, quinta, sexta, sabado]`.
  4. `CREATE OR REPLACE func_trg_cad_extracao_criar_sorteio()`: age só em INSERT ativo
     não instantâneo, UPDATE com `ativo` N→S, mudança em qualquer coluna de dia, ou mudança de
     `hora_limite` (nunca só por `ultimo_sorteio_numero`, para não recursar). Em UPDATE com dias
     alterados e `new.ativo='S'`: apaga abertos com `data_sorteio >= hoje_sp` cujo dia estava
     `'S'` em `old` e está `'N'` em `new`, sem linha em `mov_jb_sorteio` nem
     `mov_bilhetinho_sorteio`. Em UPDATE com `hora_limite` alterada: `hora_sorteio = new.hora_limite`
     nos abertos com data ≥ hoje. Depois `PERFORM func_mantem_sorteios_abertos(new.extracao_id)`.
  5. `CREATE OR REPLACE func_trg_mv_sorteio_cria_novo_sorteio_aberto()`: no `A → F`, só
     `PERFORM func_mantem_sorteios_abertos(new.extracao_id)`.
  6. `SELECT func_mantem_sorteios_abertos(extracao_id) FROM cad_extracao WHERE ativo='S' AND extracao_instantanea='N';`
- [ ] **Passo 4:** Aplicar nos bancos `teste` e `applications`
  (`psql -h localhost -U postgres -d <banco> -v ON_ERROR_STOP=1 -f app/migrations/2026-11-15_sorteios_abertos.sql`).
- [ ] **Passo 5:** `composer test:integration` → todos PASS. Conferir no `applications` que cada
  extração ativa não instantânea tem 7 abertos.
- [ ] **Passo 6:** `schema-banco.md`: registrar migration, função, índice e a nova regra das
  triggers (inclui: sorteio vencido sem resultado conta entre os 7).
  Commit: `feat(sorteio): manter 7 sorteios abertos por extração`.

### Task 3: `SorteioDisponibilidade` — regra única de sorteio vendável

**Arquivos:**
- Criar: `app/service/jb/SorteioDisponibilidade.php`, `tests/integration/sorteio-disponibilidade.test.php`
- Modificar: `app/service/rest/BilheteRestService.php:476-491`

**Interfaces:**
- Produz (classe final, métodos estáticos, recebem `PDO` — sem abrir transação):
  - `listarAbertos(PDO $conn, int $areaId, string $data): array` — linhas com as mesmas colunas
    do SELECT atual de `SorteioRestService::abertos`, ordenadas por `hora_limite`.
  - `listarDatas(PDO $conn, int $areaId): array` — `string[]` `YYYY-MM-DD` distintas e crescentes.
  - `estaVendavel(PDO $conn, int $sorteioId, int $areaId): bool`
  - `dataAnteriorAHoje(PDO $conn, string $data): bool` — compara com hoje em São Paulo no SQL.
  - `existeOutroAbertoNaData(PDO $conn, int $sorteioId, string $data): bool` — outro sorteio
    `situacao='A'` da mesma extração do `$sorteioId` na `$data`.
  - Condição vendável num único trecho SQL privado: `ms.situacao='A' AND e.ativo='S' AND
    ae.area_id=:area_id AND ae.ativo=true AND (ms.data_sorteio + e.hora_limite) > (NOW() AT TIME ZONE 'America/Sao_Paulo')`.

- [ ] **Passo 1: Testes que falham** (extração própria vinculada à área de `fx_vendedor`):
  - `listarAbertos devolve sorteio de amanhã` e `não devolve de outra data`.
  - `listarAbertos não devolve sorteio de hoje após hora limite`: extração com
    `hora_limite='00:00:01'` (a geração pula hoje) + sorteio de hoje inserido à mão com
    `sorteio_numero` alto (ex.: 9000).
  - Para os casos "data passada com situacao A", inserir à mão sorteio de ontem do mesmo jeito.
  - `listarAbertos ignora extração sem vínculo com a área` e `com vínculo inativo`.
  - `listarDatas devolve as 7 datas da extração em ordem, sem repetir`.
  - `estaVendavel verdadeiro para sorteio futuro aberto`; `falso para hoje após hora limite`;
    `falso para sorteio encerrado`; `falso para data passada com situacao A`;
    `falso para outra área`.
  - `dataAnteriorAHoje`: ontem → true; hoje → false; amanhã → false.
  - `existeOutroAbertoNaData`: data de outro aberto da mesma extração → true; data livre → false;
    a própria data do sorteio (só ele) → false.
- [ ] **Passo 2:** `composer test:integration` → FALHA (classe inexistente).
- [ ] **Passo 3:** Implementar a classe. Em `BilheteRestService::validarSorteioAberto`, trocar o
  corpo por `if (!SorteioDisponibilidade::estaVendavel(TTransaction::get(), (int) $sorteio_id, (int) $area_id)) throw new Exception("Sorteio {$sorteio_id} não disponível para esta área ou já encerrado");`
  (mensagem inalterada).
- [ ] **Passo 4:** `composer test:integration` e `composer test` → PASS.
- [ ] **Passo 5:** Atualizar `docs/references/comparativo-allsystem-zooloo.md` (nota "só compara
  `H:i:s`" deixa de valer). Commit: `fix(bilhete): validar sorteio por data e hora limite`.

### Task 4: REST `abertos`/`datas` e bloqueio no painel

**Arquivos:**
- Modificar: `app/service/rest/SorteioRestService.php`, `app/control/relatorio/VendasPorSorteioList.php:249-259`,
  `docs/references/api-contract.md`, `../app-zooloo/docs/references/backend-zooloo.md`
- Criar: `tests/integration/sorteio-rest.test.php`
- Testes unitários: `tests/rest-services-validation.test.php`

**Interfaces:**
- Consome: `SorteioDisponibilidade` (tarefa 3).
- Produz: `SorteioRestService::datas($param): array` → lista simples `string[]`
  (`["2026-11-15", ...]`; o `apiClient` do app já extrai `envelope.data`).
  `abertos` mantém o formato de resposta atual.

- [ ] **Passo 1: Testes que falham.** Unitário: `sorteio.datas exige autenticação`. Integração
  (usa `usuario_id` de `fx_vendedor`):
  - `abertos com data passada lança "Data do sorteio não pode ser anterior a hoje"`.
  - `abertos com data inválida lança "data_sorteio inválida"` (ex.: `'15/11/2026'`, `'2026-02-30'`).
  - `abertos sem data usa hoje em São Paulo`.
  - `abertos de amanhã devolve sorteio da extração de teste com minutos_restantes > 0`.
  - `datas inclui a primeira data da extração de teste e está ordenada`.
- [ ] **Passo 2:** Rodar → FALHA.
- [ ] **Passo 3:** `abertos`: validar formato `Y-m-d` com `DateTime::createFromFormat('!Y-m-d')`
  e reformat igual à entrada; recusar data anterior via `dataAnteriorAHoje`; obter linhas por
  `listarAbertos`; manter o mapeamento de saída; corrigir o docblock. Default de data = hoje em
  São Paulo (`new DateTime('now', new DateTimeZone('America/Sao_Paulo'))`), também em
  `minutosAteHoraLimite`. Novo `datas($param)`: autenticação, vendedor, `listarDatas`.
- [ ] **Passo 4:** `VendasPorSorteioList::onSalvarData`: antes do UPDATE, se
  `SorteioDisponibilidade::existeOutroAbertoNaData($conn, $sorteio_id, $nova_data)` →
  `throw new Exception('Já existe sorteio desta extração nessa data.')`.
- [ ] **Passo 5:** `composer check` → verde, com `SorteioRestService.php` e
  `SorteioDisponibilidade.php` ≥ 90%. Se faltar, adicionar testes de integração para os ramos
  descobertos (vendedor inexistente → "Vendedor não encontrado", etc.).
- [ ] **Passo 6:** Contrato: documentar `SorteioRestService::datas` e as novas regras de
  `abertos` em `api-contract.md` e em `../app-zooloo/docs/references/backend-zooloo.md`.
  Teste manual do painel: alterar data de um sorteio para a data de outro aberto da mesma
  extração mostra a mensagem. Commits (um por repo): `feat(sorteio): endpoint de datas e bloqueio de data duplicada`.

### Task 5: Docs backend

- [ ] Atualizar `docs/product-specs/dominio.md` (venda antecipada, 7 sorteios abertos),
  `docs/QUALITY_SCORE.md` (linha REST de aposta / resultado), `docs/exec-plans/tech-debt.md`
  (registrar: gate de 90% ainda não global; `BilheteRestService`, `PuleTermica.tsx` e telas
  Adianti fora do gate). `composer check` verde. Commit: `docs: venda antecipada e 7 sorteios abertos`.

### Task 6 (app): serviço e utilitários de data

**Arquivos:**
- Criar: `utils/datasSorteio.ts`, `__tests__/utils/datasSorteio.test.ts`
- Modificar: `services/apostaService.ts`, `__tests__/services/apostaService.test.ts`

**Interfaces:**
- Produz:
  - `ApostaService.listarDatasSorteio(): Promise<string[]>` → `apiCall({ class: 'SorteioRestService', method: 'datas' })`; aceita resposta array ou `{ data: [] }` como `listarExtracoes`.
  - `formatarDataBR(iso: string): string` — `'2026-11-15'` → `'15/11/2026'`; entrada fora de `YYYY-MM-DD` volta como veio.
  - `filtrarDatasFuturas(datas: string[], hoje: string): string[]` — remove `< hoje`, remove repetidas, ordena.
  - `escolherDataInicial(datas: string[], hoje: string): string | null` — `hoje` se presente; senão a primeira de `filtrarDatasFuturas`; `null` se vazia.
  - `montarMarkedDates(datas: string[], selecionada: string | null): Record<string, { marked?: boolean; disabled: boolean; disableTouchEvent: boolean; selected?: boolean; selectedColor?: string }>` — cada data disponível `{ marked: true, disabled: false, disableTouchEvent: false }`; a selecionada também `selected: true, selectedColor: colors.blue[600]`.

- [ ] **Passo 1:** Testes que falham para cada função (incluir: datas passadas descartadas,
  duplicadas removidas, lista vazia → `null`, hoje ausente → primeira futura, `formatarDataBR`
  com entrada inválida, `listarDatasSorteio` com os dois formatos de resposta e propagando erro).
- [ ] **Passo 2:** `npx jest __tests__/utils/datasSorteio.test.ts __tests__/services/apostaService.test.ts` → FALHA.
- [ ] **Passo 3:** Implementar.
- [ ] **Passo 4:** Mesmo comando → PASS. Commit: `feat(aposta): serviço e utilitários de datas de sorteio`.

### Task 7 (app): componente `SeletorDataSorteio`

**Arquivos:**
- Criar: `components/aposta/SeletorDataSorteio.tsx`, `__tests__/components/SeletorDataSorteio.test.tsx`
- Modificar: `package.json` (dependência)

**Interfaces:**
- Consome: `montarMarkedDates` (tarefa 6).
- Produz: `export default function SeletorDataSorteio(props: { visible: boolean; datasDisponiveis: string[]; dataSelecionada: string | null; hoje: string; onSelecionar: (data: string) => void; onFechar: () => void })`.
  `Modal` com `testID="seletor-data-sorteio"`; `Calendar` (`react-native-calendars`) com
  `testID="calendario-sorteio"`, `minDate={hoje}`, `disabledByDefault`, `markedDates`,
  `current` = selecionada ou hoje; `LocaleConfig` pt-BR (meses/dias em português) definido no
  módulo; botão "Fechar" (`testID="fechar-seletor-data"`).
  `onDayPress`: chama `onSelecionar(dateString)` só se a data estiver em `datasDisponiveis` e
  `>= hoje`.

- [ ] **Passo 1:** `npx expo install react-native-calendars`. Se o Jest reclamar de sintaxe ESM,
  incluir `react-native-calendars` e `react-native-swipe-gestures` no `transformIgnorePatterns`.
- [ ] **Passo 2:** Testes que falham: renderiza quando `visible`; tocar dia disponível chama
  `onSelecionar('AAAA-MM-DD')`; dia não disponível não chama; dia anterior a hoje não chama;
  "Fechar" chama `onFechar`. Disparar `onDayPress` via `fireEvent(getByTestId('calendario-sorteio'), 'dayPress', { dateString })`
  (ou mockar `react-native-calendars` com um `Calendar` que expõe `onDayPress` — escolher o que
  funcionar; o comportamento testado é o mesmo).
- [ ] **Passo 3:** Rodar → FALHA. **Passo 4:** Implementar. **Passo 5:** PASS.
  Commit: `feat(aposta): seletor de data com calendário`.

### Task 8 (app): integrar calendário no Preview

**Arquivos:**
- Modificar: `app/aposta/preview.tsx`
- Criar: `__tests__/app/preview.test.tsx`

**Interfaces:**
- Consome: `ApostaService.listarDatasSorteio`, `ApostaService.listarExtracoes`,
  `escolherDataInicial`, `filtrarDatasFuturas`, `formatarDataBR`, `SeletorDataSorteio`, `getHojeLocalDate`.

- [ ] **Passo 1: Testes que falham** (mockar `ApostaService`, `CarrinhoContext`, `AuthContext`,
  `expo-router`, `@expo/vector-icons`, `PuleTermica`, `SeletorDataSorteio` como componente que
  expõe as props):
  - `ao abrir busca datas e carrega extrações de hoje quando hoje está disponível`.
  - `sem hoje disponível usa a primeira data futura`.
  - `sem datas mostra "Nenhuma extração aberta" e não chama listarExtracoes`.
  - `botão de data mostra dd/mm/aaaa e abre o seletor` (`testID="botao-data-sorteio"`).
  - `escolher outra data fecha o seletor, recarrega extrações dessa data e seleciona a primeira`.
  - `lista vazia para a data mostra "Nenhuma extração aberta para esta data."`.
  - `erro ao buscar datas mostra Alert "Falha ao buscar datas de sorteio"`.
  - Também cobrir o que já existe para chegar a 90%: toggle de extração, ratear, total final,
    carrinho vazio, nenhuma extração selecionada, terminal ausente, sucesso (`registrarBilhete`
    chamado com `montarJogosPayload`, recibo exibido), erro ao registrar.
- [ ] **Passo 2:** `npx jest __tests__/app/preview.test.tsx` → FALHA.
- [ ] **Passo 3:** Implementar em `preview.tsx`: `dataSorteio: string | null`, `datasDisponiveis`,
  `seletorAberto`; remover o comentário "A data e sempre hoje"; carregar datas no mount; buscar
  extrações quando `dataSorteio` muda; linha de data vira `TouchableOpacity` com ícone
  `calendar-outline`, desabilitada sem datas.
- [ ] **Passo 4:** PASS. Commit: `feat(aposta): escolher data do sorteio no preview`.

### Task 9 (app): comprovante com data por sorteio

**Arquivos:**
- Criar: `utils/comprovante.ts`, `__tests__/utils/comprovante.test.ts`
- Modificar: `components/PuleTermica.tsx` (passa a importar `gerarLinhasComprovante`; nenhuma
  outra mudança de comportamento)

**Interfaces:**
- Produz: `gerarLinhasComprovante(data: BilheteRegistroResponse): string[]` movida para
  `utils/comprovante.ts` (re-exportada por `PuleTermica.tsx` se algo importar de lá).

- [ ] **Passo 1:** Testes que falham: saída atual preservada linha a linha para um bilhete de 1
  sorteio (snapshot explícito em array) **exceto** pela nova linha; cada bloco de sorteio começa
  com `` `${sorteio_numero 6 dígitos} ${EXTRACAO} ${dd/mm/aaaa}` `` (sem data se `data_sorteio`
  ausente); bilhete com 2 sorteios de extrações/datas diferentes mostra as duas linhas; sem
  sorteios mantém "APOSTA REGISTRADA".
- [ ] **Passo 2:** FALHA. **Passo 3:** Mover a função, adicionar a linha. **Passo 4:** PASS.
  Commit: `feat(pule): mostrar extração e data de cada sorteio`.

### Task 10 (app): gate de cobertura e docs

- [ ] **Passo 1:** `package.json` → `collectCoverageFrom` inclui `app/aposta/preview.tsx`,
  `components/aposta/**/*.tsx`, `utils/datasSorteio.ts`, `utils/comprovante.ts`;
  `coverageThreshold` ganha entradas por arquivo com 90 em branches/functions/lines/statements
  para `./app/aposta/preview.tsx`, `./components/aposta/SeletorDataSorteio.tsx`,
  `./utils/datasSorteio.ts`, `./utils/comprovante.ts`, `./services/apostaService.ts`.
- [ ] **Passo 2:** `npm run test:coverage` → passa os limites. Se algum ficar abaixo, adicionar
  teste na tarefa dona do arquivo.
- [ ] **Passo 3:** Docs do app: `ARCHITECTURE.md` (gate), `docs/product-specs/fluxo-app.md`
  (calendário, data ≥ hoje, uma data por bilhete), `docs/exec-plans/tech-debt.md` (item de
  cobertura de `app/aposta/*` parcialmente resolvido), `docs/QUALITY_SCORE.md`, e um ponteiro
  `docs/exec-plans/active/2026-11-15-sorteios-futuros-calendario.md` apontando para este plano.
- [ ] **Passo 4:** `npm run check` verde. Commit: `test(aposta): gate de 90% nos arquivos da venda antecipada`.

### Fechamento

- [x] `composer check` (backend) e `npm run check` + `npm run test:coverage` (app) verdes; colar a
  saída no log de progresso abaixo.
- [x] Mover este plano e o ponteiro do app para `completed/`.

## Log de progresso

**2026-11-15 — concluído** (branch `feat/sorteios-futuros-calendario` nos dois repos).

- Tasks 1–5 (backend): pcov + suíte `composer test:integration`; migration
  `2026-11-15_sorteios_abertos.sql` aplicada em `teste` e `applications` (7 abertos por extração);
  `SorteioDisponibilidade` (regra única de sorteio vendável) usada por `abertos`, `datas` e
  `validarSorteioAberto`; bloqueio de data duplicada no painel; docs.
- Tasks 6–10 (app): `listarDatasSorteio`, `utils/datasSorteio.ts`, `SeletorDataSorteio`
  (react-native-calendars), Preview com calendário, pule com extração e data por sorteio,
  gate de 90% por arquivo.
- Revisão final (autor, sem subagente): corrigida corrida no Preview — resposta atrasada da
  data anterior aparecia sob a data nova.

Verificação final:

- Backend `composer check`: unitários 114/114, integração 38/38,
  `SorteioDisponibilidade.php` 100%, `SorteioRestService.php` 96,9% de linhas, docs ok.
- App `npm run check` e `npm run test:coverage`: 206/206; `preview.tsx` 95,5% linhas / 92,85%
  branches, `SeletorDataSorteio.tsx` 100%, `datasSorteio.ts` 100%, `comprovante.ts` 100% linhas /
  95,38% branches, `apostaService.ts` 100%.

Decisões registradas fora do plano: ver o ledger de execução resumido na mensagem final da
sessão (branch em vez de worktree; pcov instalado no container em execução — rodar
`docker compose build www` para persistir; geração vale também para Quininha/Seninha/Lotinha;
`cad_extracao.ativo = 'S'` passa a ser exigido na venda).

**2026-11-15 — pendências da revisão resolvidas antes do merge no `main`.**

- App: relógio do aparelho adiantado não esconde mais o dia de hoje do servidor
  (`referenciaHoje` em `utils/datasSorteio.ts`: vale a menor data entre aparelho e servidor,
  porque o servidor só devolve datas vendáveis).
- App: erro ao registrar o bilhete (ex.: "Sorteio N não disponível") relê datas e extrações;
  mantém a data escolhida se ela ainda tiver sorteio aberto, senão vai para a primeira disponível.
- Backend: `tests/bilhete-palpites-trigger.integration.php` usa a regra de data + hora limite.
- `.gitignore`: `tmp/coverage-*.json` estava colado na linha de comentário e não era ignorado.
- App 212/212 testes; `preview.tsx` 95,9% linhas / 93,2% branches.
