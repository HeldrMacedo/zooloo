<?php

/**
 * Checkout Integrado da InfinitePay (https://www.infinitepay.io/checkout-documentacao): cria o link e
 * consulta o pagamento. Credenciais só no ambiente do servidor (docs/design-docs/configuracao-ambiente.md).
 */
final class InfinitePay
{
    /** Os testes apontam para um servidor local. */
    public static string $base = 'https://api.checkout.infinitepay.io';

    /** @var null|callable(string, array<string,mixed>): array<mixed> troca a chamada HTTP nos testes */
    public static $transporte = null;

    public static function configurada(): bool
    {
        return self::env('INFINITEPAY_HANDLE') !== '' && self::env('INFINITEPAY_API_KEY') !== ''
            && str_starts_with(self::env('INFINITEPAY_URL_PUBLICA'), 'https://');
    }

    /** URL do checkout. O cartão não pode ser desligado no link: quem confirma confere o `capture_method`. */
    public static function criarLink(string $order_nsu, Dinheiro $valor, string $expira_em): string
    {
        $aviso = rtrim(self::env('INFINITEPAY_URL_PUBLICA'), '/') . '/pix.php';
        $resposta = self::chamar('/links', [
            'handle'       => self::env('INFINITEPAY_HANDLE'),
            'items'        => [['quantity' => 1, 'price' => $valor->centavos(), 'description' => 'Bilhete']],
            'order_nsu'    => $order_nsu,
            'webhook_url'  => $aviso,
            'redirect_url' => $aviso,
            'options'      => [
                'payment_methods_enabled' => ['pix'],
                'single_payment'          => true,
                'valid_until'             => (new DateTime($expira_em))->format(DATE_ATOM),
            ],
        ]);

        // shortcut: a documentação não diz o nome do campo da URL; trocar pelo campo certo depois do primeiro teste real.
        $url = null;
        array_walk_recursive($resposta, function ($valor) use (&$url) {
            if ($url === null && is_string($valor) && self::urlDaInfinitePay($valor)) $url = $valor;
        });
        if ($url === null)
        {
            throw new RuntimeException('InfinitePay /links sem URL de checkout. Campos: ' . implode(', ', array_keys($resposta)));
        }
        return $url;
    }

    /**
     * Pagamento confirmado pela InfinitePay, ou `null` se os dados não batem ou não foi pago.
     * `valor` é o que foi pago de fato; no cartão pode passar do cobrado, por causa dos juros. Sem o campo, ou malformado, vale
     * zero: a cobrança vai para estorno, à vista do operador, e nunca vira bilhete.
     *
     * @return array{capture_method:string, valor:Dinheiro}|null
     */
    public static function consultar(string $order_nsu, string $transaction_nsu, string $slug): ?array
    {
        $r = self::chamar('/payment_check', [
            'handle'          => self::env('INFINITEPAY_HANDLE'),
            'order_nsu'       => $order_nsu,
            'transaction_nsu' => $transaction_nsu,
            'slug'            => $slug,
        ]);
        if (($r['success'] ?? false) !== true || ($r['paid'] ?? false) !== true) return null;
        return [
            'capture_method' => (string) ($r['capture_method'] ?? ''),
            'valor'          => Dinheiro::deCentavos((int) filter_var($r['paid_amount'] ?? 0, FILTER_VALIDATE_INT)),
        ];
    }

    private static function urlDaInfinitePay(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        return parse_url($url, PHP_URL_SCHEME) === 'https' && ($host === 'infinitepay.io' || str_ends_with($host, '.infinitepay.io'));
    }

    /** @return array<mixed> */
    private static function chamar(string $caminho, array $corpo): array
    {
        if (self::$transporte) return (self::$transporte)($caminho, $corpo);

        $curl = curl_init(self::$base . $caminho);
        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($corpo, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Api-Key: ' . self::env('INFINITEPAY_API_KEY')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $texto = curl_exec($curl);
        $http  = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $erro  = curl_error($curl);
        curl_close($curl);

        $json = is_string($texto) ? json_decode($texto, true) : null;
        if ($http < 200 || $http > 299 || !is_array($json))
        {
            throw new RuntimeException("InfinitePay {$caminho}: HTTP {$http} {$erro}");
        }
        return $json;
    }

    private static function env(string $nome): string
    {
        return trim((string) getenv($nome));
    }
}
