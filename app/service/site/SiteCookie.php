<?php

/** Cookie do refresh token. O JavaScript da página não o lê, e outro site não o envia. */
class SiteCookie
{
    public const NOME = 'site_refresh';

    /** Troca a gravação nos testes, onde não há resposta HTTP. */
    public static ?Closure $gravador = null;

    public static function gravar(string $refresh): void
    {
        self::enviar($refresh, time() + SiteToken::REFRESH_DIAS * 86400);
    }

    public static function apagar(): void
    {
        self::enviar('', 1);
    }

    public static function ler(): string
    {
        $valor = $_COOKIE[self::NOME] ?? '';
        return is_string($valor) ? $valor : '';
    }

    /** Quem lê ou grava o cookie só atende a página do próprio site: outra não renova, encerra nem abre sessão aqui. */
    public static function exigirMesmaOrigem(): void
    {
        $origem = parse_url((string) ($_SERVER['HTTP_ORIGIN'] ?? '')) ?: [];
        $servidor = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $endereco = ($origem['host'] ?? '') . (isset($origem['port']) ? ":{$origem['port']}" : '');
        $esquema = $origem['scheme'] ?? '';
        if ($servidor === '' || strcasecmp($endereco, $servidor) !== 0 || ($esquema !== 'https' && self::exigeHttps())) {
            throw new BusinessException('Entre na sua conta para continuar', 401); // sem detalhe para quem chama de fora
        }
    }

    private static function exigeHttps(): bool
    {
        return !in_array(getenv('APP_ENV'), ['development', 'test'], true);
    }

    private static function enviar(string $valor, int $expira): void
    {
        $opcoes = [
            'expires' => $expira,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            // O WebKit recusa cookie Secure em http://localhost.
            'secure' => self::exigeHttps(),
        ];
        (self::$gravador ?? setcookie(...))(self::NOME, $valor, $opcoes);
    }
}
