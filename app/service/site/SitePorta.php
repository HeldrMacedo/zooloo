<?php

/**
 * Atende uma chamada do site público: confere a allowlist e a sessão, executa e monta o envelope
 * `{status, data}` de `rest.php`. Erro técnico nunca sai na resposta: vai para o log com um código de referência.
 */
class SitePorta
{
    /**
     * @param array<mixed> $pedido corpo JSON, com `class` e `method`
     * @param array<string, array<string, string>> $mapa
     * @return array{int, string} código HTTP e corpo JSON
     */
    public static function atender(array $pedido, array $mapa = SiteEndpoints::MAPA): array
    {
        $classe = $pedido['class'] ?? null;
        $metodo = $pedido['method'] ?? null;
        $acesso = is_string($classe) && is_string($metodo) ? ($mapa[$classe][$metodo] ?? null) : null;

        if ($acesso === null) {
            return self::erro(403, 'Endpoint não permitido');
        }
        // A sessão do site entra no plano 04 do site-zooloo; até lá, só o que é público responde.
        if ($acesso !== SiteEndpoints::PUBLICO) {
            return self::erro(401, 'Entre na sua conta para continuar');
        }
        unset($pedido['_site']); // identidade só vem do servidor

        try {
            $dados = call_user_func([$classe, $metodo], $pedido);
            return [200, json_encode(['status' => 'success', 'data' => $dados], JSON_THROW_ON_ERROR)];
        } catch (BusinessException $e) {
            return self::erro(422, $e->getMessage());
        } catch (Throwable $e) {
            $referencia = bin2hex(random_bytes(4));
            error_log("site.php {$referencia} {$classe}::{$metodo} " . get_class($e) . ': ' . $e->getMessage());
            return self::erro(500, "Erro interno. Código: {$referencia}");
        }
    }

    /** @return array{int, string} */
    private static function erro(int $http, string $mensagem): array
    {
        return [$http, (string) json_encode(['status' => 'error', 'data' => $mensagem], JSON_INVALID_UTF8_SUBSTITUTE)];
    }
}
