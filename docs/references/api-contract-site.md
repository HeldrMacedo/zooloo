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
| 409 | `jogar`: as chances do jogo mudaram desde o catálogo mostrado. Nada foi cobrado | Mensagem para a pessoa |
| 422 | Regra de negócio (`BusinessException`) | Mensagem para a pessoa |
| 429 | Limite de tentativas | Mensagem para a pessoa |
| 500 | Erro técnico | `Erro interno. Código: xxxxxxxx`; o detalhe fica no log do PHP, com o mesmo código |

## Endpoints

| Endpoint | Sessão | Resposta |
|---|---|---|
| `SiteStatusRestService::info` | Não | `hora` (ISO 8601, São Paulo), `versao_minima` (inteiro), `aberto` (booleano), `suporte_email`, `suporte_telefone` (só dígitos; nulos sem cadastro), `comunidade` (booleano) |

`aberto` e `versao_minima` vêm de `site.parametro` (`site_aberto`, `versao_minima`), como o contato público do suporte e `comunidade` (`comunidade_ativa`). O site e a comunidade nascem fechados.

Em "Sessão", **opcional** é endpoint público que, com o cabeçalho de sessão, mostra também o que é da pessoa. Sessão vencida responde 401.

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
| `exportar` | Sim | | `conta`, `sessoes`, `avisos_ligados`, `avisos`, `carteira`, `lancamentos`, `depositos`, `saques`, `apostas`, `rodadas` (`resultado` nulo nas abertas), `palpiteiro`, `palpites`, `curtidas`, `seguindo`, `denuncias`, `ranking`, `brindes`, `chamados` (uma linha por mensagem), `historico` |
| `excluir` | Sim | `senha` | `excluida: true`; apaga os dados pessoais, o perfil de palpiteiro com os palpites e as chaves Pix, e guarda os lançamentos sem nome. Com saldo, saque em andamento, dívida (prêmio corrigido ou depósito estornado) ou aposta esperando resultado (inclusive correção ainda não creditada), 422. Durante uma pausa, o mesmo e-mail não abre outra conta até ela acabar |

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
| Depositar | conta | 20 por hora |
| Consultar depósito em aberto | conta | 60 em 15 minutos |

Depósito e aposta passam por `SiteConta::exigirLiberada`: site aberto, e-mail confirmado, sem pausa nem bloqueio e identidade
não recusada. A aprovação da identidade não é exigida, por decisão do responsável em 2026-12-30. Extrato e saque não passam por ela.

## Carteira (`SiteCarteiraRestService`)

Todos exigem sessão e só mostram o que é da própria pessoa. Valores em centavos inteiros. Decisões em
[ADR-005](../design-docs/adr/ADR-005-carteira-do-site.md).

| Método | Envia | Resposta |
|---|---|---|
| `saldo` | | `disponivel_centavos`, `reservado_centavos`; `deposito`: `bloqueio` (motivo, ou nulo), `minimo_centavos`, `maximo_centavos` (o que resta hoje); `saque`: `minimo_centavos`, `maximo_centavos` (o máximo sacável agora), `prazo_dias_uteis` |
| `extrato` | `tipo`, `situacao`, `de`, `ate` (`AAAA-MM-DD`), `depois` (todos opcionais) | `itens` (20 por página) e `proxima`, a enviar em `depois`; nula no fim |
| `depositar` | `valor_centavos`, `chave` | Operação, com `url` do Checkout |
| `sacar` | `valor_centavos`, `tipo_chave` (`cpf`, `email`, `telefone`), `chave_pix`, `senha`, `chave` | Operação |
| `consultarOperacao` | `tipo` (`deposito`, `saque`), `id`; na volta do Checkout, também `transaction_nsu` e `slug` | Operação |

- `chave`: de 16 a 64 letras, números ou hífens, criada pelo site para cada pedido. Repetir devolve o pedido que já existe; com
  outros dados, 422. É assim que o site repete depois de uma resposta perdida.
- **Item do extrato:** `ref`, `tipo` (`deposito`, `saque`, `aposta`, `premio`, `estorno`, `ajuste`), `valor_centavos` (negativo quando sai),
  `situacao` (`pendente`, `concluido`, `recusado`, `vencido`, `estornado`: pagamento devolvido sem ter sido creditado), `criado_em`, `operacao` e `operacao_id` (nulos quando não há detalhe).
  Depósito estornado depois de gasto é descontado dos créditos seguintes: um item `estorno` negativo por desconto, ligado ao depósito.
- **Operação:** `id`, `tipo`, `valor_centavos`, `situacao` (as do extrato, mais `em_estorno`), `criado_em`,
  `concluido_em`. Depósito traz `metodo` (`pix`, `credit_card`) e `url` (só enquanto dá para pagar). Saque traz `tipo_chave`, `destino`
  mascarado, `prazo` (`AAAA-MM-DD`), `comprovante` e `motivo`.

A volta do navegador e o aviso em `site-pix.php` (`POST` com `order_nsu`, `transaction_nsu`, `invoice_slug`) não têm assinatura: só
dizem qual pagamento conferir. O crédito depende do `payment_check` da InfinitePay. `site-pix.php` responde 200 quando o pagamento
está resolvido e 400 para pedir o reenvio.

## Jogos (`SiteJogoRestService`)

Públicos. `jogo`: 1 Jogo do Bicho, 2 Quininha, 3 Seninha, 4 Lotinha. Só aparece o que aceita aposta agora: o Jogo do Bicho depende de
`APP_ENV=test` no servidor; as loterias, do parâmetro `aposta_*` e da banca. Jogo sem
modalidade ativa não entra no `catalogo`. Toda resposta traz `atualizado_em`.

| Método | Envia | Resposta |
|---|---|---|
| `catalogo` | | `jogos`: `jogo`, `nome`, `proximo` (um sorteio, ou nulo) |
| `sorteios` | `jogo` | `sorteios`: `sorteio_id`, `extracao_id`, `extracao`, `limite`, `premios` (quantos prêmios a extração sorteia) |
| `modalidades` | `jogo` | `modalidades`: `modalidade_id`, `nome`, `familia`, `sigla`, `digitos`, `qtd_colocacao_premio`, `orientacao`, `dezenas` (`marcar`, `grade`; nulo no Bicho), `multiplicador` (nulo quando muda conforme a extração), `premios` (cartela, por faixa), `max_palpites`, `limite_centavos`, `minimo_aposta_centavos`, `minimo_premio_centavos`, `extracoes_recusadas`, `cotados` (`palpite`, `cotacao` em %, `componente`) |

## Jogos gráficos (`SiteInstantaneoRestService`)

Roleta, Raspadinha, Mega Raspadinha, Jogo das Cartas, Bicho Gráfico, Bicho Minado e Foguetinho. Nascem desligados e são configurados em
Site › Jogos gráficos. O sorteio inteiro sai no `jogar`, fica gravado e não é refeito. **Rodada** (em "Resposta"):
`{ id, jogo, situacao, criada_em, versao, entrada, passos, aposta_centavos, premio_centavos, multiplicador, andamento, resultado }`. `situacao` é `aberta`
ou `encerrada`; `resultado` (o sorteio) é nulo enquanto ela está aberta; `andamento` só existe na aberta: `multiplicador` e,
no Bicho Minado, `premio_centavos` de quem parar agora e `proximo` (`multiplicador` e `chance` da próxima casa); no Foguetinho,
`decorrido_ms` e `dobra_ms`, para a tela desenhar a subida entre uma resposta e outra.

| Método | Sessão | Envia | Resposta |
|---|---|---|---|
| `catalogo` | Não | | Lista dos jogos ligados: `jogo`, `nome`, `versao`, `frase`, `retorno` (% real da pior opção; na raspadinha, a soma), `minimo_centavos`, `maximo_centavos`, `premio_maximo_centavos`, `regra` e `opcoes` (`id`, `nome`, `chance` em %, `multiplicador`, `retorno` real em %, `maximo_centavos`) |
| `jogar` | Sim | `jogo`, `entrada`, `aposta_centavos`, `versao` (a do catálogo mostrado), `chave` | Rodada. A mesma `chave` devolve a mesma rodada, sem novo débito. Uma rodada aberta por jogo |
| `abrir` | Sim | `id`, `casa` (1 a 25), `abertas` | Rodada. Só no Bicho Minado; repetir a casa não muda nada. `abertas` é quantas casas a pessoa via abertas: se já são outras, a rodada volta como está, sem abrir |
| `parar` | Sim | `id` | Rodada encerrada. No Foguetinho vale a hora em que o pedido chegou ao servidor, mesmo que outra chamada encerre a rodada antes |
| `atual` | Sim | `jogo`, `id` ou `chave` | A rodada aberta, ou nulo. Com `id`, aquela, mesmo encerrada. Com `chave`, a gravada com ela, ou nulo: diz se a resposta perdida gravou, sem jogar |
| `historico` | Sim | `jogo`, `depois` (opcional) | `itens` (20 rodadas encerradas, da mais nova) e `proxima` |

| Jogo | `entrada` | `resultado` |
|---|---|---|
| `roleta`, `mega`, `grafico` | `bichos` (lista de 1 a 25) | `bichos` que saíram |
| `cartas` | `modalidade` (`milhar`, `centena`, `dezena`, `grupo`), `palpites` (lista de textos diferentes, até `regra.palpites_max`), `premio_inicial` e `premio_final` (1 a `regra.cartas`) e `rateado` (só registro de como o valor foi informado) | `cartas`, do 1º ao último prêmio: `premio`, `numero` (milhar), `grupo` (1 a 25) e `premiada` |
| `raspadinha` | vazia; o valor é um dos `regra.valores` | `casas` (9 bichos) e `bicho` premiado ou nulo |
| `minado` | `bombas` | `bombas` (casas) |
| `foguetinho` | `parada` automática em centésimos (200 = 2x) ou nulo | `explosao` em centésimos |

- Multiplicador = retorno ÷ chance, para baixo na segunda casa; o prêmio vai para baixo no centavo. Na raspadinha, o retorno ajusta as chances.
- Cartas: como no instantâneo do app, sai uma milhar por prêmio. `aposta_centavos` é o total e se divide por igual entre cada palpite em cada prêmio; cada acerto paga a sua
  parte vezes o multiplicador, e o teto vale por carta: o total vai até teto × partes ÷ multiplicador, dentro de `maximo_centavos`. As `opcoes` são de um palpite num prêmio. Não tem a trava da banca.
- Desligar o jogo, fechar o site ou pausar a conta impede rodada nova e deixa terminar a aberta, com a regra do início.
- Minado e Foguetinho param sozinhos antes de o prêmio passar do teto. O Foguetinho esquecido é encerrado por `scripts/apurar-site.php`.
- Quem só consulta o Foguetinho sabe da explosão 300 ms depois dela: uma parada que chegou antes ainda pode estar a caminho.
- Com um voo aberto na tela, o site chama `atual` com o `id` meio segundo depois de cada resposta, até a rodada encerrar, e também ao voltar à aba. Aba escondida não chama.

## Resultados (`SiteResultadoRestService`)

Público. `recentes` recebe `data` (`AAAA-MM-DD`, padrão hoje) e `jogo`, opcionais, e devolve `atualizado_em`, `data`, `data_minima` e
`resultados`: `sorteio_id`, `jogo`, `nome`, `extracao`, `data`, `hora` e `numeros`, os mesmos do painel e do app.

## Apostas (`SiteApostaRestService`)

Todos exigem sessão e só mostram o que é da própria pessoa.

| Método | Envia | Resposta |
|---|---|---|
| `validar` | `itens` | `valida`, `total_centavos`, `erro_geral`, `erros` (`indice`, `sorteio_id`, `modalidade_id`, `mensagem`). Não grava nem confere saldo |
| `registrar` | `itens`, `chave` | Aposta |
| `porChave` | `chave` | Aposta, ou nulo se nada foi gravado. Espera um `registrar` em curso |
| `lista` | `situacao`, `depois` (opcionais) | `itens` (20 por página, resumo da aposta) e `proxima` |
| `detalhe` | `id` | Aposta |
| `repetir` | `id` | `itens` (com `jogo`, sem sorteio), `ratear_extracoes`, `ignorados`, `avisos` |
| `cancelar` | `id` | Aposta. Só com todos os sorteios abertos; devolve tudo. Repetir não devolve de novo |

- **Item enviado:** `modalidade_id`, `palpites` (textos), `colocacao_inicial`, `colocacao_final`, `valor_centavos`, `rateado` e
  `sorteio_id` ou `ratear_sorteios` (lista: o valor é dividido entre eles). Até 150 itens, contando um por extração.
- `chave`: a mesma regra da carteira. Repetir devolve a aposta que já existe; com outros itens, 422.
- **Resumo:** `id`, `criada_em`, `situacao` (`aberta`, `premiada`, `nao_premiada`, `cancelada`), `total_centavos`, `premio_centavos`,
  `cancelada_em`, `brinde` (aposta feita com brinde, sem custo; não se repete), `quantidade`, `sorteios`, `jogos` (nomes).
- **Aposta:** o resumo, `pode_cancelar` e `itens`: `id`, `jogo`, `modalidade_id`, `modalidade`, `palpites`, `colocacao_inicial`,
  `colocacao_final`, `rateado`, `total_centavos`, `brinde`, `previsao_centavos`, `premio_centavos`, `extracao`, `limite`, `apurado`,
  `numeros`, `acertos` (Bicho: `palpite` e `colocacoes`) e `dezenas_certas` (cartela).
- Conta em pausa não registra, mas consulta e cancela.
- O prêmio é apurado pelas triggers da banca e creditado por `scripts/apurar-site.php`; as consultas de aposta e resultado fazem o mesmo como
  reserva, até dois sorteios por vez. Correção de resultado ajusta o crédito; o que já foi gasto é descontado dos créditos seguintes.

## Comunidade (`SitePalpiteRestService`)

De cada pessoa sai só o nome de palpiteiro: nunca o número da conta, o usuário, o nome real ou o e-mail. Com `comunidade_ativa` em `N`, tudo
responde 422 e os dados ficam. Os prazos estão em Site › Parâmetros; os valores abaixo são os iniciais.

| Método | Sessão | Envia | Resposta |
|---|---|---|---|
| `sorteios` | Opcional | | Lista: `sorteio_id`, `extracao`, `data`, `limite` (última hora para publicar, 30 minutos antes da hora limite da extração), `publicado` |
| `feed` | Opcional | `filtro` (`novos`, `em_alta`, `acertaram`, `seguindo`), `palpiteiro` e `depois`, opcionais | `itens` (20 por página) e `proxima`. `em_alta`: uma página, por curtidas, das últimas 48 horas. `seguindo` exige sessão |
| `perfil` | Opcional | `palpiteiro` (nome), opcional | Perfil. Sem o nome, o próprio; nulo para quem ainda não escolheu nome ou não entrou |
| `ranking` | Opcional | `semana` (`AAAA-MM-DD`, segunda-feira), opcional | Ranking |
| `criarPerfil` | Sim | `nome` | Perfil. O nome é definitivo |
| `publicar` | Sim | `sorteio_id`, `milhares` (5 textos de 4 dígitos, diferentes) | Palpite. Um por sorteio; repetir o mesmo devolve o que já existe |
| `excluir` | Sim | `id` | `excluido: true`. Só o próprio, até 2 minutos depois, 3 por dia |
| `curtir` | Sim | `id`, `curtir` (booleano) | `curtido` |
| `seguir` | Sim | `palpiteiro`, `seguir` (booleano) | `seguido` |
| `denunciar` | Sim | `palpiteiro`, `motivo` (`nome`, `fraude`, `outro`) | `recebida: true`. Uma aberta por pessoa e perfil |

- **Nome:** de 3 a 20 letras sem acento, números, ponto ou sublinhado, começando com letra. Recusa termos barrados, o próprio usuário e nome igual a outro
  sem contar caixa, separador e número no lugar de letra.
- **Palpite:** `id`, `palpiteiro`, `proprio`, `sorteio_id`, `extracao`, `data`, `criado_em`, `aberto` (o sorteio ainda não fechou), `milhares`
  (`milhar`, `grupo`, `nivel`, `colocacao`, `vezes`, `pontos`), `realizado` (nulo sem resultado; falso quando o sorteio foi encerrado sem números),
  `pontos` (nulo sem resultado), `curtidas`, `curtido`, `pode_apagar`.
- **Pontos:** cada milhar vale pelo melhor nível do 1º ao 5º prêmio: milhar 10, centena 5, dezena 2, grupo 1. `colocacao` é o primeiro prêmio em que o nível
  saiu, e `vezes`, em quantos: a repetição não soma. Correção de resultado refaz a conta.
- **Perfil:** `nome`, `proprio`, `desde`, `bloqueado`, `seguidores`, `seguindo`, `seguido`, `palpites`, `acertos`, `pontos`, `semana` (`posicao` e `pontos`, ou nulo).
- **Ranking:** `semana` (a segunda-feira), `ate`, `fechada`, `fecha_em` (segunda seguinte, 12h), `premios` (`posicao`, `tipo`, `valor_centavos`; vazio na semana
  fechada), `itens` (os 50 primeiros: `nome`, `posicao`, `pontos`, `milhares`, `centenas`, `proprio`) e `meu` (o mesmo, com `premio`: `tipo`, `valor_centavos`,
  `situacao` `premiado`, `revisar` ou `negado`; nulo sem pontos). Desempate por milhares e depois centenas; persistindo, a posição é a mesma e a seguinte é pulada.
- Quem está em pausa consulta e não participa. Perfil ou conta bloqueada some do feed e do ranking.
- Limites por hora, por conta: criar perfil 20; publicar e apagar 30, somados; curtir 300; seguir 120; denunciar 20. Publicar também tem 60 por endereço.

`scripts/fechar-ranking.php` pontua, fecha a semana e premia. O prêmio de cada posição vem de Site › Parâmetros: `credito` entra no saldo como lançamento
`premio`; `milhar`, `centena` e `dezena` viram brinde. Conta com o mesmo endereço e o mesmo palpite de outra espera a revisão do painel.

## Brindes (`SiteBrindeRestService`)

Todos exigem sessão e só alcançam o brinde da própria pessoa. Valem mesmo com a comunidade fechada.

| Método | Envia | Resposta |
|---|---|---|
| `lista` | | Os 50 mais novos: `id`, `tipo` (`milhar`, `centena`, `dezena`), `valor_centavos` (valor do palpite), `vence_em`, `situacao` (`disponivel`, `usado`, `vencido`), `aposta_id` |
| `usar` | `id`, `sorteio_id`, `palpite`, `chave` | Aposta, no 1º prêmio, com total zero |

A validade conta até a hora limite da extração escolhida. Cancelar a aposta devolve o brinde com o vencimento que tinha. Só vale onde o Jogo do Bicho do site
aceita aposta: hoje, `APP_ENV=test`. `chave`: a mesma regra das apostas.

## Avisos (`SiteNotificacaoRestService`)

Todos exigem sessão. Tipos: `resultado`, `brinde`, `seguranca` e `suporte`. A escolha vale para a sessão deste aparelho e acaba com ela.
**Situação** é `{ chave, tipos }`: a chave pública VAPID, nula quando o servidor não envia avisos, e os tipos ligados aqui.

| Método | Envia | Resposta |
|---|---|---|
| `preferencias` | | Situação |
| `inscrever` | `tipos` (um ou mais) e `inscricao`, o `PushSubscription.toJSON()` do navegador | Situação. A lista enviada substitui a anterior. 30 por hora, por conta |
| `cancelar` | | Situação, sem tipos |
| `lista` | | Os 50 mais recentes: `id`, `tipo`, `titulo`, `texto`, `destino` (caminho no site), `lida`, `criada_em` |
| `marcarLida` | `id` (inteiro) | `lida: true`; aviso de outra pessoa responde 422 |

O push leva `{ titulo, texto, destino }`, sem saldo nem valor. Quem envia é `EnvioPush::enviar`.

## Suporte (`SiteSuporteRestService`)

Todos exigem sessão e só alcançam o chamado da própria pessoa; o de outra responde 422, como se não existisse. Só texto.
**Chamado** é `id`, `assunto` (`conta`, `deposito`, `saque`, `aposta`, `outro`), `situacao` (`aberto`: espera a equipe; `respondido`;
`encerrado`), `criado_em` e `atualizado_em`. **Com mensagens** acrescenta `mensagens`, da mais antiga à mais nova: `id`, `texto`,
`da_equipe` (booleano) e `criada_em`.

| Método | Envia | Resposta |
|---|---|---|
| `abrir` | `assunto`, `texto` (até 2.000 caracteres), `chave` | Chamado com mensagens. Até 3 não encerrados por pessoa |
| `responder` | `id` (inteiro), `texto`, `chave` | Chamado com mensagens; encerrado responde 422 |
| `lista` | | Os 50 mudados por último |
| `detalhe` | `id` (inteiro) | Chamado com mensagens |

`abrir` e `responder` somam 20 por hora, por conta. `chave` identifica o envio: repeti-la depois de uma
resposta perdida devolve o que já existe, mesmo com o chamado já respondido ou encerrado; com outros dados, responde 422. O
nome do operador não sai: a pessoa vê só `da_equipe`.

## Medição e falhas (`SiteSaudeRestService`)

| Método | Sessão | Envia | Resposta |
|---|---|---|---|
| `medir` | Não | `tela` (caminho em minúsculas, com `:id` no lugar dos números), `lcp_ms`, `inp_ms` (inteiros ou nulos), `cls` (número ou nulo) | `recebido: true` |
| `relatar` | Não | `tela`, `nome` do erro (lista fechada em `SiteSaudeRestService`), `onde` (`assets/arquivo.js:linha:coluna`, `Classe::metodo` da lista ou nulo) | `recebido: true` |

`relatar` conta a falha que só o aparelho viu, 30 por hora e endereço. A mensagem do erro não é enviada: pode ter dado da pessoa. Em `medir`, pelo menos uma medida. 120 por hora, por endereço. Tela fora da lista do servidor é gravada como `/outra`. Nada identifica a pessoa, e a linha é apagada depois de 30 dias.

## Endpoint novo

1. Entrar em `SiteEndpoints::MAPA` e nesta tabela.
2. `php scripts/exportar-catalogo-site.php` e copiar o arquivo para o `site-zooloo`.
