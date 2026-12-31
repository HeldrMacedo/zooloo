<?php

/** Resultados lançados no painel. Público. Contrato em docs/references/api-contract-site.md. */
class SiteResultadoRestService
{
    /**
     * Resultados de um dia, de todos os jogos da área do site ou de um só.
     *
     * @param array<mixed> $param `data` (AAAA-MM-DD, padrão hoje) e `jogo`, opcionais
     * @return array<string, mixed>
     */
    public static function recentes($param): array
    {
        $hoje = substr(SiteJogoRestService::agora(), 0, 10);
        $data = ResultadoSorteio::validarData($param['data'] ?? null, $hoje);
        $jogos = isset($param['jogo']) ? [SiteJogoRestService::jogo($param)] : array_keys(SiteAposta::JOGOS);
        SiteApuracao::rodar(false); // reserva da tarefa agendada; não atrasa nem derruba a consulta
        return SiteBanco::transacao(function (PDO $c) use ($data, $hoje, $jogos): array {
            $area = SiteAposta::area($c);
            return SiteAposta::lendoBanca($c, fn () => [
                'atualizado_em' => SiteJogoRestService::agora(),
                'data' => $data,
                'data_minima' => ResultadoSorteio::dataMinima($hoje),
                'resultados' => array_merge(...array_map(fn (int $jogo) => array_map(
                    fn (array $r) => [
                        'sorteio_id' => $r['sorteio_id'], 'jogo' => $jogo, 'nome' => SiteJogoRestService::nome($jogo), 'extracao' => $r['extracao_descricao'],
                        'data' => $r['data_sorteio'], 'hora' => substr((string) $r['hora_sorteio'], 0, 5), 'numeros' => $r['numeros'],
                    ],
                    ResultadoSorteio::listar($c, $area, $data, $jogo)
                ), $jogos)),
            ]);
        });
    }
}
