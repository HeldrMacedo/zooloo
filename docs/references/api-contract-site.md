# Contrato do site público

Porta `site.php`, separada de `rest.php`. Consumidor: `../site-zooloo`, que guarda uma cópia do
[catálogo gerado](../generated/catalogo-site.json) e recusa chamada fora dele.

`POST` com JSON: `{ "class": "...", "method": "...", ... }`. Outro verbo responde 405. Envelope igual ao de
[rest.php](api-contract.md): `{ "status": "success"|"error", "data": ... }`. Toda resposta sai com `Cache-Control: no-store`.
Sem CORS: site e API ficam na mesma origem.

| HTTP | Quando | `data` |
|---|---|---|
| 401 | Sem sessão, sessão encerrada ou chamada de outra origem | Mensagem para a pessoa |
| 403 | Classe ou método fora de `SiteEndpoints::MAPA` | `Endpoint não permitido` |
| 422 | Regra de negócio (`BusinessException`) | Mensagem para a pessoa |
| 429 | Limite de tentativas | Mensagem para a pessoa |
| 500 | Erro técnico | `Erro interno. Código: xxxxxxxx`; o detalhe fica no log do PHP, com o mesmo código |

## Endpoints

| Endpoint | Sessão | Resposta |
|---|---|---|
| `SiteStatusRestService::info` | Não | `hora` (ISO 8601, São Paulo), `versao_minima` (inteiro), `aberto` (booleano) |

`aberto` e `versao_minima` vêm de `site.parametro` (`site_aberto`, `versao_minima`). O site nasce fechado.

## Sessão

- Acesso: JWT de 15 minutos em `Authorization: Bearer`, com segredo próprio (`SITE_JWT_SECRET`) e `aud = site`. Vem no corpo, em
  `acesso`; o site o guarda só em memória. A cada chamada o servidor confere se a sessão ainda existe.
- Refresh: 30 dias, no cookie `site_refresh` (`HttpOnly; Secure; SameSite=Strict`), nunca no corpo. Com `APP_ENV` `development` ou
  `test`, sai sem `Secure`, porque o WebKit o recusa em `http://localhost`.
- Entrar de novo no mesmo navegador encerra a sessão anterior dele.
- `renovar` troca o refresh. Um refresh já trocado que volta derruba a sessão inteira, então o site precisa de uma renovação por
  vez, inclusive entre abas. Exceção: até 10 segundos depois da troca ele ainda vale, para quem recarregou a página antes de
  receber o novo. Nesse caso sai outro refresh, e o que se perdeu é aposentado: só um fica vivo por sessão.
- `entrar`, `confirmarEmail`, `renovar` e `sair` exigem `Origin` igual ao `Host` e, fora de `development` e `test`, em `https`.

## Conta (`SiteContaRestService`)

**Sessão** (em "Resposta") é `{ acesso, usuario, expira_em_segundos }`; `usuario` é o **perfil**: `login`, `email`, `nome`, `telefone`,
`nascimento`, `verificacao` (`pendente`, `aprovada`, `recusada`), `pausada` (booleano ou nulo) e `pausada_ate` (nulo na pausa por
tempo indeterminado).

| Método | Sessão | Envia | Resposta |
|---|---|---|---|
| `cadastrar` | Não | `nome`, `email`, `telefone` (opcional), `login`, `nascimento` (`AAAA-MM-DD`), `senha`, `aceite: true` | `login` e `email` mascarado; o código vai por e-mail |
| `confirmarEmail` | Não | `login`, `codigo` | Sessão |
| `reenviarCodigo` | Não | `login` | `enviado: true`, sempre |
| `entrar` | Não | `login`, `senha` | Sessão; ou `{ confirmar: true, login, email }` se falta confirmar o e-mail |
| `renovar` | Cookie | | Sessão, sem `usuario` |
| `sair` | Cookie | | `saiu: true` |
| `recuperarSenha` | Não | `email` | `enviado: true`, igual com ou sem conta |
| `redefinirSenha` | Não | `email`, `codigo`, `senha` | `trocada: true`; encerra todas as sessões |
| `sairDeTodos` | Sim | | `saiu: true` |
| `me` | Sim | | Perfil |
| `atualizar` | Sim | `nome`, `telefone` | Perfil |
| `trocarSenha` | Sim | `senha` (atual), `nova` | `trocada: true`; encerra as outras sessões |
| `pausar` | Sim | `periodo`: `1`, `7`, `30`, `90`, `180` ou `indeterminada` (texto) | Perfil. Nunca encurta uma pausa em curso |
| `exportar` | Sim | | `conta`, `sessoes`, `avisos_ligados`, `avisos`, `historico` |
| `excluir` | Sim | `senha` | `excluida: true`; apaga os dados pessoais. Durante uma pausa, o mesmo e-mail não abre outra conta até ela acabar |

Código: 6 dígitos, 15 minutos, 5 tentativas, um por finalidade, reenvio a cada 60 segundos, até 20 tentativas por
conta em 24 horas, somando reenvios e endereços. Cadastro não confirmado libera o e-mail em 15 minutos e o usuário em 24
horas. O e-mail sai depois da resposta: ela não informa se o envio falhou.

Com o site fechado, `cadastrar` responde 422; as contas existentes continuam entrando, para consultar e sacar.

| Limite | Por | Máximo |
|---|---|---|
| Entrada | conta e endereço; conta; endereço | 5; 30; 50 em 15 minutos; entrar zera os dois primeiros |
| Conferir código | endereço | 30 em 15 minutos |
| Cadastrar, reenviar, recuperar | endereço | 10 por hora |
| Senha atual errada | conta | 5 em 15 minutos |
| Exportar | conta | 5 por hora |

Depósito e aposta passam por `SiteConta::exigirLiberada`: site aberto, e-mail confirmado, identidade aprovada e sem pausa. Extrato e saque, não.

## Avisos (`SiteNotificacaoRestService`)

Todos exigem sessão. Tipos: `resultado`, `brinde` e `seguranca`. A escolha vale para a sessão deste aparelho e acaba com ela.
**Situação** é `{ chave, tipos }`: a chave pública VAPID, nula quando o servidor não envia avisos, e os tipos ligados aqui.

| Método | Envia | Resposta |
|---|---|---|
| `preferencias` | | Situação |
| `inscrever` | `tipos` (um ou mais) e `inscricao`, o `PushSubscription.toJSON()` do navegador | Situação. A lista enviada substitui a anterior. 30 por hora, por conta |
| `cancelar` | | Situação, sem tipos |
| `lista` | | Os 50 mais recentes: `id`, `tipo`, `titulo`, `texto`, `destino` (caminho no site), `lida`, `criada_em` |
| `marcarLida` | `id` (inteiro) | `lida: true`; aviso de outra pessoa responde 422 |

O push leva `{ titulo, texto, destino }`, sem saldo nem valor. Quem envia é `EnvioPush::enviar`.

## Endpoint novo

1. Entrar em `SiteEndpoints::MAPA` e nesta tabela.
2. `php scripts/exportar-catalogo-site.php` e copiar o arquivo para o `site-zooloo`.
