<?php

/** Pontos de uma milhar pelo resultado oficial: vale só o melhor nível, do 1º ao 5º prêmio (F14). */
final class Pontuacao
{
    public const PONTOS = ['milhar' => 10, 'centena' => 5, 'dezena' => 2, 'grupo' => 1];
    private const PREMIOS = 5;

    /**
     * @param list<string> $premios números na ordem sorteada
     * @return array{nivel: ?string, colocacao: ?int, vezes: int, pontos: int} a colocação é a primeira; `vezes` não soma pontos
     */
    public static function milhar(string $m, array $premios): array
    {
        $premios = array_map(fn (string $p) => str_pad(trim($p), 4, '0', STR_PAD_LEFT), array_slice($premios, 0, self::PREMIOS));
        $acertou = [
            'milhar' => fn (string $p) => $p === $m,
            'centena' => fn (string $p) => substr($p, -3) === substr($m, -3),
            'dezena' => fn (string $p) => substr($p, -2) === substr($m, -2),
            'grupo' => fn (string $p) => ResultadoSorteio::grupo($p) === ResultadoSorteio::grupo($m),
        ];
        foreach ($acertou as $nivel => $bate) {
            $onde = array_keys(array_filter($premios, $bate));
            if ($onde !== []) {
                return ['nivel' => $nivel, 'colocacao' => $onde[0] + 1, 'vezes' => count($onde), 'pontos' => self::PONTOS[$nivel]];
            }
        }
        return ['nivel' => null, 'colocacao' => null, 'vezes' => 0, 'pontos' => 0];
    }

    /** Sorteios com palpite cujo resultado ainda não foi pontuado, mudou ou deixou de valer, porque a banca reabriu. @return list<int> */
    public static function pendentes(PDO $c): array
    {
        return array_map('intval', $c->query(
            "SELECT p.sorteio_id FROM palpite_sorteio p JOIN mov_sorteio s USING (sorteio_id)
              WHERE CASE WHEN s.situacao = 'F' THEN p.numeros IS DISTINCT FROM COALESCE(s.numeros_sorteados, '') ELSE p.numeros IS NOT NULL END ORDER BY 1"
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Um sorteio por transação. Repetível. Sorteio encerrado sem números não foi realizado: zero ponto. @return array{apurados: int, falhas: int} */
    public static function rodar(): array
    {
        $apurados = $falhas = 0;
        foreach (SiteBanco::transacao(fn (PDO $c) => self::pendentes($c)) as $id) {
            try {
                SiteBanco::transacao(fn (PDO $c) => self::pontuar($c, $id));
                $apurados++;
            } catch (Throwable $e) {
                $falhas++;
                error_log("Pontuacao sorteio {$id}: " . SiteAuditoria::resumir($e));
            }
        }
        return ['apurados' => $apurados, 'falhas' => $falhas];
    }

    private static function pontuar(PDO $c, int $sorteio): void
    {
        SiteBanco::rodar($c, 'SELECT 1 FROM palpite_sorteio WHERE sorteio_id = ? FOR UPDATE', [$sorteio]);
        SiteAposta::travarSorteios($c, [$sorteio]); // uma correção espera: os números lidos são os guardados
        $numeros = SiteBanco::rodar(
            $c,
            "UPDATE palpite_sorteio p SET numeros = CASE WHEN s.situacao = 'F' THEN COALESCE(s.numeros_sorteados, '') END FROM mov_sorteio s
              WHERE s.sorteio_id = p.sorteio_id AND p.sorteio_id = ? RETURNING p.numeros",
            [$sorteio]
        )->fetchColumn();
        if ($numeros === null) { // reaberto: volta a esperar o resultado
            SiteBanco::rodar($c, 'UPDATE palpite_milhar m SET nivel = NULL, colocacao = NULL, vezes = 0 FROM palpite p WHERE p.palpite_id = m.palpite_id AND p.sorteio_id = ?', [$sorteio]);
            SiteBanco::rodar($c, 'UPDATE palpite SET pontos = NULL, milhares = 0, centenas = 0 WHERE sorteio_id = ?', [$sorteio]);
            return;
        }
        $premios = array_column(ResultadoSorteio::numeros($numeros, 1), 'numero');
        $milhares = SiteBanco::rodar(
            $c,
            'SELECT DISTINCT m.milhar FROM palpite_milhar m JOIN palpite p USING (palpite_id) WHERE p.sorteio_id = ?',
            [$sorteio]
        )->fetchAll(PDO::FETCH_COLUMN);
        // Uma conta por milhar diferente: o sorteio cheio repete as mesmas.
        $contas = array_map(fn (string $m) => ['milhar' => $m] + self::milhar($m, $premios), $milhares);
        SiteBanco::rodar(
            $c,
            'UPDATE palpite_milhar m SET nivel = x.nivel, colocacao = x.colocacao, vezes = x.vezes
               FROM json_to_recordset(CAST(? AS json)) AS x (milhar text, nivel text, colocacao smallint, vezes smallint), palpite p
              WHERE p.palpite_id = m.palpite_id AND p.sorteio_id = ? AND m.milhar = x.milhar',
            [json_encode($contas, JSON_THROW_ON_ERROR), $sorteio]
        );
        $pontos = implode(' ', array_map(fn (string $n, int $p) => "WHEN '{$n}' THEN {$p}", array_keys(self::PONTOS), self::PONTOS));
        SiteBanco::rodar(
            $c,
            "UPDATE palpite p SET pontos = t.pontos, milhares = t.milhares, centenas = t.centenas
               FROM (SELECT m.palpite_id, sum(CASE m.nivel {$pontos} ELSE 0 END) AS pontos, count(*) FILTER (WHERE m.nivel = 'milhar') AS milhares,
                            count(*) FILTER (WHERE m.nivel = 'centena') AS centenas
                       FROM palpite_milhar m JOIN palpite x USING (palpite_id) WHERE x.sorteio_id = ? GROUP BY m.palpite_id) t
              WHERE p.palpite_id = t.palpite_id",
            [$sorteio]
        );
    }
}
