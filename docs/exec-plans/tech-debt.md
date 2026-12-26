# Dívida técnica

Fila de coisas conhecidas para limpar. Ao resolver um item, remova-o daqui no mesmo PR.

## Crítico

- [ ] [B08](active/2026-12-22-dt-limpeza-banco.md) **`cad_coletor.outras_areas`** não tem mais efeito (desde 2026-12-05 as áreas do gerente vêm
      de `cfg_coletor_area`), mas ainda vai no login do app. Remover do payload e da tabela quando o
      app deixar de ler.
- [ ] [B09](active/2026-12-22-dt-limpeza-banco.md) **`system_user_area`** (legado, vazia) segue sem uso; não confundir com `cfg_coletor_area`.
      Apagar.
- [ ] [B10](active/2026-12-22-dt-limpeza-banco.md) **`cfg_grade_comissao`/`cfg_grade_comissao_itens`** ficaram sem código (telas e models
  apagados em 2026-12-09; nenhuma trigger lê). Vazias em `jb`, `applications` e `teste`: apagar as
  tabelas depois de conferir que também estão vazias em produção.
- [ ] [B11](active/2026-12-22-dt-limpeza-banco.md) **`cfg_area_comissao_modalidade`** ficou sem código (tela, model e `system_program` apagados
  em 2026-12-11; nenhuma trigger lê). Vazia em `jb`, `applications` e `teste`: apagar a tabela
  depois de conferir que também está vazia em produção. O seed `applications.sql` ainda traz os
  `system_program` 80 e 81 (`AreaComissaoModalidade*`); tirar no próximo dump.

- [ ] [B19](active/2026-12-22-dt-desempenho.md) **Lock global das vendas instantâneas** (`pg_advisory_xact_lock` em
      `func_sorteio_milhar_instanaea`) serializa todas as vendas instantâneas da banca para a
      soma diária da trava não correr. Revisar se o volume crescer (lock por jogo, por exemplo).
      Uma aposta que quase sempre ganha acima da trava (ex.: 99 dezenas do 1º ao 5º) esgota as 100
      tentativas e segura o lock por ~10 s; a cobertura total já é recusada no PHP.

- [ ] B84 **`vendedor_esperado` ainda é opcional (B27, 2026-12-23).** O servidor confere o campo e o app o
      envia desde 2026-12-23 (A15, sem APK publicado). Nos APKs anteriores, usuário transferido ainda pode
      descartar em outro vendedor uma chave já vendida. Quando o APK do A15 (`../app-zooloo`) for publicado, subir `cfg_parametros.app_versao_minima` para ele. Isso
      cobre a venda nova; `porChave` e `resolverPendencia` não checam versão. Depois que não houver APK antigo
      com pendência, tornar o campo obrigatório nos três métodos.

- [ ] B32 **Cartela de dezenas sem amostra real.** Nem o `jb` nem o banco de dev têm venda real de Quininha,
  Seninha ou Lotinha: `palpites_quantidade = 1`, dezenas em ordem, colocações 1–3/1 e pagamento só da maior
  faixa saíram das triggers, não de vendas do legado. As vendas sintéticas batem com as triggers e com a
  Consulta de Vendas (`tests/integration/dt-cartelas.test.php`, 2026-12-24). Conferir com a primeira venda
  real de cada jogo, anonimizada. Origem: [dt-cartelas](completed/2026-12-22-dt-cartelas.md).
- [ ] B91 **Lista de modalidades de JB quebra com limite vazio** (visto em teste, 2026-12-24): `ModalidadeList` chama
  `number_format` sem tratar vazio em Limite Palpite e Limite Descarga, e o `ModalidadeForm` grava os dois como nulos
  se não forem preenchidos. Nenhuma linha assim no banco de dev. Mostrar `N/A`, como nas outras colunas.

- [ ] B72 **Rotacionar `APP_SEED` e `REST_KEY` no ambiente publicado** (B02, 2026-12-23). O código já exige
      as variáveis, mas os valores antigos estão no histórico do git. Seguir
      [configuracao-ambiente.md](../design-docs/configuracao-ambiente.md) e conferir em homologação:
      credencial nova aceita, anterior recusada, `/.env` e `/.git/HEAD` em 404.
- [ ] B73 **Senha do banco com valor padrão no código:** `permission.php`, `communication.php` e `log.php` usam
      `getenv('DATABASE_PASS') ?: "postgres"`. Exigir a variável fora de desenvolvimento.
- [ ] B74 **Rate limit confia no `X-Forwarded-For`** (`ApplicationAuthenticationRestService::clientIp`): trocar o
      cabeçalho a cada tentativa contorna o limite por IP (o limite por login continua). Aceitar o
      cabeçalho só de proxy conhecido.
- [ ] B75 **Refresh simultâneo pode emitir dois pares** e **`validateToken` aceita token revogado se a consulta a
      `mob_auth_token` falhar.** O primeiro pede trava na linha do refresh, com teste de duas conexões; o
      segundo, recusar quando o banco não responde. Achados da revisão Codex de 2026-12-23, anteriores a B61.
- [ ] B76 **Renovação e login com terminal real no aparelho não testados depois de B61:** o serial do aparelho
      de teste é do terminal de um vendedor existente. O fluxo foi exercitado por HTTP.
- [ ] B86 **Falha técnica em `refreshToken` responde 200 com `success: false`** (B24, 2026-12-23): o app
      (`services/auth.ts`) lê como recusa definitiva e encerra a sessão, embora o refresh continue válido. Já era assim. Responder 5xx
      muda o contrato: decidir e coordenar com o app.
- [ ] B87 **Mensagens de recusa do B24 não conferidas no aparelho** (2026-12-23): o app estava deslogado. Conferir, com
      o vendedor do terminal, resultados, caixa, fechamento e pagamento de prêmio.
- [ ] B77 **`docs/`, `scripts/`, `tests/` e `app/migrations/` são servidos pelo Apache** (B01, 2026-12-23): a
      raiz do projeto é a raiz web, e os `.md` e as migrations abrem sem login (200), com a regra de premiação.
      `docs/generated/` já responde 403. Bloquear as outras pastas no `.htaccess` da raiz ou no Dockerfile.

- [ ] B88 **Jogo composto sem a modalidade base quebra a venda com erro técnico** (2026-12-23): vender `MC`
      sem modalidade de Centena cadastrada viola `mov_jb_sort_palpite.modalidade_id` (NOT NULL). Visto no
      banco `teste`. Recusar com mensagem, ou exigir as bases ao cadastrar o composto.

- [ ] B89 **Instantâneos decididos em 2026-12-24 sem ensaio no aparelho:** área desligada e janela de
      horário (mensagens legíveis no app, `INST` some da Home) não testadas por falta de login de
      vendedor de teste. Pule reduzida (B21) recusada em 2026-12-24: só o comprovante completo.
- [ ] B90 **Aposta de centavos com base de prêmio zero** (2026-12-24): R$ 0,02 do 1º ao 5º "por todos" grava
      `valor_palpites` 0,00 e nunca paga. No rateio entre extrações já é recusada; na venda comum e no
      formato antigo do app ainda passa quando a modalidade não tem mínimo. Decidir se recusa sempre.

## Verificação mecânica

- [ ] B85 **Telas de cadastro ainda formatam dinheiro com float** (resto do B35, 2026-12-23): `AreaLimiteList`,
      `ModalidadeList`, `ParametrosList`, `VendedorList`, `ExtracaoDescargaList` e as listas e o formulário de
      modalidade de quininha, seninha, lotinha e instantânea. Só exibem ou comparam com zero. Trocar por `Dinheiro` e incluir em
      `tests/dinheiro-sem-float.test.php`.
- [ ] B78 **Telas e serviços abaixo de 90% de cobertura** (B43, 2026-12-23): 39 arquivos nossos em
      `tests/coverage-fora-do-alvo.php`, com o percentual medido. Os piores são `AreaForm`,
      `LotinhaModalidadeForm`, as telas `*Extracao*` de loteria e `TerminalRestService`. A cada lote
      coberto, mover o arquivo para `tests/coverage-targets.php`.
- [ ] B79 **A CI não testa a migration, só o retrato** (B36, 2026-12-23): o banco da CI vem de
      `docs/generated/schema.sql`. Migration nova sem `scripts/exportar-schema.sh` passa na CI com a trigger
      antiga; quem pega é o `composer check` local, que compara o retrato com o banco `teste`.
- [ ] B80 **Workflow ainda não executado no GitHub** (B36, 2026-12-23): os mesmos passos passaram em contêineres
      com checkout limpo. Conferir a primeira execução depois do push e exigir o check na proteção do `main`.
- [ ] B81 **Estatística vazia: falta conferir Lotinha, Quininha e Seninha** (2026-12-24). No Jogo do Bicho está
      resolvido (`2026-12-24_apuracao_*`): o terno não roda sem aposta, e a função de apuração não usa nested
      loop. As funções `..._lotinha` e `..._qui_sen` não foram medidas nesse estado. O seed ainda mantém
      8 bilhetes + `ANALYZE`; ver se dá para retirar.
- [ ] B83 **Recusas de corrida não conferidas no aparelho** (B70/B67/B71, 2026-12-23): o backend foi testado por
      REST e pelo painel. Falta conferir no app, com um vendedor do próprio terminal, que o sorteio com
      resultado lançado some da lista e que as recusas de venda e de pagamento aparecem legíveis.

## Docs e código divergentes

- [ ] [B45](active/2026-12-22-dt-repositorio.md) `.claude/skills/` duplica as skills `reversa-*` de `.agents/skills/` e não tem a
      `adianti-expert`. Escolher uma fonte só.

## Decisões pendentes do negócio

Iguais ao legado, mas suspeitos ([auditoria](../references/auditoria-paridade-2026-12-06.md)).
Não mudam sem resposta do negócio.

- [ ] B82 **Excluir extração que não é JB não apaga nada e não dá erro** (B39, 2026-12-23):
      `func_trg_cad_extracao_validacao` devolve `NEW` (NULL no DELETE) quando `filtro_banca <> 1`, igual ao
      legado. A loteria deve poder ser excluída, ou o painel deve recusar com mensagem? A trigger não mudou.

## Limpeza de repo

- [ ] [B49](active/2026-12-22-dt-repositorio.md) Configs sobra do template: `unit_a.php`, `unit_b.php`, `sample.php`, `unit_database.php`
      e `app/database/*.db`.
- [ ] [B50](active/2026-12-22-dt-repositorio.md) Scripts manuais na raiz: `test-login-api.php`, `test-vendasjb-api.php` — virar teste ou
      `scripts/`.
- [ ] [B51](active/2026-12-22-dt-repositorio.md) `.idea/` versionado.
- [ ] [B52](active/2026-12-22-dt-limpeza-banco.md) **`cad_extracao.limite_palpite` e `cfg_parametros.limite_extracao` sem leitor:** nenhuma
      trigger (`applications`, `jb`) nem serviço lê; no legado só a tela da extração grava
      (`extracao-update.component.html:255-258`). Migration para apagar as colunas e tirar
      `limite_extracao` do `ParametrosSistemaForm` e o campo comentado do `ExtracaoForm`.

## TODOs de produto

- [ ] [B54](active/2026-12-22-dt-circulares.md) **Circulares/avisos ao vendedor** (o legado `CircularActivity` mostrava `{titulo, mensagem}`
  depois do login). Adiado em 2026-11-30 até o negócio confirmar o uso: nem o `jb` nem o allsystem
  têm tabela de circular. Se voltar: `cad_circular` (título, mensagem, vigência, área opcional) +
  leitura por usuário, CRUD no painel e endpoints `pendentes`/`marcarLida`.
- [ ] [B68](active/2026-12-22-dt-desempenho.md) **Vendas do mesmo vendedor entram em fila até o commit (B1/CR-01).** A trava
      `pg_advisory_xact_lock(70003, vendedor_id)` é pega depois do lock do fechamento e antes das
      validações (a releitura da chave e as regras valem para o estado já confirmado) e segurada até o
      commit, junto com a gravação dos itens e a trigger do instantâneo. Terminais do mesmo vendedor
      vendem em fila. Se virar gargalo: contador por vendedor e dia (tabela com `UPDATE ... RETURNING`)
      ou coluna única `(vendedor_id, dia, bilhete_numero)` com retry. Não há unicidade no banco para o
      número (só a trava garante); bilhetes antigos podem ter número repetido.
- [ ] [B69](active/2026-12-22-dt-desempenho.md) **`MovJbSortPalpite` ainda usa `IDPOLICY = max` (B1/CR-01).** A trigger grava
      `mov_jb_sort_palpite` pela sequência; o model só é usado em leitura/testes. Trocar para `serial`
      se algum código passar a gravar por ele.
- [ ] B92 **Permissões de reimprimir bilhete premiado sem campo no painel** (achado do B06). `PosVenda` exige
      `pode_reimprimir_sort_pago` e `pode_reimprimir_sort_naopg`, que nascem `'N'` e só mudam por SQL: nenhum
      vendedor criado pelo painel reimprime bilhete premiado. `pode_reimprimir_outro` e as duas `_outro` também não
      têm campo (só vão no login do app). O legado edita `sort_pago`, `sort_pago_outro` e `outro` no diálogo
      "Avançado". Definir com o negócio quais entram em `VendedorForm` e quem pode mudá-las.
- [ ] B93 **Ações do painel sem token CSRF** (2026-12-26, revisão da dt-financeiro). Pagar prêmio, reabrir dia, cancelar
      e corrigir resultado aceitam qualquer requisição com a sessão do usuário; só os formulários de perfil usam
      `enableCSRFProtection`. Definir uma proteção única para o painel, não tela a tela.
- [ ] B94 **Pagamento e reabertura não testados no aparelho** (2026-12-26). `AGUARDANDO ENCERRAMENTO` e o aviso de dia
      reaberto só têm teste Jest; o app não estava instalado no aparelho conectado. Conferir na próxima homologação.
- [ ] B95 **Publicar a coleta com `coleta_data_inicio` preenchida** (era o item (e) do B64). Vazia, o saldo soma todo o
      histórico de vendas (decisão mantida em 2026-12-26). Preencher em Parâmetros do Sistema antes de liberar o módulo.
- [ ] B96 **Pix InfinitePay sem venda real** (2026-12-26). Em 2026-12-26 um link real de R$ 1,00 foi criado só com o handle:
      `/links` devolve o campo `url`, o checkout abre e `payment_check` nega transação inventada. O link leva nome e
      telefone do vendedor e e-mail da banca, e o checkout já abre nas formas de pagamento. Mas, ao pedir o Pix, a InfinitePay
      mandou um **código por WhatsApp ao telefone informado** (visto no aparelho, na primeira venda): conferir se pede a cada
      venda, porque o vendedor precisaria digitá-lo todas as vezes. Antes de desbloquear o Pix: configurar o endereço HTTPS deste backend, fazer
      uma venda de R$ 1,00 com estorno, conferir o formato do webhook, se webhook e volta do checkout trazem o mesmo
      `transaction_nsu` (se não, a venda gera um falso "Pago de novo") e se a emissão responde em menos de 1 s. Confirmar com a InfinitePay se os termos aceitam apostas.
- [ ] B97 **Pagamento sem aviso não é descoberto** (2026-12-26). O `payment_check` exige dados que só chegam no webhook ou
      na volta do checkout. Se os dois falharem, o Pix pago fica como "Aguardando ou expirada" em Cobranças Pix, e a
      conferência é manual, no app da InfinitePay.
