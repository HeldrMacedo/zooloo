# ARCHITECTURE.md — Zooloo

## Stack

| Componente | Tecnologia |
|---|---|
| Framework | Adianti Framework 8.1 (`lib/VERSION`), tema Bootstrap 5 (`adminbs5`) |
| Linguagem | PHP 8.2 |
| Banco | PostgreSQL 15 |
| Auth REST | JWT HS256 (`firebase/php-jwt`) |
| PDF | DomPDF + Adianti PDF Designer |
| Ambiente | Docker Compose |

Containers: `applications_www` (Apache/PHP, portas 80/443/8000), `applications_db`
(Postgres, 5432), `zooloo-php-1` (PHP CLI).

## Bancos e conexões

Conexões Adianti em `app/config/`. `permission.php`, `communication.php` e `log.php` apontam
para o mesmo Postgres; o nome do banco vem de `DATABASE_NAME`, senão `teste` quando
`APP_ENV=test`, senão `applications`.

| Banco | Uso |
|---|---|
| `applications` | banco de dev do zooloo (negócio + tabelas `system_*` do Adianti) |
| `teste` | testes automatizados (`tests/bootstrap.php` define `APP_ENV=test`) |
| `jb` | banco do legado allsystem — **só referência** de schema/dados; nenhum código usa |

`permission_test.php` e `teste.php` são configs fixas no banco `teste`. As conexões e os bancos SQLite do
template Adianti (`unit_a`, `unit_b`, `sample`, `unit_database`) foram removidos; `tests/repositorio.test.php`
recusa conexão citada no código sem config.

Toda transação de negócio usa `TTransaction::open('permission')`.

## Pastas

```
app/
  config/            conexões e application.php (tema, CORS, rate limit; segredos e ambiente por variável)
  control/           telas (TPage) por assunto: area/, extracao/, modalidade/, vendedor/,
                     terminal/, resultado/, premiacao/, descarrego/, relatorio/, lotinha/,
                     quininha/, seninha/, ... (admin/, communication/, log/ = Adianti)
  model/entities/    Active Records do negócio (TRecord)
  model/admin/       models do Adianti (usuários, grupos)
  service/auth/      ApplicationAuthenticationRestService (JWT), AuthRateLimiter
  service/rest/      serviços REST de negócio, expostos por rest.php
  service/{cli,jobs,log,system}/
  migrations/        SQL versionado; lista e onde já foi aplicada em docs/references/schema-banco.md
  view/
rest.php             roteador REST (Classe::metodo)
site-pix.php         aviso de pagamento da InfinitePay para os depósitos do site (service/site/Deposito.php)
site.php             porta do site público: allowlist, conexão (`site`) e schema próprios (service/site/)
menu.xml             menu do painel — fonte da verdade da navegação (não copie para docs)
tests/               harness próprio; *.test.php rodam no composer test
tests/integration/   testes com Adianti real + banco `teste` (composer test:integration)
tools/phpstan/       análise estática (composer stan)
```

## Testes

- **Unitários** (`tests/*.test.php`, `composer test`): mocks das classes Adianti, sem banco.
- **Integração** (`tests/integration/*.test.php`, `composer test:integration`): Adianti real e
  banco `teste` (nunca `applications`). Helpers `fx_*` em `tests/integration/fixtures.php`; cada
  teste cria os próprios dados e limpa no `finally`. É aqui que triggers e SQL são testados. O runner
  trava o banco (uma suíte por vez) e desfaz o que uma execução interrompida deixou: apaga pelo nome de
  fixture (`TESTE-*`, `EG-*`, login `eg_*`...; não use em dado que deva ficar) e restaura as tabelas
  copiadas em `suite_originais`. Teste que altera outra tabela do banco entra em `FX_ORIGINAIS` ou
  `FX_SEM_NOME` (`fixtures.php`). Hora fixa: `fx_com_relogio`.
- **Cobertura** (`composer coverage`, usa pcov do `Dockerfile`): roda as duas suítes e exige
  ≥ 90% de linhas em cada arquivo de `tests/coverage-targets.php`. Código de regra de negócio
  criado/alterado entra nessa lista. Tela ou serviço fora dela precisa de motivo em
  `tests/coverage-fora-do-alvo.php`. Triggers PL/pgSQL não são medidas — cubra com integração.
- **Análise estática** (`composer stan`): PHPStan em `tools/phpstan/` (fora do `vendor/` versionado; o
  próprio script instala). `regras.neon` cobre serviços e regras no nível 5; `app.neon`, o resto do
  código próprio no nível 0. Sem baseline: erro novo derruba o check.
- `composer check` = lint + stan + coverage + docs:check. É o que o GitHub Actions roda em cada PR
  (`.github/workflows/check.yml`), num banco criado do zero por `scripts/criar-banco-teste.sh`
  (`schema.sql` + `tests/integration/seed.sql`, dados fictícios).

## Padrões Adianti

```php
class XxxForm extends TPage {          // formulário
    public function __construct() {
        parent::__construct();
        parent::setTargetContainer('adianti_right_panel');
        $this->form = new BootstrapFormBuilder('form_xxx');
    }
    public static function onSave($param) { /* TTransaction::open('permission'); */ }
    public static function onEdit($param) { }
    public static function onDelete($param) { }
}

class XxxList extends TPage {          // listagem
    public function __construct() {
        parent::__construct();
        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
    }
    public static function onReload($param) { /* TTransaction + TFilter */ }
}

class Xxx extends TRecord {            // model
    const TABLENAME  = 'cad_xxx';
    const PRIMARYKEY = 'xxx_id';
    const IDPOLICY   = 'serial';       // ou 'max'
}
```

### Tela nova (checklist)

- Cadastrar a classe em `system_program` (inclusive forms/janelas abertos por botão) e ligar aos
  grupos `Master` (1) e `Administrador` (6) — `SystemGroup::MASTER_GROUP_ID`/`ADMIN_GROUP_ID`.
  Tela do framework ou de configuração crítica: só no Master. Classe fora de `system_program` =
  "Permission denied" para todo mundo. O teste `tests/integration/perfis-acesso.test.php` cobra
  que toda ação do `menu.xml` esteja nos grupos certos.
- Tela que o Gerente (4) também abre: incluir na lista do grupo 4 da migration de perfis e em
  `PA_GERENTE` do teste. Se mostra dados por área ou vendedor, aplicar `EscopoAcesso` na consulta,
  nos combos e em todo método que recebe id (detalhes em `docs/design-docs/permissoes.md`). Se é só
  consulta para o gerente, incluir em `EscopoAcesso::SOMENTE_LEITURA_GERENTE`.
- Coluna nova em `cfg_parametros`: decidir a tela (`ParametrosForm::CAMPOS`, dado da banca, ou
  `ParametrosSistemaForm::CAMPOS`, o resto).
- Perfis, escopo do gerente e como criar um perfil novo: `docs/design-docs/permissoes.md`.

## REST

`rest.php` chama `Classe::metodo`. `login`, `refreshToken` e `AppVersaoRestService::info` são
públicos; o resto exige `Authorization: Bearer <jwt>` (ou Basic com `rest_key`, legado). Só roda
o par classe/método listado em `RestEndpoints::MAPA` (`app/service/rest/RestEndpoints.php`);
o resto é 404. Resposta:
`{ "status": "success"|"error", "data": ... }`. Detalhes em `docs/references/api-contract.md`.

## Onde mora a regra de negócio

A maior parte do cálculo (criação de sorteios, ganhadores, prêmios) está em **triggers
PostgreSQL** — explicação em `docs/references/schema-banco.md`, código em `docs/generated/schema.sql`.
