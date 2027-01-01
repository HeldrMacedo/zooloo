<?php

/**
 * Aposta da pessoa no site: um bilhete do vendedor SITE nas tabelas da banca, com as mesmas regras (`ApostaRegras`), pago
 * com o saldo e ligado à pessoa em `aposta_usuario`. Ordem das travas: conta, cartelas, sorteios, aposta e, por último, carteira.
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
        try {
            $liberados = self::liberados($c, true);
        } catch (BusinessException $e) { // fechou agora: os erros de cada item continuam valendo
            $geral ??= $e->getMessage();
            $liberados = self::liberados($c);
        }
        $erros = [];
        $total = 0;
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
        $feita = self::daChave($c, $usuarioId, $chave, $pedido);
        if ($feita !== null) {
            return $feita;
        }
        SiteConta::exigirLiberada($c, $usuarioId);
        $area = self::area($c);
        BilheteRestService::travarCartelas($partes);
        self::travarSorteios($c, array_column($partes, 'sorteio_id'));

        $liberados = self::liberados($c, true); // depois das travas: o Master pode ter fechado o site durante a espera
        $preparados = array_map(fn (array $jogo) => self::preparar($c, $jogo, $area, $liberados), $partes);
        $aposta = self::gravar($c, $preparados, $area);
        $bicho = array_filter($preparados, fn (array $p) => $p['filtro_banca'] === 1);
        MilharBrinde::conceder($c, $aposta, self::somar($bicho), array_column($bicho, 'sorteio_id'));

        $lancamento = Carteira::lancar($c, $usuarioId, 'aposta', -self::somar($preparados)->centavos(), "aposta:{$aposta}");
        SiteBanco::rodar(
            $c,
            'INSERT INTO aposta_usuario (jb_id, usuario_id, chave, pedido, lancamento_id) VALUES (?, ?, ?, ?, ?)',
            [$aposta, $usuarioId, $chave, $pedido, $lancamento]
        );
        SiteAuditoria::registrar($c, $usuarioId, 'apostou', "aposta {$aposta}");
        return $aposta;
    }

    /** Aposta já gravada com a chave, ou nulo. Com outro pedido, recusa. */
    public static function daChave(PDO $c, int $usuarioId, string $chave, string $pedido): ?int
    {
        $existe = SiteBanco::linha($c, 'SELECT jb_id, pedido FROM aposta_usuario WHERE usuario_id = ? AND chave = ?', [$usuarioId, $chave]);
        if ($existe === null) {
            return null;
        }
        return $existe['pedido'] === $pedido ? (int) $existe['jb_id'] : throw new BusinessException('Esta aposta já foi enviada com outros dados.');
    }

    /**
     * Um item pelas regras da banca, só nos jogos abertos no site agora.
     *
     * @param array<string, mixed> $jogo
     * @return array<string, mixed>
     */
    public static function conferir(PDO $c, array $jogo, int $area): array
    {
        return self::preparar($c, $jogo, $area, self::liberados($c, true));
    }

    /**
     * Grava o bilhete do vendedor SITE, com os sorteios já travados. Quem chama cuida do dono e do débito.
     *
     * @param list<array<string, mixed>> $preparados
     */
    public static function gravar(PDO $c, array $preparados, int $area): int
    {
        $sorteios = array_values(array_unique(array_column($preparados, 'sorteio_id')));

        // Aposta nova num sorteio já apurado (a banca o reabriu): precisa ser apurado de novo, mesmo que saia o mesmo resultado.
        SiteBanco::rodar(
            $c,
            'INSERT INTO sorteio_apurado AS s (sorteio_id) SELECT unnest(CAST(? AS integer[])) ORDER BY 1
             ON CONFLICT (sorteio_id) DO UPDATE SET numeros = NULL WHERE s.numeros IS NOT NULL',
            [self::lista($sorteios)]
        );
        // De novo, com todas as travas na mão: a hora limite pode ter passado durante a espera.
        array_map(fn (int $id) => ApostaRegras::validarSorteioAberto($c, $id, $area), $sorteios);
        $aposta = (int) SiteBanco::rodar(
            $c,
            "INSERT INTO mov_jb (jb_id, bilhete_numero, area_id, coletor_id, terminal_id, vendedor_id, sorteios_ids, sorteios_quantidade, total_bilhete,
                                 comissao_valor, meio_pagamento, data_hora)
             SELECT n.id, n.id, v.area_id, v.coletor_id, v.terminal_id, v.vendedor_id, ?, ?, ?, 0, 'SALDO', statement_timestamp() AT TIME ZONE 'America/Sao_Paulo'
               FROM site.vendedor() v CROSS JOIN (SELECT nextval('public.mov_jb_jb_id_seq') AS id) n WHERE v.area_id = ? RETURNING jb_id",
            [implode(',', $sorteios), count($sorteios), self::somar($preparados)->paraBanco(), $area]
        )->fetchColumn();
        if ($aposta === 0) { // o cadastro SITE mudou de área, ou foi desativado, durante a espera: as regras valiam para a outra
            throw new BusinessException('Este jogo não está disponível no site.');
        }
        foreach ($preparados as $p) {
            // As triggers da banca geram os palpites, a previsão do prêmio e a comissão, que é zero.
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
        return $aposta;
    }

    /** @param array<array<string, mixed>> $preparados */
    private static function somar(array $preparados): Dinheiro
    {
        return Dinheiro::soma(array_map(fn (array $p) => Dinheiro::de($p['total_jogo']), $preparados));
    }

    /** Cancela e devolve tudo, dinheiro ou brinde, só com todos os sorteios ainda abertos. Repetir não devolve de novo. Chamar com a conta travada. */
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
        if ($a['lancamento_id'] === null) {
            Brinde::devolver($c, $aposta);
        } else {
            Carteira::devolver($c, $usuarioId, (int) $a['lancamento_id']);
        }
        SiteAuditoria::registrar($c, $usuarioId, 'cancelou_aposta', "aposta {$aposta}");
    }

    /**
     * Nenhum sorteio passou da hora limite nem tem resultado. Não importa se a banca parou de vender a extração: o dinheiro
     * não fica preso.
     *
     * @param list<int|string> $sorteios
     */
    public static function cancelavel(PDO $c, array $sorteios): bool
    {
        return SiteBanco::linha(
            $c,
            "SELECT 1 FROM mov_sorteio s JOIN cad_extracao e USING (extracao_id)
              WHERE s.sorteio_id = ANY (CAST(? AS integer[])) AND (s.situacao <> 'A' OR trim(COALESCE(s.numeros_sorteados, '')) <> ''
                 OR s.data_sorteio + e.hora_limite <= statement_timestamp() AT TIME ZONE 'America/Sao_Paulo') LIMIT 1",
            [self::lista($sorteios)]
        ) === null;
    }

    /** Área do vendedor SITE; 0 sem vendedor, ou com ele ou a área inativos. */
    public static function area(PDO $c): int
    {
        return (int) (SiteBanco::linha($c, 'SELECT area_id FROM site.vendedor()')['area_id'] ?? 0);
    }

    /**
     * Com `$soAberto`, recusa o site fechado. A abertura e os jogos saem da mesma consulta: em duas, o Master poderia fechar o
     * site e ligar um jogo entre elas.
     *
     * @return list<int> `filtro_banca` dos jogos que aceitam aposta agora, no site e na banca
     */
    public static function liberados(PDO $c, bool $soAberto = false): array
    {
        if (self::area($c) === 0) {
            return [];
        }
        $parametros = $c->query("SELECT chave, valor FROM parametro WHERE chave LIKE 'aposta_%' OR chave = 'site_aberto'")->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($soAberto && ($parametros['site_aberto'] ?? 'N') !== 'S') {
            throw new BusinessException(SiteConta::FECHADO);
        }
        return array_values(array_filter(
            array_keys(self::JOGOS),
            fn (int $jogo) => self::JOGOS[$jogo] === null
                ? getenv('APP_ENV') === 'test'
                : ($parametros[self::JOGOS[$jogo]] ?? 'N') === 'S' && !ModalidadeRestService::jogoDesligado($c, $jogo)
        ));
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
    public static function travarSorteios(PDO $c, array $ids): void
    {
        SiteBanco::rodar($c, 'SELECT site.travar_sorteios(CAST(? AS integer[]))', [self::lista($ids)]);
    }

    /** @param array<int|string> $ids */
    private static function lista(array $ids): string
    {
        return '{' . implode(',', array_map('intval', $ids)) . '}';
    }
}
