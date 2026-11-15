# Venda antecipada: sorteios futuros e calendário no app

Data: 2026-11-15 · Status: aprovado (2026-11-15) · Repos: `zooloo` (dono) e `app-zooloo`

## Intenção

Hoje o vendedor só consegue vender para extrações do dia. A banca quer permitir que o
cliente aposte em extrações de **datas futuras**. No app, na tela de revisão
(`app/aposta/preview.tsx`), o vendedor toca na "Data do Sorteio", escolhe um dia num
calendário e vê as extrações abertas daquele dia para marcar. Nunca pode escolher dia
anterior a hoje.

Como o sistema mexe com dinheiro, o backend continua sendo a única autoridade: o app só
oferece o que o backend diz que está aberto, e o backend recusa na venda tudo que não estiver.

## Objetivos

1. Cada extração ativa (não instantânea) mantém **sempre 7 sorteios abertos**, gerados só
   nos dias da semana configurados nela. Ex.: só sábado → 7 sábados seguidos; seg–sex →
   seg, ter, qua, qui, sex, seg, ter.
2. A hora limite de todo sorteio é sempre a hora limite cadastrada na extração.
3. O app mostra um calendário com só os dias que têm sorteio aberto; dias passados e dias
   sem sorteio ficam desabilitados.
4. `validarSorteioAberto` passa a considerar **data do sorteio + hora limite**, não só a hora.
5. Na tela de alterar data do sorteio (`VendasPorSorteioList`), bloquear mover um sorteio para
   uma data em que a mesma extração já tem sorteio aberto.
6. Testes automatizados cobrindo a feature, com meta de 90% de cobertura (ver "Testes").

## Não-objetivos

- Bilhete com sorteios de **datas diferentes** no mesmo bilhete. O vendedor escolhe uma data
  por bilhete; as extrações listadas são daquela data.
- Feriados / calendário de exceções.
- Tornar o "7" configurável pela tela (fica como constante no banco; ver "Decisões").
- Reescrever o restante da lógica de sorteio/resultado.

## Anti-objetivos (seria fracasso mesmo "funcionando")

- Vender para sorteio cuja data+hora limite já passou, ou para data passada.
- Dois sorteios abertos da mesma extração no mesmo dia (vendedor vê a extração duas vezes;
  resultado lançado fecha só um).
- Comprovante que não deixa claro para qual data/extração o cliente apostou.
- Apagar sorteio que já tem aposta.

## Situação atual (levantada em 2026-11-15)

- `func_trg_cad_extracao_criar_sorteio` (AFTER INSERT/UPDATE em `cad_extracao`) cria **1**
  sorteio quando a extração nasce ativa ou passa a ativa.
- `func_trg_mv_sorteio_cria_novo_sorteio_aberto` (AFTER UPDATE em `mov_sorteio`) cria o
  próximo sorteio quando um passa de `A` para `F`, a partir da data do que fechou.
- `func_trg_cad_extracao_validacao` (BEFORE) apaga sorteios abertos sem aposta quando a
  extração é desativada (só `filtro_banca = 1`).
- `SorteioRestService::abertos` filtra por data, mas **não** pela hora limite (o comentário
  diz que filtra) — lista extrações de hoje já encerradas.
- `BilheteRestService::validarSorteioAberto` compara só `hora_limite > now()::time`, ignorando
  `data_sorteio`: recusa sorteio de amanhã às 10h se vendido hoje após 10h, e aceita sorteio
  de data passada ainda com `situacao = 'A'`.
- O comprovante (`PuleTermica.gerarLinhasComprovante`) imprime a **data da venda** e só a
  extração do **primeiro** sorteio. Com venda antecipada o cliente não vê a data do sorteio.
- App: cobertura exigida 80% (70% branches) só em `services/`, `context/`, `login`,
  `terminal`. Backend: harness próprio (`tests/run.php`), sem medição de cobertura
  (sem pcov/xdebug no container). Nenhum doc fala em 90%.

## Abordagens consideradas

**Origem dos sorteios futuros**

- **Manter 7 sorteios abertos por extração via trigger** — escolhida (proposta do usuário).
  Sorteios reais, numerados em ordem, visíveis no painel; o resto do sistema já trata
  sorteio aberto.
- Criar sob demanda quando o vendedor escolhe a data — descartada: numeração fora de ordem
  e criação de linhas por simples consulta.
- Não criar nada — descartada: calendário quase sempre vazio além de hoje.
- "7 dias corridos" em vez de "7 sorteios" — considerada; usuário escolheu 7 sorteios.

**Calendário no app**

- **A. `react-native-calendars`** — escolhida. JS puro (sem rebuild nativo), suporta `minDate`
  e destacar/desabilitar dias, alimentado por endpoint de datas disponíveis.
- B. Date picker nativo (`@react-native-community/datetimepicker`) — não marca dias com
  sorteio e exige novo APK.
- C. Calendário próprio — mais código para manter e testar sem ganho.

## Desenho

### Banco (migration `app/migrations/2026-11-15_sorteios_abertos.sql`)

Nova função `func_mantem_sorteios_abertos(p_extracao_id integer)`, chamada pelas triggers:

- Sai sem fazer nada se a extração estiver inativa, for instantânea, ou não tiver nenhum dia
  da semana marcado.
- Conta sorteios `situacao = 'A'` da extração. Enquanto houver menos de 7, insere o próximo:
  - data de partida = maior entre (maior `data_sorteio` de **qualquer** sorteio da extração
    + 1 dia), `dia_sorteio_inicial` e hoje;
  - se a data candidata é hoje e a hora limite já passou, pula hoje;
  - avança até cair num dia da semana marcado (no máximo 7 tentativas);
  - insere com `hora_sorteio = hora_limite`, `sorteio_numero = ultimo_sorteio_numero + 1`,
    `situacao = 'A'`, e atualiza `cad_extracao.ultimo_sorteio_numero`.
- "Hoje" e "agora" sempre em `America/Sao_Paulo`.
- A quantidade 7 é uma constante declarada no topo da função.

Triggers:

- `func_trg_cad_extracao_criar_sorteio`: em INSERT ativo, UPDATE para ativo, mudança de dias
  da semana ou de `hora_limite`, chama a função.
  - **Mudou dias da semana:** antes de completar, apaga sorteios abertos com data ≥ hoje,
    **sem nenhuma aposta** (`mov_jb_sorteio` e `mov_bilhetinho_sorteio`), cujo dia da semana
    deixou de estar marcado. Sorteios com aposta ficam como estão.
  - **Mudou `hora_limite`:** atualiza `hora_sorteio` dos sorteios abertos com data ≥ hoje.
  - A função não pode disparar recursão infinita com o `UPDATE cad_extracao` do
    `ultimo_sorteio_numero` (só reage a mudança de ativo/dias/hora).
- `func_trg_mv_sorteio_cria_novo_sorteio_aberto`: no `A → F`, chama a função (que parte da
  maior data existente — não da data do sorteio fechado — e por isso não duplica).
- Desativação: comportamento atual mantido.
- Índice único parcial `(extracao_id, data_sorteio) WHERE situacao = 'A'` — defesa no banco
  contra dois abertos no mesmo dia. A migration verifica duplicados antes e aborta com
  mensagem clara se houver.
- Ao final, a migration chama a função para toda extração ativa não instantânea, completando
  os 7. Aplicar nos bancos `applications` e `teste`; registrar em `schema-banco.md`.

Observação aceita: como a regra é "7 sorteios abertos", um sorteio vencido sem resultado
lançado continua contando entre os 7 e encurta a janela futura até ser encerrado.

### Backend REST

- `validarSorteioAberto($sorteio_id, $area_id)`: aceita só se `situacao = 'A'`, extração
  ativa na área, e `data_sorteio + hora_limite > agora (America/Sao_Paulo)`.
- `SorteioRestService::abertos`: recusa `data_sorteio` anterior a hoje (erro claro); aplica o
  mesmo filtro de data+hora limite; corrige o comentário.
- Novo `SorteioRestService::datas`: devolve as datas (`YYYY-MM-DD`, ordenadas) que têm ao
  menos um sorteio aberto e ainda vendável para a área do vendedor autenticado. Mesmo filtro
  de `abertos`, sem parâmetro de data.
- A condição "sorteio vendável" deve morar num lugar só (SQL compartilhado ou método
  privado reutilizado), para `abertos`, `datas` e `validarSorteioAberto` não divergirem.
- Atualizar `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md`.

### Painel (`VendasPorSorteioList::onSalvarData`)

Antes do UPDATE, se existir outro sorteio `situacao = 'A'` da mesma extração na nova data,
recusar com "Já existe sorteio desta extração nessa data." O índice único é a segunda barreira.

### App

- Dependência `react-native-calendars` (via `npx expo install`).
- `ApostaService.listarDatasSorteio()` → `SorteioRestService::datas`.
- Componente `components/aposta/SeletorDataSorteio.tsx`: modal com `Calendar`, `minDate` =
  hoje, só as datas recebidas habilitadas e destacadas, locale pt-BR.
- `preview.tsx`:
  - linha "Data do Sorteio" vira botão (ícone de calendário), exibe `dd/mm/aaaa`;
  - ao abrir a tela, busca as datas; data inicial = hoje se estiver na lista, senão a
    primeira disponível; lista vazia → mensagem "Nenhuma extração aberta";
  - ao escolher data: recarrega extrações, seleciona a primeira (comportamento atual);
  - mensagem vazia passa a "Nenhuma extração aberta para esta data".
- Comprovante: mostrar, por sorteio, a extração e a **data do sorteio** (não só a data da
  venda e a primeira extração). Conferir se a resposta de `registrar` já traz `data_sorteio`
  por sorteio; se não, incluir no backend.

## Testes

- Backend:
  - testes de integração no banco `teste` para a função/triggers: criação gera 7 nos dias
    certos (sábado-só, seg–sex), encerrar gera +1 sem duplicar, mudança de dias apaga só os
    sem aposta, mudança de hora atualiza abertos, extração instantânea não gera, hoje após
    hora limite é pulado;
  - unitários para `validarSorteioAberto`, `abertos` (data passada recusada, hora limite),
    `datas` e o bloqueio do `onSalvarData`;
  - adicionar pcov ao container e medição de cobertura ao `composer` (ex.: script de
    cobertura sobre os arquivos tocados).
- App: testes para `SeletorDataSorteio`, `preview.tsx` (troca de data recarrega extrações,
  data inicial, lista vazia), `apostaService.listarDatasSorteio` e o comprovante; incluir
  esses arquivos no `collectCoverageFrom`.
- Meta proposta: **90% nos arquivos criados/alterados por esta feature**; elevar o gate global
  para 90% fica num plano separado (exige cobrir telas que hoje estão fora do gate).
  Triggers PL/pgSQL não entram na medição de cobertura — são cobertas pelos testes de
  integração listados acima.

## Decisões tomadas por mim (revisar)

- Uma data por bilhete.
- Constante 7 dentro da função, não parâmetro de tela.
- Data de partida da geração = maior data de qualquer sorteio da extração (não só abertos).
- Lacunas em `sorteio_numero` quando sorteios sem aposta são apagados por mudança de dias são
  aceitas.
- Índice único parcial no banco além da validação na tela.
- Comprovante passa a mostrar data e extração por sorteio (aprovado pelo usuário).
- Meta de 90% restrita ao código da feature (aprovado pelo usuário).

## Para quem for construir decidir

- Layout visual exato do modal do calendário e cores de destaque (seguir `assets/styles/colors`).
- Forma do SQL compartilhado de "sorteio vendável".
- Ferramenta de relatório de cobertura PHP (pcov + script próprio ou phpunit/php-code-coverage).
