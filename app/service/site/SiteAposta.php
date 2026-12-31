<?php

/**
 * Aposta da pessoa no site: mesmas regras do bilhete do vendedor (`ApostaRegras`), gravada no schema `site` e paga com o
 * saldo. Ordem das travas: conta, cartelas, sorteios em public, aposta e, por último, carteira.
 */
final class SiteAposta
{
    /** Jogos do site por `filtro_banca`. O Jogo do Bicho só abre em ambiente de teste (decisão do plano 06). */
    public const JOGOS = [1 => null, 2 => 'aposta_quininha', 3 => 'aposta_seninha', 4 => 'aposta_lotinha'];

    private const MAXIMO_ITENS = 150;
    private const MAXIMO_CENTAVOS = 100_000_000;

    /**
     * Confere cada item sem gravar. Passar aqui não garante o `registrar`: hora limite, limites e saldo podem mudar.
     *
     * @return array{valida: bool, total_centavos: int, erro_geral: ?string, erros: list<array{indice: int, sorteio_id: int, modalidade_id: int, mensagem: string}>}
     */
    public static function validar(PDO $c, int $usuarioId, mixed $itens): array
    {
        $partes = self::ler($itens);
        $geral = null;
        try {
            SiteConta::exigirLiberada($c, $usuarioId);
        } catch (BusinessException $e) {
            $geral = $e->getMessage();
        }
        $area = self::area($c);
        $liberados = self::liberados($c);
        $erros = [];
        $total = 0;
        self::lendoBanca($c, function () use ($c, $partes, $area, $liberados, &$erros, &$total): void {
            foreach ($partes as $jogo) {
                try {
                    $total += Dinheiro::de(self::preparar($c, $jogo, $area, $liberados)['total_jogo'])->centavos();
                } catch (BusinessException $e) {
                    $erros[] = [
                        'indice' => $jogo['indice'], 'sorteio_id' => $jogo['sorteio_id'], 'modalidade_id' => $jogo['modalidade_id'],
                        'mensagem' => $e->getMessage(),
                    ];
                }
            }
        });
        return ['valida' => $geral === null && $erros === [], 'total_centavos' => $total, 'erro_geral' => $geral, 'erros' => $erros];
    }

    /**
     * Grava a aposta e debita o total. A mesma chave devolve a aposta que já existe, mesmo com o sorteio encerrado ou a
     * conta em pausa depois. Chamar com a conta travada: o envio repetido espera ali e acha o primeiro.
     */
    public static function registrar(PDO $c, int $usuarioId, mixed $itens, string $chave): int
    {
        $partes = self::ler($itens);
        $pedido = hash('sha256', json_encode($partes, JSON_THROW_ON_ERROR));
        $existe = SiteBanco::linha($c, 'SELECT jb_id, pedido FROM aposta_usuario WHERE usuario_id = ? AND chave = ?', [$usuarioId, $chave]);
        if ($existe !== null) {
            return $existe['pedido'] === $pedido ? (int) $existe['jb_id'] : throw new BusinessException('Esta aposta já foi enviada com outros dados.');
        }
        SiteConta::exigirLiberada($c, $usuarioId);
        $area = self::area($c);
        BilheteRestService::travarCartelas($partes);
        self::travarSorteios($c, array_column($partes, 'sorteio_id'));

        $liberados = self::liberados($c);
        $preparados = self::lendoBanca($c, fn () => array_map(fn (array $jogo) => self::preparar($c, $jogo, $area, $liberados), $partes));
        $somar = fn (array $lista) => Dinheiro::soma(array_map(fn (array $p) => Dinheiro::de($p['total_jogo']), $lista));
        $total = $somar($preparados);
        $sorteios = array_values(array_unique(array_column($preparados, 'sorteio_id')));

        self::copiarSorteios($c, $sorteios);
        // De novo, com todas as travas na mão: a hora limite pode ter passado durante a espera.
        self::lendoBanca($c, fn () => array_map(fn (int $id) => ApostaRegras::validarSorteioAberto($c, $id, $area), $sorteios));
        $aposta = (int) SiteBanco::rodar(
            $c,
            "INSERT INTO mov_jb (area_id, coletor_id, terminal_id, vendedor_id, bilhete_numero, sorteios_ids, sorteios_quantidade, total_bilhete,
                                 comissao_valor, data_hora, data_hora_servidor)
             SELECT ?, 0, 0, 0, 0, ?, ?, ?, 0, t, t FROM (SELECT statement_timestamp() AT TIME ZONE 'America/Sao_Paulo' AS t) agora RETURNING jb_id",
            [$area, implode(',', $sorteios), count($sorteios), $total->paraBanco()]
        )->fetchColumn();
        foreach ($preparados as $p) {
            // As triggers do schema site geram os palpites e a previsão do prêmio.
            SiteBanco::rodar(
                $c,
                'INSERT INTO mov_jb_sorteio (jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final, valor_palpites,
                                             total_sorteio, rateado, valor_digitado, rateio_grupo, rateio_extracoes, comissao_sorteio, sorteado_valor, previsao_premio)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0)',
                [
                    $aposta, $p['sorteio_id'], $p['modalidade_id'], implode(',', $p['palpites']), $p['palpites_qtde'], $p['colocao_inicial'], $p['colocao_final'],
                    $p['valor_palpites'], $p['total_jogo'], $p['rateado'] ? 't' : 'f', $p['valor_digitado'], $p['rateio_grupo'], $p['rateio_extracoes'],
                ]
            );
        }
        $bicho = array_filter($preparados, fn (array $p) => $p['filtro_banca'] === 1);
        MilharBrinde::conceder($c, $aposta, $somar($bicho), array_column($bicho, 'sorteio_id'));

        $lancamento = Carteira::lancar($c, $usuarioId, 'aposta', -$total->centavos(), "aposta:{$aposta}");
        SiteBanco::rodar(
            $c,
            'INSERT INTO aposta_usuario (jb_id, usuario_id, chave, pedido, lancamento_id) VALUES (?, ?, ?, ?, ?)',
            [$aposta, $usuarioId, $chave, $pedido, $lancamento]
        );
        SiteAuditoria::registrar($c, $usuarioId, 'apostou', "aposta {$aposta}");
        return $aposta;
    }

    /** Cancela e devolve tudo, só com todos os sorteios ainda abertos. Repetir não devolve de novo. Chamar com a conta travada. */
    public static function cancelar(PDO $c, int $usuarioId, int $aposta): void
    {
        $sorteios = SiteBanco::rodar(
            $c,
            'SELECT DISTINCT js.sorteio_id FROM mov_jb_sorteio js JOIN aposta_usuario a USING (jb_id) WHERE a.jb_id = ? AND a.usuario_id = ?',
            [$aposta, $usuarioId]
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($sorteios === []) {
            throw new BusinessException('Aposta não encontrada.');
        }
        self::travarSorteios($c, $sorteios);
        $a = (array) SiteBanco::linha($c, 'SELECT j.cancelado, a.lancamento_id FROM mov_jb j JOIN aposta_usuario a USING (jb_id) WHERE j.jb_id = ? FOR UPDATE', [$aposta]);
        if ($a['cancelado'] === 'S') {
            return;
        }
        if (!self::cancelavel($c, $sorteios)) {
            throw new BusinessException('Esta aposta não pode mais ser cancelada: a hora limite de um dos sorteios já passou.');
        }
        SiteBanco::rodar(
            $c,
            "UPDATE mov_jb SET cancelado = 'S', cancelado_motivo = 'Cancelada pela pessoa no site', data_cancelamento = statement_timestamp() AT TIME ZONE 'America/Sao_Paulo' WHERE jb_id = ?",
            [$aposta]
        );
        SiteBanco::rodar($c, 'UPDATE aposta_usuario SET avisado_em = now() WHERE jb_id = ?', [$aposta]);
        Carteira::devolver($c, $usuarioId, (int) $a['lancamento_id']);
        SiteAuditoria::registrar($c, $usuarioId, 'cancelou_aposta', "aposta {$aposta}");
    }

    /**
     * Nenhum sorteio passou da hora limite nem tem resultado. Não importa se a banca parou de vender a extração, e sorteio que
     * ela apagou nunca terá resultado: o dinheiro não fica preso.
     *
     * @param list<int|string> $sorteios
     */
    public static function cancelavel(PDO $c, array $sorteios): bool
    {
        return SiteBanco::linha(
            $c,
            "SELECT 1 FROM site.mov_sorteio s JOIN cad_extracao e USING (extracao_id) LEFT JOIN public.mov_sorteio p USING (sorteio_id)
              WHERE s.sorteio_id = ANY (CAST(? AS integer[])) AND (s.situacao = 'F' OR p.situacao <> 'A' OR trim(COALESCE(p.numeros_sorteados, '')) <> ''
                 OR p.data_sorteio + e.hora_limite <= statement_timestamp() AT TIME ZONE 'America/Sao_Paulo') LIMIT 1",
            [self::lista($sorteios)]
        ) === null;
    }

    /** Área da banca usada pelo site; 0 sem nenhuma. */
    public static function area(PDO $c): int
    {
        return Carteira::parametro($c, 'aposta_area');
    }

    /** @return list<int> `filtro_banca` dos jogos que aceitam aposta agora, no site e na banca */
    public static function liberados(PDO $c): array
    {
        if (self::area($c) === 0) {
            return [];
        }
        $parametros = $c->query("SELECT chave, valor FROM parametro WHERE chave LIKE 'aposta_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_values(array_filter(
            array_keys(self::JOGOS),
            fn (int $jogo) => self::JOGOS[$jogo] === null
                ? getenv('APP_ENV') === 'test'
                : ($parametros[self::JOGOS[$jogo]] ?? 'N') === 'S' && !ModalidadeRestService::jogoDesligado($c, $jogo)
        ));
    }

    /**
     * Roda $fn com `public` na frente: o código da banca cita `mov_sorteio` sem schema, e a cópia do site não vale para
     * decidir venda nem mostrar resultado. Exceção sai com a transação inteira desfeita, e o caminho volta junto.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function lendoBanca(PDO $c, callable $fn)
    {
        $c->exec('SET LOCAL search_path TO public');
        $resultado = $fn();
        $c->exec('SET LOCAL search_path TO site, public');
        return $resultado;
    }

    /**
     * Itens do pedido no formato de `ApostaRegras`, já separados por extração no rateio. Só confere forma; as regras vêm depois.
     *
     * @return non-empty-list<array<string, mixed>>
     */
    private static function ler(mixed $itens): array
    {
        if (!is_array($itens) || $itens === [] || !array_is_list($itens)) {
            throw new BusinessException('Escolha pelo menos uma aposta.');
        }
        $partes = [];
        foreach (array_slice($itens, 0, self::MAXIMO_ITENS + 1) as $indice => $i) {
            $valor = Carteira::centavos(is_array($i) ? $i['valor_centavos'] ?? null : null);
            $palpites = $i['palpites'] ?? null;
            $rateio = $i['ratear_sorteios'] ?? null;
            $textos = is_array($palpites) ? array_filter($palpites, fn ($p) => is_string($p) && preg_match('/^[0-9xX]{1,20}$/D', $p)) : [];
            $certo = $valor <= self::MAXIMO_CENTAVOS && $textos !== [] && count($textos) === count($palpites) && count($palpites) <= 2000
                && is_int($i['modalidade_id'] ?? null) && is_int($i['colocacao_inicial'] ?? null) && is_int($i['colocacao_final'] ?? null)
                && is_bool($i['rateado'] ?? null)
                && ($rateio === null ? is_int($i['sorteio_id'] ?? null) : is_array($rateio) && count($rateio) <= self::MAXIMO_ITENS);
            if (!$certo) {
                throw new BusinessException('Aposta inválida. Refaça a escolha e tente de novo.');
            }
            $jogo = [
                'modalidade_id' => $i['modalidade_id'], 'palpites' => array_values($palpites), 'colocacao_inicial' => $i['colocacao_inicial'],
                'colocacao_final' => $i['colocacao_final'], 'valor_palpite' => Dinheiro::deCentavos($valor)->paraBanco(), 'rateado' => $i['rateado'],
                'indice' => $indice,
            ] + ($rateio === null ? ['sorteio_id' => $i['sorteio_id']] : ['ratear_sorteios' => $rateio]);
            array_push($partes, ...BilheteRestService::expandirRateio($jogo, $indice));
        }
        if (count($partes) > self::MAXIMO_ITENS) {
            throw new BusinessException('Cada aposta aceita até ' . self::MAXIMO_ITENS . ' itens, contando um por extração. Divida em duas.');
        }
        return $partes;
    }

    /**
     * @param array<string, mixed> $jogo
     * @param list<int> $liberados
     * @return array<string, mixed>
     */
    private static function preparar(PDO $c, array $jogo, int $area, array $liberados): array
    {
        // Antes das regras: o instantâneo leria tabelas que o papel do site não enxerga.
        $filtro = SiteBanco::rodar($c, 'SELECT j.filtro_banca FROM cad_modalidade m JOIN int_jogo j USING (jogo_id) WHERE m.modalidade_id = ?', [$jogo['modalidade_id']])->fetchColumn();
        if (!in_array((int) $filtro, $liberados, true)) {
            throw new BusinessException('Este jogo não está disponível no site.');
        }
        return ApostaRegras::prepararJogo($c, $jogo, $area);
    }

    /** @param list<int|string> $ids */
    private static function travarSorteios(PDO $c, array $ids): void
    {
        SiteBanco::rodar($c, 'SELECT site.travar_sorteios(CAST(? AS integer[]))', [self::lista($ids)]);
    }

    /** O resultado da cópia só muda na apuração; data e hora acompanham a banca enquanto o sorteio está aberto. @param list<int> $ids */
    private static function copiarSorteios(PDO $c, array $ids): void
    {
        SiteBanco::rodar(
            $c,
            "INSERT INTO site.mov_sorteio AS s (sorteio_id, extracao_id, sorteio_numero, data_sorteio, hora_sorteio, situacao, numeros_sorteados)
             SELECT sorteio_id, extracao_id, sorteio_numero, data_sorteio, hora_sorteio, 'A', '' FROM public.mov_sorteio
              WHERE sorteio_id = ANY (CAST(? AS integer[])) ORDER BY sorteio_id
             ON CONFLICT (sorteio_id) DO UPDATE SET data_sorteio = EXCLUDED.data_sorteio, hora_sorteio = EXCLUDED.hora_sorteio
              WHERE (s.data_sorteio, s.hora_sorteio) IS DISTINCT FROM (EXCLUDED.data_sorteio, EXCLUDED.hora_sorteio)",
            [self::lista($ids)]
        );
    }

    /** @param array<int|string> $ids */
    private static function lista(array $ids): string
    {
        return '{' . implode(',', array_map('intval', $ids)) . '}';
    }
}
