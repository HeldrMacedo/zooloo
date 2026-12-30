# Contrato do site público

Porta `site.php`, separada de `rest.php`. Consumidor: `../site-zooloo`, que guarda uma cópia do
[catálogo gerado](../generated/catalogo-site.json) e recusa chamada fora dele.

`POST` com JSON: `{ "class": "...", "method": "...", ... }`. Outro verbo responde 405. Envelope igual ao de
[rest.php](api-contract.md): `{ "status": "success"|"error", "data": ... }`. Toda resposta sai com `Cache-Control: no-store`.
Sem CORS: site e API ficam na mesma origem.

| HTTP | Quando | `data` |
|---|---|---|
| 401 | Endpoint exige sessão | Mensagem para a pessoa |
| 403 | Classe ou método fora de `SiteEndpoints::MAPA` | `Endpoint não permitido` |
| 422 | Regra de negócio (`BusinessException`) | Mensagem para a pessoa |
| 500 | Erro técnico | `Erro interno. Código: xxxxxxxx`; o detalhe fica no log do PHP, com o mesmo código |

## Endpoints

| Endpoint | Sessão | Resposta |
|---|---|---|
| `SiteStatusRestService::info` | Não | `hora` (ISO 8601, São Paulo), `versao_minima` (inteiro), `aberto` (booleano) |

`aberto` e `versao_minima` vêm de `site.parametro` (`site_aberto`, `versao_minima`). O site nasce fechado.

## Endpoint novo

1. Entrar em `SiteEndpoints::MAPA` e nesta tabela.
2. `php scripts/exportar-catalogo-site.php` e copiar o arquivo para o `site-zooloo`.
