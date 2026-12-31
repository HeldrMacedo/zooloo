<?php

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

/**
 * Aviso ao usuário do site: grava em `notificacao` e envia por push aos aparelhos que ligaram o tipo (ADR-004).
 * O texto nunca traz saldo nem valor: aparece na tela bloqueada.
 */
class EnvioPush
{
    /** Cada tipo é uma coluna de `push_inscricao`. */
    public const TIPOS = ['resultado', 'brinde', 'seguranca', 'suporte'];

    private const VALIDADE_SEGUNDOS = 86400;

    /** Serviços de push dos navegadores. O endereço vem do cliente: fora daqui, o servidor chamaria quem a pessoa quisesse. */
    private const SERVIDORES = '/^(fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|web\.push\.apple\.com|[a-z0-9-]+\.notify\.windows\.com)$/';

    /** Troca o envio nos testes. */
    public static ?ClientInterface $cliente = null;

    /** Nula sem as chaves no ambiente: o site esconde os avisos. */
    public static function chavePublica(): ?string
    {
        foreach (['SITE_VAPID_PUBLICA', 'SITE_VAPID_PRIVADA', 'SITE_VAPID_CONTATO'] as $variavel) {
            if ((string) getenv($variavel) === '') {
                return null;
            }
        }
        return (string) getenv('SITE_VAPID_PUBLICA');
    }

    public static function enderecoAceito(string $endpoint): bool
    {
        $partes = parse_url($endpoint);
        return strlen($endpoint) <= 1000 && filter_var($endpoint, FILTER_VALIDATE_URL) !== false && is_array($partes)
            && ($partes['scheme'] ?? '') === 'https' && !isset($partes['port']) && !isset($partes['user'])
            && preg_match(self::SERVIDORES, $partes['host'] ?? '') === 1;
    }

    /**
     * Chame fora de transação: o envio espera a rede.
     * shortcut: um aparelho por vez, 10 s cada; para avisar muita gente de uma vez, usar WebPush::flushPooled().
     *
     * @return int aparelhos que receberam
     */
    public static function enviar(int $usuarioId, string $tipo, string $titulo, string $texto, string $destino): int
    {
        if (!in_array($tipo, self::TIPOS, true)) {
            throw new InvalidArgumentException("Tipo de aviso desconhecido: {$tipo}");
        }
        $inscricoes = SiteBanco::transacao(function (PDO $c) use ($usuarioId, $tipo, $titulo, $texto, $destino): array {
            // A trava espera a exclusão da conta que estiver no meio: depois dela, nada fica guardado.
            $usuario = SiteConta::travar($c, $usuarioId);
            if ($usuario === null || $usuario['excluido_em'] !== null) {
                return [];
            }
            SiteBanco::rodar(
                $c,
                'INSERT INTO notificacao (usuario_id, tipo, titulo, texto, destino) VALUES (?, ?, ?, ?, ?)',
                [$usuarioId, $tipo, $titulo, $texto, $destino]
            );
            // Sessão que venceu sem ninguém sair: o aparelho não recebe mais.
            SiteBanco::rodar(
                $c,
                'DELETE FROM push_inscricao p WHERE usuario_id = ? AND NOT EXISTS (
                    SELECT 1 FROM token t WHERE t.familia = p.familia AND t.trocado_em IS NULL AND t.revogado_em IS NULL AND t.expira_em > now())',
                [$usuarioId]
            );
            return SiteBanco::rodar($c, "SELECT inscricao_id, endpoint, p256dh, auth FROM push_inscricao WHERE usuario_id = ? AND {$tipo}", [$usuarioId])->fetchAll(PDO::FETCH_ASSOC);
        });
        if ($inscricoes === [] || self::chavePublica() === null) {
            return 0;
        }

        $push = self::webPush();
        $corpo = json_encode(['titulo' => $titulo, 'texto' => $texto, 'destino' => $destino], JSON_THROW_ON_ERROR);
        $enviados = 0;
        foreach ($inscricoes as $i) {
            // Os aparelhos anteriores podem ter demorado: quem saiu, trocou de conta ou foi bloqueado não recebe.
            $vale = SiteBanco::transacao(fn (PDO $c) => SiteBanco::linha(
                $c,
                "SELECT 1 FROM push_inscricao p JOIN usuario u USING (usuario_id) JOIN token t ON t.familia = p.familia
                  WHERE p.inscricao_id = ? AND p.usuario_id = ? AND p.{$tipo} AND u.bloqueado_em IS NULL AND u.excluido_em IS NULL
                    AND t.trocado_em IS NULL AND t.revogado_em IS NULL AND t.expira_em > now()",
                [$i['inscricao_id'], $usuarioId]
            ));
            if ($vale === null) {
                continue;
            }
            try {
                $resposta = $push->sendOneNotification(new Subscription($i['endpoint'], $i['p256dh'], $i['auth'], ContentEncoding::aes128gcm), $corpo);
            } catch (Throwable $e) { // chave que não cifra: não atrapalha os outros aparelhos
                error_log('EnvioPush: ' . SiteAuditoria::resumir($e));
                continue;
            }
            if ($resposta->isSuccess()) {
                $enviados++;
            } elseif ($resposta->isSubscriptionExpired()) {
                SiteBanco::transacao(fn (PDO $c) => SiteBanco::rodar($c, 'DELETE FROM push_inscricao WHERE inscricao_id = ?', [$i['inscricao_id']]));
            } else { // sem o endereço: quem o tem pode tentar enviar
                error_log('EnvioPush: ' . parse_url($i['endpoint'], PHP_URL_HOST) . ' respondeu ' . ($resposta->getResponse()?->getStatusCode() ?? 'nada'));
            }
        }
        return $enviados;
    }

    private static function webPush(): WebPush
    {
        $fabrica = new HttpFactory();
        return new WebPush(
            ['VAPID' => [
                'subject' => (string) getenv('SITE_VAPID_CONTATO'),
                'publicKey' => (string) getenv('SITE_VAPID_PUBLICA'),
                'privateKey' => (string) getenv('SITE_VAPID_PRIVADA'),
            ]],
            ['TTL' => self::VALIDADE_SEGUNDOS],
            self::$cliente ?? new Client(['timeout' => 10, 'allow_redirects' => false]),
            $fabrica,
            $fabrica
        );
    }
}
