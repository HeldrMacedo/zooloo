# ADR-004: aviso do site por Web Push, com `minishlink/web-push`

- **Status:** aceita
- **Data:** 2026-12-30
- **Responsável:** dono do produto (aprovação na execução do plano)
- **Plano:** plano 03 do `site-zooloo` (`2026-12-29-03-pwa.md`)

## Contexto

O site avisa a pessoa de resultado, brinde a vencer e segurança, com o navegador fechado. O padrão é o Web Push: o servidor cifra
o texto para cada aparelho (RFC 8291) e assina o pedido com a chave VAPID (RFC 8292).

## Decisão

- Biblioteca `minishlink/web-push` 11, com `guzzlehttp/guzzle` como cliente HTTP. O plugin `php-http/discovery` fica desligado:
  o cliente e as fábricas são passados à mão em `EnvioPush`.
- Chaves VAPID só no ambiente (`SITE_VAPID_*`). Sem elas, o site esconde os avisos.
- A inscrição pertence à sessão do aparelho (`push_inscricao.familia`). Sair, sair de todos, trocar a senha, vencer a sessão ou
  excluir a conta encerra os avisos daquele aparelho.
- O endereço de envio vem do navegador, então só vale o de um serviço de push conhecido (Google, Mozilla, Apple e Microsoft), em
  HTTPS e sem redirecionamento. Fora da lista, o servidor poderia ser usado para chamar a rede interna.
- O texto não traz saldo nem valor, porque aparece na tela bloqueada. Tudo o que foi avisado fica em `notificacao`.

## Consequências

- 21 pacotes novos em `vendor/`; nenhum dos existentes mudou de versão. A biblioteca pede PHP 8.2.
- Navegador com serviço de push fora da lista não recebe avisos até a lista crescer.
- Trocar as chaves VAPID invalida todas as inscrições: cada pessoa precisa ligar os avisos de novo.
- O envio é um aparelho por vez. Para avisar muita gente de uma só vez, usar `WebPush::flushPooled()`.

## Alternativas consideradas

- **Cifrar em PHP próprio:** menos pacotes, mas é criptografia nossa para manter.
- **Firebase Cloud Messaging:** exige conta e script do Google no site, e não dispensa o Web Push no Safari.
- **E-mail:** já existe para códigos; serve de reserva, não de aviso imediato.
