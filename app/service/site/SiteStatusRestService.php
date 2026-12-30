<?php

use Adianti\Database\TTransaction;

/** Situação do site. Público: o site consulta antes de haver sessão. */
class SiteStatusRestService
{
    /**
     * @param array<mixed> $param
     * @return array{hora: string, versao_minima: int, aberto: bool}
     */
    public static function info($param): array
    {
        try {
            TTransaction::open('site');
            $parametros = TTransaction::get()
                ->query("SELECT chave, valor FROM parametro WHERE chave IN ('site_aberto', 'versao_minima')")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
        return [
            'hora' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM),
            'versao_minima' => (int) ($parametros['versao_minima'] ?? 1),
            'aberto' => ($parametros['site_aberto'] ?? 'N') === 'S',
        ];
    }
}
