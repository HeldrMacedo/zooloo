<?php

/**
 * Validações da aposta comuns ao bilhete do vendedor (BilheteRestService) e à aposta do site (SiteAposta): sorteio
 * vendável na área, limite por palpite, modalidade, extração, colocação, cotação zero e mínimos. As mensagens são do app.
 *
 * Recebe a conexão PDO e a área; não abre nem fecha transação. Chame com a transação do Adianti aberta na mesma
 * conexão: `Modalidade::gradeDaBanca` a usa.
 */
final class ApostaRegras
{
    /**
     * Jogos sem ramo em `func_trg_mv_sorteio_regular`: a aposta nunca seria premiada.
     * Só `PS1/2` e `PS1/5` são apurados; `PS` sem sufixo e `DDCOMB` ficam bloqueados.
     */
    private const SEM_APURACAO = ['PS', 'DDCOMB'];

    /**
     * Valida um jogo da aposta e calcula os valores do item. Lança a exceção da primeira
     * regra violada. Devolve o item de mov_jb_sorteio (com `sorteio_id` e `total_jogo`).
     */
    public static function prepararJogo(PDO $conn, array $jogo, int $area_id): array
    {
        $sorteio_id    = (int) ($jogo['sorteio_id'] ?? 0);
        $modalidade_id = (int) ($jogo['modalidade_id'] ?? 0);
        $palpites      = $jogo['palpites'] ?? [];
        $col_ini       = (int) ($jogo['colocacao_inicial'] ?? 1);
        $col_fim       = (int) ($jogo['colocacao_final'] ?? 1);
        $valor_palpite = $jogo['valor_palpite'] ?? 0;
        $rateado       = filter_var($jogo['rateado'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if (!$modalidade_id) throw new BusinessException('modalidade_id inválido');
        if (!is_array($palpites) || empty($palpites)) throw new BusinessException('Palpites não informados');
        if (!is_numeric($valor_palpite) || $valor_palpite <= 0) throw new BusinessException('Valor do palpite deve ser maior que zero');

        // A modalidade vem antes do sorteio: o jogo instantâneo não tem sorteio escolhido.
        $jogo_info   = self::getJogoDaModalidade($conn, $modalidade_id);
        $instantaneo = JogoInstantaneo::eh($jogo_info['abreviacao']);
        $cartela     = CartelaDezenas::eh($jogo_info['abreviacao']);
        [$parte, $partes, $grupo] = $jogo['_rateio'] ?? [0, 1, 0];
        if (isset($jogo['_rateio']) && ($instantaneo || $cartela))
        {
            throw new BusinessException('Esta aposta não pode ser dividida entre extrações.');
        }

        if ($instantaneo)
        {
            // O sorteio nasce na gravação do item (func_trg_mov_jb_sorteio_instantaneo), na
            // extração instantânea; o sorteio_id enviado é ignorado.
            $sorteio_id = 0;
            if (trim((string) $jogo_info['jogo_ativo']) !== 'S'
                || ModalidadeRestService::jogoDesligado($conn, JogoInstantaneo::FILTRO_BANCA))
            {
                throw new BusinessException('Jogo instantâneo não está liberado para venda.');
            }
            JogoInstantaneo::extracaoId($conn);
            if (JogoInstantaneo::foraDaArea($conn, $area_id))
            {
                throw new BusinessException('Jogo instantâneo não está liberado para a sua área.');
            }
            JogoInstantaneo::exigirHorario($conn, $area_id);
        }
        else
        {
            if (!$sorteio_id) throw new BusinessException('sorteio_id inválido');
            self::validarSorteioAberto($conn, $sorteio_id, $area_id);
        }
        self::validarLimitePalpite($conn, $modalidade_id, $area_id, $valor_palpite, $partes);

        if (trim((string) $jogo_info['modalidade_ativa']) !== 'S')
        {
            throw new BusinessException('Modalidade inativa.');
        }
        if (in_array($jogo_info['abreviacao'], self::SEM_APURACAO, true))
        {
            throw new BusinessException("Modalidade {$jogo_info['abreviacao']} não pode ser vendida: o sorteio não apura este jogo");
        }

        $qtd_max   = $jogo_info['qtd_max_palpites'] !== null ? (int) $jogo_info['qtd_max_palpites'] : null;
        if ($instantaneo)
        {
            // Colocação até a qtd_premios da modalidade (no jogo normal, a premiacao_maxima da extração).
            $palpites = JogoInstantaneo::validarPalpites($jogo_info['abreviacao'], $palpites);
            JogoInstantaneo::validarQuantidade(count($palpites), $qtd_max);
            JogoInstantaneo::validarColocacao($col_ini, $col_fim, (int) $jogo_info['qtd_premios']);
            self::validarSemCotacaoZero($conn, $modalidade_id, $jogo_info['abreviacao'], $palpites);
        }
        else
        {
            $extracao = self::validarExtracao($conn, $sorteio_id, (int) $jogo_info['filtro_banca'], $modalidade_id);
            if (!$cartela)
            {
                $palpites = PalpiteJb::validar($jogo_info['abreviacao'], (int) $jogo_info['tamanho_max'], $palpites);
                JogoInstantaneo::validarQuantidade(count($palpites), $qtd_max);
                self::validarColocacaoDaExtracao($col_ini, $col_fim, (int) $extracao['premiacao_maxima']);
                PalpiteJb::validarJanela($jogo_info['abreviacao'], (int) $jogo_info['qtd_colocacao_premio'], $col_ini, $col_fim);
                self::validarSemCotacaoZero($conn, $modalidade_id, $jogo_info['abreviacao'], $palpites);
            }
        }

        if (strlen(implode(',', $palpites)) > 2000) throw new BusinessException('Palpites demais nesta aposta. Divida em duas.');

        if ($cartela)
        {
            // A Home esconde o jogo desligado; aqui fecha para quem já estava na cartela.
            self::validarJogoLigado($conn, $jogo_info);
            $palpites = CartelaDezenas::validar(
                $palpites, (int) $jogo_info['qtd_dezenas'], (int) $jogo_info['qtd_dezenas_grade']
            );
            $faixas = [$jogo_info['multiplicador_colocacao_01'], $jogo_info['multiplicador_colocacao_02'], $jogo_info['multiplicador_colocacao_03']];
            // CR-05: a configuração precisa ter chance de prêmio e de não ganhar. Modalidade histórica
            // incompatível não vende; bilhete já vendido não muda.
            CartelaDezenas::validarFaixas(
                $jogo_info['abreviacao'], (int) $jogo_info['qtd_dezenas'], Modalidade::gradeDaBanca((int) $jogo_info['filtro_banca']),
                $faixas
            );
            // Colocações que a trigger apura para o jogo; o app não escolhe.
            $col_ini = 1;
            $col_fim = CartelaDezenas::colocacaoFinal($jogo_info['abreviacao']);
        }
        $valores   = ApostaValorCalculator::calcular(
            $jogo_info['abreviacao'], (int) $jogo_info['qtd_colocacao_premio'],
            $palpites, $col_ini, $col_fim, $valor_palpite, $rateado
        );
        if ($partes > 1)
        {
            $valores = ApostaValorCalculator::parteDaExtracao($valores, $parte, $partes);
        }

        $total_jogo = $valores['total_sorteio'];
        // Ex.: R$ 0,01 rateado em 3 extrações no app; o item gravaria R$ 0,00.
        if ($total_jogo <= 0)
        {
            throw new BusinessException('Valor da aposta abaixo de R$ 0,01.');
        }
        // Base do prêmio zerada (R$ 0,02 em dez prêmios, R$ 1,00 em 264 combinações): cobraria e nunca pagaria.
        if ($valores['valor_palpites'] <= 0)
        {
            throw new BusinessException('Valor muito baixo para esta aposta: dividido entre os prêmios e as combinações, o prêmio seria R$ 0,00. Aumente o valor.');
        }
        self::validarValorMinimo($jogo_info, Dinheiro::de($total_jogo), $valores['colocacoes'] * ($cartela ? 1 : count($palpites)));
        if ($cartela)
        {
            $minimo = CartelaDezenas::valorMinimo($jogo_info['abreviacao'], $faixas);
            if ($minimo->maiorQue(Dinheiro::de($total_jogo)))
            {
                throw new BusinessException("Valor mínimo desta cartela: {$minimo->formatar()}. Abaixo disso, uma faixa de prêmio pagaria R$ 0,00.");
            }
        }

        return [
            'sorteio_id'       => $sorteio_id,
            'instantaneo'      => $instantaneo,
            'filtro_banca'     => (int) $jogo_info['filtro_banca'],
            'modalidade_id'    => $modalidade_id,
            'palpites'         => $palpites,
            // A cartela inteira é um palpite (um registro em mov_jb_sort_palpite).
            'palpites_qtde'    => $cartela ? 1 : count($palpites),
            'colocao_inicial'  => $col_ini,
            'colocao_final'    => $col_fim,
            'valor_palpites'   => $valores['valor_palpites'],
            'total_jogo'       => $total_jogo,
            'rateado'          => $cartela || $rateado, // a cartela é cobrada uma vez: a opção não existe
            'valor_digitado'   => $valor_palpite,
            'rateio_grupo'     => $partes > 1 ? $grupo : null,
            'rateio_extracoes' => $partes > 1 ? $partes : null,
        ];
    }

    private static function getJogoDaModalidade(PDO $conn, $modalidade_id): array
    {
        $stmt = $conn->prepare(
            "SELECT trim(j.abreviacao) AS abreviacao, COALESCE(j.qtd_colocacao_premio, 1) AS qtd_colocacao_premio,
                    j.filtro_banca, j.tamanho_max, COALESCE(m.multiplicador, 0)::int AS qtd_dezenas, m.qtd_dezenas_grade,
                    j.ativo AS jogo_ativo, m.ativo AS modalidade_ativa, m.qtd_premios, m.qtd_max_palpites,
                    m.valor_minimo_premio, m.valor_minimo_aposta,
                    m.multiplicador_colocacao_01, m.multiplicador_colocacao_02, m.multiplicador_colocacao_03
             FROM cad_modalidade m
             JOIN int_jogo j ON j.jogo_id = m.jogo_id
             WHERE m.modalidade_id = :mid"
        );
        $stmt->execute([':mid' => $modalidade_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) throw new BusinessException("Modalidade {$modalidade_id} não encontrada");
        return $row;
    }

    public static function validarSorteioAberto(PDO $conn, $sorteio_id, $area_id): void
    {
        // data do sorteio + hora limite da extração (regra única em SorteioDisponibilidade)
        if (!SorteioDisponibilidade::estaVendavel($conn, (int) $sorteio_id, (int) $area_id))
        {
            throw new BusinessException("Sorteio {$sorteio_id} não disponível para esta área ou já encerrado");
        }
    }

    /** Quininha/Seninha/Lotinha: jogo ligado em int_jogo e em cfg_parametros. */
    private static function validarJogoLigado(PDO $conn, array $jogo_info): void
    {
        $filtro = (int) $jogo_info['filtro_banca'];
        if (trim((string) $jogo_info['jogo_ativo']) !== 'S'
            || ModalidadeRestService::jogoDesligado($conn, $filtro))
        {
            throw new BusinessException(ModalidadeRestService::nomeDoJogo($filtro) . ' não está liberada para venda.');
        }
    }

    /**
     * A extração do sorteio é do jogo (a apuração só olha as extrações do filtro_banca) e aceita a
     * modalidade (cfg_extracao_modalidade). Devolve a linha da extração (`premiacao_maxima`).
     */
    private static function validarExtracao(PDO $conn, $sorteio_id, int $filtro_banca, int $modalidade_id): array
    {
        $stmt = $conn->prepare(
            'SELECT e.filtro_banca, e.premiacao_maxima, '
            . ModalidadeRestService::sqlModalidadeNaExtracao('e.extracao_id', (string) $modalidade_id) . ' AS modalidade_liberada
             FROM mov_sorteio ms
             JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
             WHERE ms.sorteio_id = :sid'
        );
        $stmt->execute([':sid' => $sorteio_id]);
        $extracao = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$extracao || (int) $extracao['filtro_banca'] !== $filtro_banca)
        {
            throw new BusinessException('A extração escolhida não é deste jogo.');
        }
        if (!$extracao['modalidade_liberada'])
        {
            throw new BusinessException('Modalidade não disponível nesta extração.');
        }
        return $extracao;
    }

    /** JB comum: colocação dentro dos prêmios que a extração apura (cad_extracao.premiacao_maxima). */
    private static function validarColocacaoDaExtracao(int $col_ini, int $col_fim, int $premiacao_maxima): void
    {
        if ($col_ini < 1 || $col_ini > $col_fim || $col_fim > $premiacao_maxima)
        {
            $faixa = $premiacao_maxima <= 1 ? 'só o 1º' : "do 1º ao {$premiacao_maxima}º";
            throw new BusinessException("Colocação inválida: esta extração paga {$faixa}.");
        }
    }

    /** Palpite cotado (cfg_palpite_cotado ativo) a 0% nunca paga: a venda é recusada, como no legado. */
    private static function validarSemCotacaoZero(PDO $conn, int $modalidade_id, string $sigla, array $palpites): void
    {
        $cotados = ModalidadeRestService::palpitesCotados($conn, $modalidade_id, $sigla);
        foreach ($cotados as $c)
        {
            if ($c['cotacao'] > 0) continue;
            foreach ($palpites as $p)
            {
                if (PalpiteJb::casaCotado($sigla, $p, $c['componente'], $c['palpite']))
                {
                    throw new BusinessException("Número {$c['palpite']} indisponível");
                }
            }
        }
    }

    /**
     * Mínimos da modalidade (nulo = sem mínimo; igual passa), sobre o que é cobrado em cada extração: por
     * prêmio compara o valor de um palpite numa colocação, por aposta o total do item.
     */
    private static function validarValorMinimo(array $jogo_info, Dinheiro $total, int $partes): void
    {
        $premio = Dinheiro::de($jogo_info['valor_minimo_premio']);
        // Multiplica o mínimo em vez de dividir o total: sem arredondamento.
        if (Dinheiro::produto($premio->paraBanco(), $partes)->maiorQue($total))
        {
            throw new BusinessException("O valor mínimo por prêmio é {$premio->formatar()} nesta modalidade. Verifique o valor, os palpites e os prêmios.");
        }
        $aposta = Dinheiro::de($jogo_info['valor_minimo_aposta']);
        if ($aposta->maiorQue($total))
        {
            throw new BusinessException("O valor mínimo por aposta é {$aposta->formatar()}. Valor apostado: {$total->formatar()}");
        }
    }

    /** $extracoes: em quantas extrações o valor é dividido; o limite vale para a parte de cada uma. */
    public static function validarLimitePalpite(PDO $conn, $modalidade_id, $area_id, $valor, int $extracoes = 1): void
    {
        $stmt = $conn->prepare(
            "SELECT COALESCE(al.limite_palpite, m.limite_palpite, 0) AS limite
             FROM cad_modalidade m
             LEFT JOIN cfg_area_limite al
                ON al.modalidade_id = m.modalidade_id AND al.area_id = :area_id
             WHERE m.modalidade_id = :mid"
        );
        $stmt->execute([':area_id' => $area_id, ':mid' => $modalidade_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $limite = Dinheiro::de($row['limite'] ?? null);
        $valor  = Dinheiro::de($valor);
        if ($row && $limite->ehPositivo() && $valor->maiorQue(Dinheiro::produto($limite->paraBanco(), $extracoes)))
        {
            $divisao = $extracoes > 1 ? " dividido em {$extracoes} extrações" : '';
            throw new BusinessException("Valor {$valor->formatar()}{$divisao} excede o limite de {$limite->formatar()} para esta modalidade");
        }
    }
}
