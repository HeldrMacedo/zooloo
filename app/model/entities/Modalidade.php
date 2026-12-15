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