# Configuração por ambiente e rotação de segredos

`app/config/application.php` lê o ambiente do processo. No Docker local ele vem de `.env`
(fora do git; modelo em `.env.example`), pelo `env_file` do `docker-compose.yml`.

| Variável | Obrigatória | Efeito |
|---|---|---|
| `APP_ENV` | não | `development` ou `test`. Qualquer outro valor, ou ausência, vale **produção** |
| `APP_SEED` | sim | Chave HMAC (`general.seed`). Sem ela o sistema não inicia |
| `REST_KEY` | sim | Basic auth legado do `rest.php` (`general.rest_key`). Sem ela o sistema não inicia |
| `CORS_ALLOWED_ORIGINS` | não | Origens web separadas por vírgula. Em produção, vazio = nenhuma e `*` é ignorado |
| `SITE_DATABASE_PASS` | não | Senha do papel `zooloo_site`, usado só por `site.php`. **Segredo.** Sem ela, o site responde 500; painel e app não mudam |
| `SITE_DATABASE_USER` | não | Troca o papel do site; padrão `zooloo_site`. Nunca usar o dono do banco |
| `SITE_JWT_SECRET` | não | Assina a sessão do site e os códigos de e-mail. **Segredo**, 32 caracteres ou mais, diferente de `APP_SEED`. Sem ela, conta e sessão respondem 500. Trocar o valor encerra todos os acessos de 15 minutos e invalida os códigos pendentes e as pausas guardadas de contas excluídas |
| `SITE_EMAIL_REMETENTE`, `SITE_SMTP_HOST` | não | Remetente e servidor de e-mail do site. Sem eles, o cadastro grava a conta, mas o código não chega (`email_falhou` em `site.auditoria`) |
| `SITE_SMTP_PORT`, `SITE_SMTP_USER`, `SITE_SMTP_PASS` | não | Porta (padrão 587) e acesso ao SMTP. Com usuário, TLS é obrigatório. A senha é **segredo** |
| `SITE_VAPID_PUBLICA`, `SITE_VAPID_PRIVADA` | não | Par de chaves dos avisos por push. A privada é **segredo**. Sem as três variáveis, o site esconde os avisos. Trocar o par invalida todas as inscrições |
| `SITE_VAPID_CONTATO` | não | `mailto:` ou endereço `https` de quem opera o site; os serviços de push o usam para avisar de problema |
| `SITE_INFINITEPAY_HANDLE` | não | InfiniteTag que recebe os depósitos do site, sem `$`. Conta separada da banca. Sem ela, o depósito fica fechado |
| `SITE_INFINITEPAY_API_KEY` | não | Opcional. Chave `inchk_...` dessa conta. **Segredo.** Sem ela o link não vence nem fica restrito a um pagamento; o repetido vai para estorno |
| `SITE_INFINITEPAY_URL_AVISO` | não | Endereço HTTPS completo de `site-pix.php`. Obrigatório fora de `development` e `test` |
| `SITE_URL_PUBLICA` | não | Endereço HTTPS do site público, para onde a pessoa volta depois de pagar |
| `INFINITEPAY_HANDLE` | não | InfiniteTag da banca, sem `$`. Sem ela, ou sem a URL pública, o Pix não aparece no app |
| `INFINITEPAY_API_KEY` | não | Opcional. Chave `inchk_...` da InfinitePay. **Segredo**: só no servidor. Sem ela o link é criado só com o handle, mas não expira na InfinitePay nem é de pagamento único |
| `INFINITEPAY_URL_PUBLICA` | não | Endereço HTTPS deste backend, sem `pix.php`. A InfinitePay avisa em `<url>/pix.php` |

| | Produção | `development` / `test` |
|---|---|---|
| `debug` | `0` (REST responde `Erro interno`; `display_errors` desligado) | `1` |
| CORS sem lista | nenhuma origem | todas |
| Segredo ausente | 500 sem corpo; o motivo vai para o log | idem |

O app nativo não usa CORS. O painel é da mesma origem e também não precisa entrar na lista.

## Primeira subida

1. `cp .env.example .env`, com `APP_ENV=development` na máquina local.
2. Gerar cada segredo com `openssl rand -hex 32`. Um valor diferente por ambiente.
3. `docker compose up -d`. Mudou o `.env` depois: `docker compose up -d --force-recreate --no-deps www php`
   (os dois leem o arquivo; `restart` não o relê).

A raiz do projeto é a raiz web. O `.htaccess` da raiz responde 404 para `.env`, `.git` e outros
arquivos ocultos. **Só vale no Apache com `AllowOverride All`.** Em nginx, repetir a regra ou deixar o
arquivo de ambiente fora da raiz web. Conferir depois de publicar: `curl -i https://<host>/.env` e
`/.git/HEAD` devem dar 404.

O usuário do servidor web precisa gravar em `app/output` (PDF e exportações) e em `tmp`. Sem escrita em
`tmp/ratelimit`, o limite de tentativas de login usa uma pasta própria no diretório temporário do sistema; se nem
essa grava, o login do app para (503) e o log do PHP recebe `AuthRateLimiter: ...`.

## Cookie de sessão fora da URL

O PHP da imagem e o da homologação (alwaysdata) rodam com `request_order` vazio e `variables_order = EGPCS`; nesse caso
`$_REQUEST` inclui os cookies, e o Adianti copia `$_REQUEST` para a URL das telas. O `init.php` remonta `$_REQUEST` só com
GET e POST, então a proteção vai com o código e não depende do `php.ini`. Código novo que precise de cookie lê `$_COOKIE`.

**Homologação:** conferido em 2026-12-28, ainda com a versão antiga: o login devolve `PHPSESSID_template` na URL. Falta publicar o
`init.php`. Opcional, como segunda barreira: `request_order = "GP"` na configuração de PHP do site, no painel do alwaysdata.
Conferir depois; o comando não deve mostrar nada:

```bash
curl -s -H 'Cookie: PHPSESSID_template=sonda' 'https://zooloo.alwaysdata.net/index.php?class=LoginForm' | grep PHPSESSID
```

Os logs de acesso anteriores à publicação podem conter identificadores de sessão. Depois de publicar, encerrar as sessões
abertas do painel (apagar os arquivos de sessão do PHP; todos entram de novo).

## Site público

`site.php` entra no banco com o papel `zooloo_site`, criado sem senha pela migration. Definir a mesma senha
(`openssl rand -hex 32`) em `SITE_DATABASE_PASS` e no banco, com `ALTER ROLE zooloo_site PASSWORD '...'`, e recriar os
containers. Contrato: [api-contract-site.md](../references/api-contract-site.md).

Em desenvolvimento, uma caixa de teste local recebe os códigos, sem enviar nada para fora:
`docker run --rm --name site-email --network <rede do compose> -p 127.0.0.1:8025:8025 axllent/mailpit`, com
`SITE_SMTP_HOST=site-email`, `SITE_SMTP_PORT=1025` e qualquer remetente. As mensagens aparecem em `http://localhost:8025`.

**Avisos por push.** Gerar um par por ambiente e copiar para o `.env`:
`php -r 'require "vendor/autoload.php"; print_r(Minishlink\WebPush\VAPID::createVapidKeys());'`. Depois de recriar os containers e
ligar "Segurança da conta" em Conta › Avisos, `php scripts/enviar-push-teste.php <usuário>` envia um aviso de teste. O servidor
precisa de saída HTTPS para os serviços de push da lista de `EnvioPush` ([ADR-004](adr/ADR-004-push-do-site.md)).

**Carteira.** O depósito nasce fechado. Para abrir:

1. No aplicativo da InfinitePay, ligar "Habilitar checkout integrado" na conta que vai receber. Preencher
   `SITE_INFINITEPAY_HANDLE`, `SITE_INFINITEPAY_URL_AVISO` e `SITE_URL_PUBLICA` e recriar os containers. `site-pix.php` precisa
   responder pela internet em HTTPS: é por ele que o crédito entra quando a pessoa fecha a página depois de pagar. Com
   `SITE_INFINITEPAY_API_KEY`, o link vence e só aceita um pagamento; sem ela, um link antigo ainda pode ser pago e é creditado.
2. Agendar `php scripts/conferir-carteira.php` a cada 5 minutos (ver Tarefas agendadas). Ele tenta de novo os pagamentos avisados e não confirmados e sai
   com 1 se saldo e lançamentos não baterem. No fechamento do dia, passar o arquivo com as transações estornadas ou contestadas no
   aplicativo: a API da InfinitePay não informa estorno. Pagamento que aparece no aplicativo e não aqui (aviso perdido e pessoa
   que não voltou ao site) entra por um segundo arquivo, com `order_nsu transaction_nsu slug` em cada linha.
3. Em Site › Parâmetros do site, com o perfil Master, ligar Depósitos abertos e Site aberto.
4. Fazer um depósito real de R$ 10,00, um saque e o estorno.

Para o site aceitar apostas:

1. No painel, dar cotações, limites e extrações à área SITE. A migration já cria a área, o gerente, o vendedor (comissão 0) e o
   terminal SITE e grava o vendedor em `aposta_vendedor`. Para fechar todos os jogos, desativar o vendedor SITE; não trocar o parâmetro.
2. Agendar `php scripts/apurar-site.php` a cada minuto (ver Tarefas agendadas). Ele credita os prêmios e envia os avisos de resultado; sai com 1 se algum
   sorteio falhar. Sorteio encerrado e não apurado aparece como pendência em `conferir-carteira.php`.
3. Ligar cada loteria em Site › Parâmetros do site. O Jogo do Bicho não tem parâmetro: só
   aceita aposta com `APP_ENV=test`.

Para abrir a comunidade do site:

1. Agendar `php scripts/fechar-ranking.php` a cada minuto (ver Tarefas agendadas). Ele pontua os palpites, fecha a semana na segunda-feira às 12h, premia e
   avisa de brinde a vencer. Sai com 1 se algo falhar.
2. Em Site › Parâmetros, escolher o prêmio de cada posição e ligar Comunidade aberta. Prêmio em créditos vira saldo que pode ser sacado, e só o
   Master o define. Brinde só pode ser escolhido e usado com `APP_ENV=test`, porque é aposta do
   Jogo do Bicho. Vale para a semana o que estiver ali na segunda-feira às 12h, mesmo que ela espere resultado.
3. Toda segunda-feira, olhar Site › Ranking da semana: prêmio de contas iguais espera ali, e a semana com sorteio sem resultado não fecha sozinha.

**Tarefas agendadas.** No Docker Compose, o serviço `agendador` roda as três: `docker compose up -d agendador`, e
`docker logs applications_agendador` mostra cada execução. Para conferir com os arquivos do aplicativo da InfinitePay,
`docker compose exec agendador php scripts/conferir-carteira.php estornados.txt recebidos.txt`. Em hospedagem sem Compose, cadastrar as
três no agendador dela, com os mesmos intervalos e as mesmas variáveis de ambiente. Nunca nos dois lugares para o mesmo banco.

**Publicar uma migration.** Antes de publicar o código, com as variáveis do `psql` do banco de destino e as ferramentas do PostgreSQL na
mesma versão do servidor ou mais nova:
`PGDATABASE=<banco> bash scripts/publicar-migration.sh <pasta fora da raiz web> app/migrations/2027-01-02_site_comunidade.sql` e,
depois, o mesmo com `2027-01-03_sorteio_com_palpite.sql`. O script guarda
uma cópia, confere que ela abre e só então aplica; no primeiro erro, para. A cópia tem dados pessoais: apagar quando não precisar mais.

**Contato do suporte.** Preencher e-mail e telefone em Site › Parâmetros: aparecem na tela Suporte, aberta a quem não consegue entrar.

**Saúde.** Site › Saúde mostra as três tarefas, as diferenças da carteira, os erros por hora (da API e das telas do site) e o tempo das telas, e se renova a cada
minuto. Apuração parada vira alerta em até 5 minutos; conferência e ranking, em 15. O alerta aparece em
qualquer tela do painel, para Master e Administrador, e cada alerta novo põe um aviso no sino do Master. Fora do painel ninguém é
chamado. A conferência mostrada é a da última execução da tarefa.
`conferir-carteira.php` também apaga medições e erros com mais de 30 dias.

**Ajuste de saldo**, só para corrigir erro comprovado: em Site › Usuários, abrir a pessoa e Pedir ajuste de saldo, com motivo e
evidência. Outro operador aprova em Ajustes de saldo; quem pediu não pode, nem sendo Master.

Os parâmetros abaixo mudam em Site › Parâmetros do site, e cada mudança fica na auditoria.

| Parâmetro (`site.parametro`) | Padrão | O que limita |
|---|---|---|
| `deposito_minimo`, `deposito_maximo`, `deposito_dia` | 1000, 50000, 100000 | Depósito, em centavos; o último soma o dia, por pessoa |
| `saque_minimo`, `saque_dia` | 2000, 100000 | Saque, em centavos |
| `saque_prazo_dias` | 1 | Dias úteis até pagar; não conhece feriado |

**Pagar um saque**, em Site › Carteira do site: Assumir pagamento, fazer o Pix no banco conferindo se o titular da chave é a
pessoa, e Registrar Pix feito com o identificador do comprovante. Titular diferente: não pagar e Recusar saque. Chave Pix é dado
pessoal: não copiar para chamado nem log.

**Estornar um depósito:** Abrir estorno separa o valor do saldo; depois do estorno no aplicativo da InfinitePay, Registrar estorno
feito. Pagamento repetido ou com valor diferente entra sozinho em Depósitos a estornar.

O limite de tentativas usa `REMOTE_ADDR`. Com proxy na frente do servidor, todas as pessoas teriam o mesmo endereço: antes de
publicar assim, incluir em `SiteLimite::endereco()` a lista explícita de proxies aceitos.

## Pix (InfinitePay)

1. No app da InfinitePay, ligar "Habilitar checkout integrado" e gerar a chave.
2. Preencher as três variáveis e recriar os containers. `pix.php` precisa responder pela internet em HTTPS.
3. Agendar `php cmd.php "class=CobrancaPix&method=reprocessar&static=1"` a cada minuto. Emite o bilhete pago que falhou por
   erro técnico; sem o agendamento, isso só acontece na consulta do app ou no fechamento do dia.
4. Fazer uma venda real de R$ 1,00 e o estorno. Só depois desbloquear o Pix em Configurações › Meios de pagamento.

## Quem lê o seed

| Leitor | Efeito de trocar |
|---|---|
| `ApplicationAuthenticationRestService` (JWT do app) | Todos os access e refresh caem; cada operador entra de novo |
| `SystemRequestPasswordResetForm` / `SystemPasswordResetForm` | Links de redefinição já enviados deixam de valer |
| `ApplicationAuthenticationService` | Tokens internos do painel deixam de valer |
| `SystemDriveList`, `SystemMessageFormView`, upload, busca e seek do Adianti | Links e telas já abertos falham até recarregar |

Senhas não dependem do seed. `rest_key` só é lida em `rest.php` e não tem consumidor conhecido.

## Rotação

Os valores antigos (`seed` e `rest_key` versionados até 2026-12-22) estão no histórico do git e
devem ser tratados como públicos: **nunca reutilizar**. Responsável: quem administra o ambiente.

1. Escolher horário sem venda e avisar os vendedores: todos vão precisar entrar de novo, **com rede**.
   Aparelho sem rede continua abrindo com o token antigo e só descobre ao reconectar.
2. Guardar o valor atual no cofre de senhas, gerar os novos e gravá-los no ambiente.
3. Recriar todos os processos que leem os segredos (no compose, `www` e `php`).
4. Conferir: login novo funciona; token emitido antes recebe 401 `Token inválido`; Basic com a chave
   antiga recebe 401 `Authorization error`. Não copiar token nem chave para chamado ou log.
5. **Recuperação:** se o sistema não subir (variável ausente ou truncada), corrigir o ambiente e
   recriar. Voltar ao segredo anterior só se ele não tiver vazado; os tokens novos caem de novo.
   Venda pendente fica no aparelho e sobrevive ao novo login.

As telas de diagnóstico do painel (`phpinfo`) não mostram variáveis de ambiente.

Não há aceite simultâneo de duas chaves: a troca derruba todas as sessões de uma vez, de propósito.

## Auditoria de sessão

`refresh`, `refresh_reuso`, `refresh_recusado_terminal` e `logout_all` geram uma linha `[auth] {json}` no
log de erros do PHP, com `user_id`, `terminal_id`, `ip` (da conexão) e `encaminhado_por` (`X-Forwarded-For`, que o cliente
pode forjar), sem token nem `jti`. Quando e por que cada token
foi revogado está em `mob_auth_token` (`revoked_at`, `revoked_reason`).
