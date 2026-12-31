<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;

class Modalidade extends TRecord
{
    const TABLENAME = 'cad_modalidade';
    const PRIMARYKEY = 'modalidade_id';
    const IDPOLICY = 'max';

    const MILHAR_INSTANTANEA    = 22;
    const CENTENA_INSTANTANEA   = 38;
    const DEZENA_INSTANTANEA    = 39;
    const GRUPO_INSTANTANEO     = 40;
    /** Jogos instantâneos (tipo de jogo 5, "Mod. Instantânea"). */
    const INSTANTANEOS          = [22, 38, 39, 40];
    const MILHAR_MOTO_01        = 34;
    const MILHAR_MOTO_02        = 35;
    const MILHAR_MOTO_03        = 36;
    /** Chave base de pg_advisory_xact_lock que serializa a edição de cartelas por banca (+ filtro_banca). */
    const TRAVA_BANCA           = 7202100;

    public function __construct($id = null, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('jogo_id');
        parent::addAttribute('ordem');
        parent::addAttribute('apresentacao');
        parent::addAttribute('multiplicador');
        parent::addAttribute('limite_descarga');
        parent::addAttribute('limite_palpite');
        parent::addAttribute('limite_aceite');
        parent::addAttribute('ativo');
        parent::addAttribute('multiplicador_colocacao_01');
        parent::addAttribute('multiplicador_colocacao_02');
        parent::addAttribute('multiplicador_colocacao_03');
        parent::addAttribute('multiplicador_colocacao_04');
        parent::addAttribute('multiplicador_colocacao_05');
        parent::addAttribute('limite_min_sorteio_diario');
        parent::addAttribute('limite_min_sorteio_colocacao_diario');
        parent::addAttribute('qtd_dezenas_grade');
        parent::addAttribute('qtd_premios');
        parent::addAttribute('qtd_max_palpites');
        parent::addAttribute('valor_minimo_premio');
        parent::addAttribute('valor_minimo_aposta');
    }

    /** Valor mínimo digitado no painel: vazio ou zero = sem mínimo (nulo). */
    public static function valorMinimo($valor)
    {
        $minimo = Dinheiro::de($valor);
        if ($minimo->centavos() < 0) {
            throw new BusinessException('Valor mínimo não pode ser negativo.');
        }
        return $minimo->ehZero() ? null : $minimo->paraBanco();
    }

    /**
     * Quininha/Seninha/Lotinha: o vendedor marca "Qtd Números" (multiplicador) dezenas numa
     * cartela de 01 a qtd_dezenas_grade. Marcar a cartela inteira sempre ganha e marcar menos que
     * $minimo (CartelaDezenas::minimoDezenas) nunca ganha.
     */
    public static function validarCartela($qtdNumeros, $qtdDezenasGrade, int $minimo): void
    {
        $qtd   = (int) $qtdNumeros;
        $grade = (int) $qtdDezenasGrade;
        // A venda lê numeric::int (arredonda); aqui (int) trunca: fração faria cadastro e venda divergirem.
        if ((float) $qtdNumeros !== (float) $qtd) {
            throw new Exception('Qtd Números deve ser um número inteiro.');
        }
        if ($grade < 1 || $grade > 99) {
            throw new Exception('Números na cartela deve ser de 1 a 99.');
        }
        if ($qtd < 1) {
            throw new Exception('Informe a Qtd Números da modalidade.');
        }
        if ($qtd >= $grade) {
            throw new Exception("Qtd Números ({$qtd}) precisa ser menor que os números da cartela ({$grade}).");
        }
        if ($qtd < $minimo) {
            throw new Exception("Qtd Números ({$qtd}) abaixo do mínimo de {$minimo}: a cartela nunca ganharia.");
        }
        if ($qtd > CartelaDezenas::MAX_DEZENAS) {
            throw new Exception("Qtd Números ({$qtd}) passa do máximo de " . CartelaDezenas::MAX_DEZENAS . ' dezenas por cartela.');
        }
    }

    /**
     * CR-05: a cartela precisa ter chance de prêmio e de não ganhar, nas faixas que a trigger paga
     * (CartelaDezenas::validarFaixas), sobre o universo real do sorteio: a maior cartela da banca,
     * com a grade nova desta modalidade no lugar da antiga. Mudar esse universo também muda os
     * acertos possíveis das demais modalidades ativas; se alguma que valia deixaria de valer, recusa
     * (nunca corrige a outra em silêncio). O universo não muda com aposta em aberto na banca: a
     * chance de quem já apostou é a da venda (B30). Com `$ativa = false` só essas checagens de
     * impacto rodam (a modalidade desligada não vende, mas conta no universo).
     * Edições da mesma banca se serializam por trava de transação. Usa a transação aberta.
     */
    public static function validarFaixasDaBanca(string $sigla, int $filtro_banca, int $modalidade_id, $qtdNumeros, $qtdDezenasGrade, array $premios, bool $ativa = true): void
    {
        $qtd   = (int) $qtdNumeros;
        $grade = (int) $qtdDezenasGrade;

        // Sem a trava, duas edições simultâneas das maiores grades enxergam uma à outra e ninguém valida.
        $conn = TTransaction::get();
        $conn->prepare('SELECT pg_advisory_xact_lock(:chave)')->execute([':chave' => self::TRAVA_BANCA + $filtro_banca]);

        $stmt = $conn->prepare(
            'SELECT m.modalidade_id, m.apresentacao, m.ativo, m.qtd_dezenas_grade, m.multiplicador::int AS qtd,
                    m.multiplicador_colocacao_01 AS c1, m.multiplicador_colocacao_02 AS c2, m.multiplicador_colocacao_03 AS c3
               FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
              WHERE j.filtro_banca = :filtro'
        );
        $stmt->execute([':filtro' => $filtro_banca]);
        $linhas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if ($modalidade_id && !in_array($modalidade_id, array_map('intval', array_column($linhas, 'modalidade_id')), true)) {
            throw new BusinessException('Modalidade não pertence a este jogo.');
        }
        $outras = array_values(array_filter($linhas, fn ($l) => (int) $l['modalidade_id'] !== $modalidade_id));
        $gradeOutras = (int) max(array_merge([0], array_column($outras, 'qtd_dezenas_grade')));
        $antes  = (int) max(array_merge([0], array_column($linhas, 'qtd_dezenas_grade')));
        $depois = max($grade, $gradeOutras);

        if ($ativa) {
            CartelaDezenas::validarFaixas($sigla, $qtd, $depois, $premios);
        }
        if ($depois === $antes) {
            return;
        }
        self::exigirSemApostaAberta($filtro_banca, $antes);

        foreach ($outras as $o) {
            if (trim((string) $o['ativo']) !== 'S' || (int) $o['qtd'] < 1) {
                continue;
            }
            $premiosOutra = [$o['c1'], $o['c2'], $o['c3']];
            try {
                CartelaDezenas::validarFaixas($sigla, (int) $o['qtd'], $antes, $premiosOutra);
            } catch (BusinessException $e) {
                continue; // já era incompatível: o diagnóstico lista, esta edição não é a causa
            }
            try {
                CartelaDezenas::validarFaixas($sigla, (int) $o['qtd'], $depois, $premiosOutra);
            } catch (BusinessException $e) {
                throw new BusinessException(
                    "Com {$grade} números na cartela, o sorteio passaria a sair de 01 a {$depois} e deixaria a modalidade "
                    . "{$o['apresentacao']} inválida: " . $e->getMessage()
                );
            }
        }
    }

    /** Aposta em aberto = sorteio aberto e bilhete não cancelado, da banca ou do site. */
    private static function exigirSemApostaAberta(int $filtro_banca, int $universo): void
    {
        $stmt = TTransaction::get()->prepare(
            "SELECT 1 FROM mov_jb_sorteio i
               JOIN mov_jb b ON b.jb_id = i.jb_id AND b.cancelado = 'N'
               JOIN mov_sorteio s ON s.sorteio_id = i.sorteio_id AND s.situacao = 'A'
               JOIN cad_extracao e ON e.extracao_id = s.extracao_id AND e.filtro_banca = :filtro
             UNION ALL
             SELECT 1 FROM site.mov_jb_sorteio i
               JOIN site.mov_jb b ON b.jb_id = i.jb_id AND b.cancelado = 'N'
               JOIN site.mov_sorteio s ON s.sorteio_id = i.sorteio_id AND s.situacao = 'A'
               JOIN cad_extracao e ON e.extracao_id = s.extracao_id AND e.filtro_banca = :filtro_site
              LIMIT 1"
        );
        $stmt->execute([':filtro' => $filtro_banca, ':filtro_site' => $filtro_banca]);
        if ($stmt->fetchColumn()) {
            throw new BusinessException(
                "Há apostas em aberto neste jogo: a maior cartela ({$universo} números) não pode mudar, porque "
                . 'mudaria a chance de quem já apostou. Aguarde o encerramento desses sorteios.'
            );
        }
    }

    /**
     * Somente leitura: modalidades de Quininha/Seninha/Lotinha cuja configuração hoje seria recusada
     * por CartelaDezenas::validarFaixas (sem chance de prêmio, prêmio garantido ou universo menor que
     * o sorteio). Roda antes de ativar o bloqueio na venda; não altera modalidade nem bilhete.
     * Devolve [modalidade_id, sigla, apresentacao, ativo, qtd, grade, universo, problema]. Usa a transação aberta.
     */
    public static function diagnosticarCartelas(): array
    {
        $linhas = TTransaction::get()->query(
            "SELECT trim(j.abreviacao) AS sigla, j.filtro_banca, m.modalidade_id, m.apresentacao, m.ativo,
                    m.multiplicador::int AS qtd, m.qtd_dezenas_grade AS grade,
                    m.multiplicador_colocacao_01 AS c1, m.multiplicador_colocacao_02 AS c2, m.multiplicador_colocacao_03 AS c3
               FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
              WHERE trim(j.abreviacao) IN ('QUI', 'SEN', 'LOT') ORDER BY j.filtro_banca, m.modalidade_id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $universo = [];
        foreach ($linhas as $l) {
            $universo[$l['filtro_banca']] = max($universo[$l['filtro_banca']] ?? 0, (int) $l['grade']);
        }

        $achados = [];
        foreach ($linhas as $l) {
            try {
                CartelaDezenas::validarFaixas($l['sigla'], (int) $l['qtd'], $universo[$l['filtro_banca']], [$l['c1'], $l['c2'], $l['c3']]);
            } catch (BusinessException $e) {
                $achados[] = [
                    'modalidade_id' => (int) $l['modalidade_id'], 'sigla' => $l['sigla'], 'apresentacao' => $l['apresentacao'],
                    'ativo' => trim((string) $l['ativo']), 'qtd' => (int) $l['qtd'], 'grade' => (int) $l['grade'],
                    'universo' => $universo[$l['filtro_banca']], 'problema' => $e->getMessage(),
                ];
            }
        }
        return $achados;
    }

    /**
     * Maior cartela das modalidades da banca (loterias de dezenas): a faixa do resultado é de 01 até
     * ela. 0 sem modalidade cadastrada. Usa a transação aberta.
     */
    public static function gradeDaBanca(int $filtro_banca): int
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT MAX(m.qtd_dezenas_grade) FROM cad_modalidade m
               JOIN int_jogo j ON j.jogo_id = m.jogo_id WHERE j.filtro_banca = :filtro'
        );
        $stmt->execute([':filtro' => $filtro_banca]);
        return (int) $stmt->fetchColumn();
    }

    /** Critério dos combos de configuração: só modalidades de JB (`int_jogo.filtro_banca = 1`). */
    public static function criteriaJb(): TCriteria
    {
        $criteria = new TCriteria;
        $criteria->add(new TFilter('jogo_id', 'IN', '(SELECT jogo_id FROM int_jogo WHERE filtro_banca = ' . IntJogo::FILTRO_BANCA_JB . ')'));
        return $criteria;
    }

    /**
     * Critério do combo de Área Cotação: modalidades de JB em que `func_trg_mv_jb_sorteio_atualiza_palpites`
     * troca o multiplicador pela cotação. Ficam fora o Bilhetinho (prêmio pelos multiplicadores por
     * colocação), os compostos MI/CI/MC/MCI/MCD/CD (`informar_valores_modalidade = 'N'`: usam a cotação
     * da Milhar/Centena/Dezena) e modalidades sem multiplicador.
     */
    public static function criteriaCotacao(): TCriteria
    {
        $criteria = self::criteriaJb();
        $criteria->add(new TFilter('jogo_id', 'IN', "(SELECT jogo_id FROM int_jogo WHERE informar_valores_modalidade = 'S' AND trim(abreviacao) <> 'BIL')"));
        $criteria->add(new TFilter('multiplicador', 'IS NOT', NULL));
        return $criteria;
    }

    /** Modalidade de JB vizinha na ordenação (anterior com '<', posterior com '>'), ou null. */
    public function vizinhaJb(string $sentido): ?Modalidade
    {
        $criteria = self::criteriaJb();
        $criteria->add(new TFilter('ordem', $sentido, $this->ordem));
        $criteria->setProperty('order', 'ordem');
        $criteria->setProperty('direction', $sentido === '<' ? 'desc' : 'asc');
        $criteria->setProperty('limit', 1);
        return self::getObjects($criteria)[0] ?? null;
    }

    public function get_jogo()
    {
        return IntJogo::find($this->jogo_id);
    }
}