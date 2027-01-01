<?php

/** Comunidade: palpites, perfis e ranking. De cada pessoa sai só o nome de palpiteiro. Contrato em docs/references/api-contract-site.md. */
class SitePalpiteRestService
{
    private const HORA = 3600;

    /** @param array<mixed> $param @return list<array<string, mixed>> */
    public static function sorteios($param): array
    {
        return self::consultar(fn (PDO $c, DateTimeImmutable $agora) => Palpite::sorteios($c, self::leitor($param), $agora));
    }

    /**
     * @param array<mixed> $param `filtro` (padrão `novos`), `palpiteiro` e `depois`, opcionais
     * @return array{itens: list<array<string, mixed>>, proxima: ?int}
     */
    public static function feed($param): array
    {
        [$filtro, $depois] = [$param['filtro'] ?? 'novos', $param['depois'] ?? null];
        if (!in_array($filtro, Palpite::FILTROS, true) || ($depois !== null && !is_int($depois))) {
            throw new BusinessException('Filtro inválido.');
        }
        $leitor = self::leitor($param);
        if ($filtro === 'seguindo' && $leitor === null) {
            throw new BusinessException('Entre na sua conta para ver quem você segue.');
        }
        return self::consultar(fn (PDO $c, DateTimeImmutable $agora) => Palpite::feed(
            $c,
            $filtro,
            $leitor,
            $depois,
            isset($param['palpiteiro']) ? Palpiteiro::id($c, $param['palpiteiro']) : null,
            $agora
        ));
    }

    /**
     * Perfil pelo nome ou, sem ele, o próprio: nulo para quem ainda não escolheu o nome.
     *
     * @param array<mixed> $param `palpiteiro`, opcional
     * @return array<string, mixed>|null
     */
    public static function perfil($param): ?array
    {
        $leitor = self::leitor($param);
        return self::consultar(function (PDO $c, DateTimeImmutable $agora) use ($param, $leitor): ?array {
            if (isset($param['palpiteiro'])) {
                return Palpiteiro::perfil($c, Palpiteiro::id($c, $param['palpiteiro']), $leitor, $agora);
            }
            $tem = $leitor !== null && SiteBanco::linha($c, 'SELECT 1 FROM palpiteiro WHERE usuario_id = ?', [$leitor]) !== null;
            return $tem ? Palpiteiro::perfil($c, $leitor, $leitor, $agora) : null;
        });
    }

    /** @param array<mixed> $param `semana` (AAAA-MM-DD, uma segunda-feira), opcional @return array<string, mixed> */
    public static function ranking($param): array
    {
        return self::consultar(function (PDO $c, DateTimeImmutable $agora) use ($param): array {
            $atual = Ranking::semana($agora);
            $semana = $param['semana'] ?? $atual;
            $data = is_string($semana) ? DateTimeImmutable::createFromFormat('!Y-m-d', $semana) : false;
            if (!$data || $data->format('Y-m-d') !== $semana || $data->format('N') !== '1' || $semana > $atual || $semana < '2026-01-01') {
                throw new BusinessException('Semana inválida.');
            }
            return Ranking::ler($c, $semana, self::leitor($param));
        });
    }

    /** @param array<mixed> $param `nome` @return array<string, mixed> o perfil */
    public static function criarPerfil($param): array
    {
        return self::gravar($param, 'perfil', 20, function (PDO $c, int $id, DateTimeImmutable $agora) use ($param): array {
            Palpite::exigirParticipante($c, $id);
            Palpiteiro::criar($c, $id, $param['nome'] ?? null);
            return Palpiteiro::perfil($c, $id, $id, $agora);
        });
    }

    /** @param array<mixed> $param `sorteio_id` e `milhares` @return array<string, mixed> o palpite */
    public static function publicar($param): array
    {
        SiteLimite::consumir('palpitar-endereco', SiteLimite::endereco(), 60, self::HORA);
        return self::gravar($param, 'palpitar', 30, function (PDO $c, int $id, DateTimeImmutable $agora) use ($param): array {
            $palpite = Palpite::publicar($c, $id, $param['sorteio_id'] ?? null, $param['milhares'] ?? null, $agora);
            return Palpite::ler($c, [$palpite], $id, $agora)[0];
        });
    }

    /** @param array<mixed> $param `id` @return array{excluido: true} */
    public static function excluir($param): array
    {
        return self::gravar($param, 'palpitar', 30, function (PDO $c, int $id, DateTimeImmutable $agora) use ($param): array {
            Palpite::excluir($c, $id, $param['id'] ?? null, $agora);
            return ['excluido' => true];
        });
    }

    /** @param array<mixed> $param `id` e `curtir` @return array{curtido: bool} */
    public static function curtir($param): array
    {
        $curtir = self::booleano($param, 'curtir');
        return self::gravar($param, 'curtir', 300, function (PDO $c, int $id) use ($param, $curtir): array {
            Palpite::exigirParticipante($c, $id);
            Palpite::curtir($c, $id, $param['id'] ?? null, $curtir);
            return ['curtido' => $curtir];
        });
    }

    /** @param array<mixed> $param `palpiteiro` e `seguir` @return array{seguido: bool} */
    public static function seguir($param): array
    {
        $seguir = self::booleano($param, 'seguir');
        return self::gravar($param, 'seguir', 120, function (PDO $c, int $id) use ($param, $seguir): array {
            Palpite::exigirParticipante($c, $id);
            Palpiteiro::seguir($c, $id, Palpiteiro::id($c, $param['palpiteiro'] ?? null), $seguir);
            return ['seguido' => $seguir];
        });
    }

    /** @param array<mixed> $param `palpiteiro` e `motivo` @return array{recebida: true} */
    public static function denunciar($param): array
    {
        return self::gravar($param, 'denunciar', 20, function (PDO $c, int $id) use ($param): array {
            Palpite::exigirParticipante($c, $id);
            Palpiteiro::denunciar($c, $id, Palpiteiro::id($c, $param['palpiteiro'] ?? null), $param['motivo'] ?? null);
            return ['recebida' => true];
        });
    }

    /**
     * @template T
     * @param callable(PDO, DateTimeImmutable): T $fn
     * @return T
     */
    private static function consultar(callable $fn)
    {
        return SiteBanco::transacao(function (PDO $c) use ($fn) {
            Palpite::exigirAtiva($c);
            return $fn($c, new DateTimeImmutable());
        });
    }

    /**
     * Com a conta travada e a sessão conferida: dois envios simultâneos rodam um depois do outro.
     *
     * @template T
     * @param array<mixed> $param
     * @param callable(PDO, int, DateTimeImmutable): T $fn
     * @return T
     */
    private static function gravar(array $param, string $acao, int $porHora, callable $fn)
    {
        $id = (int) $param['_site']['usuario_id'];
        SiteLimite::consumir($acao, (string) $id, $porHora, self::HORA);
        return SiteBanco::transacao(function (PDO $c) use ($param, $id, $fn) {
            SiteToken::travarSessao($c, $param['_site']);
            Palpite::exigirAtiva($c);
            return $fn($c, $id, new DateTimeImmutable()); // depois da trava: a espera conta no prazo
        });
    }

    /** @param array<mixed> $param */
    private static function leitor(array $param): ?int
    {
        return isset($param['_site']) ? (int) $param['_site']['usuario_id'] : null;
    }

    /** @param array<mixed> $param */
    private static function booleano(array $param, string $campo): bool
    {
        return is_bool($param[$campo] ?? null) ? $param[$campo] : throw new BusinessException('Pedido inválido. Recarregue a página e tente de novo.');
    }
}
