<?php

/**
 * Versão do app mobile (versionCode do Android) contra a configuração do painel.
 *
 * O app não está na Play Store: cada request leva o header `X-App-Version` e a venda é recusada
 * abaixo de `cfg_parametros.app_versao_minima`. Quem bloqueia é o backend; o app só antecipa
 * para a UX. Spec: ../app-zooloo/docs/design-docs/atualizacao-app.md
 */
class AppVersao
{
    const HEADER = 'x-app-version';
    const MENSAGEM_DESATUALIZADA = 'Versão do app desatualizada. Atualize o app para continuar vendendo.';

    /** versionCode do header (inteiro positivo) ou null se ausente/ inválido. */
    public static function lerHeader(array $headers): ?int
    {
        foreach ($headers as $nome => $valor) {
            if (strtolower((string) $nome) !== self::HEADER) continue;
            $valor = trim((string) $valor);
            return ctype_digit($valor) && (int) $valor > 0 ? (int) $valor : null;
        }
        return null;
    }

    /** @return array{versao_minima: ?int, versao_atual: ?int, url_apk: ?string} */
    public static function config(PDO $conn): array
    {
        $r = $conn->query(
            'SELECT app_versao_minima, app_versao_atual, app_url_apk FROM cfg_parametros ORDER BY parametros_id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $url = trim((string) ($r['app_url_apk'] ?? ''));
        return [
            'versao_minima' => isset($r['app_versao_minima']) ? (int) $r['app_versao_minima'] : null,
            'versao_atual'  => isset($r['app_versao_atual']) ? (int) $r['app_versao_atual'] : null,
            'url_apk'       => $url !== '' ? $url : null,
        ];
    }

    /** Recusa a venda quando há mínima e o app não informou versão ou está abaixo dela. */
    public static function verificar(?int $instalada, ?int $minima): void
    {
        if ($minima === null) return;
        if ($instalada === null || $instalada < $minima) {
            throw new BusinessException(self::MENSAGEM_DESATUALIZADA);
        }
    }

    public static function exigirMinima(PDO $conn, ?int $instalada): void
    {
        self::verificar($instalada, self::config($conn)['versao_minima']);
    }
}
