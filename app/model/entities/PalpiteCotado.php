<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TRecord;

class PalpiteCotado extends TRecord
{
    const TABLENAME = 'cfg_palpite_cotado';
    const PRIMARYKEY = 'palpite_cotado_id';
    const IDPOLICY = 'max';

    /**
     * Jogos de JB cujo palpite a trigger grava na própria modalidade, com tamanho_max dígitos.
     * MI/CI/MC/MCI/MCD/CD gravam na modalidade de Milhar/Centena/Dezena; duque/terno gravam
     * `01x14`: a cotação deles é cadastrada na Milhar, Centena ou Dezena.
     */
    const JOGOS = ['M', 'C', 'D', 'G', 'MB', 'MBP'];

    public function __construct($id = null, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('modalidade_id');
        parent::addAttribute('palpite');
        parent::addAttribute('cotacao');
        parent::addAttribute('ativo');
    }

    public function get_modalidade()
    {
        return Modalidade::find($this->modalidade_id);
    }

    /** Modalidades de JB ativas, com multiplicador, de jogo de palpite simples (JOGOS). */
    public static function criteriaModalidades(): TCriteria
    {
        $jogos = implode(', ', array_map(fn ($j) => "'{$j}'", self::JOGOS));
        $criteria = Modalidade::criteriaJb();
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $criteria->add(new TFilter('multiplicador', 'IS NOT', NULL));
        $criteria->add(new TFilter('jogo_id', 'IN', "(SELECT jogo_id FROM int_jogo WHERE trim(abreviacao) IN ({$jogos}))"));
        return $criteria;
    }

    /** Palpite com o tamanho do jogo da modalidade (grupo de 01 a 25). Lança Exception se inválido. */
    public static function validarPalpite(Modalidade $modalidade, string $palpite): void
    {
        $jogo = $modalidade->get_jogo();
        if (!$jogo || (int) $jogo->filtro_banca !== IntJogo::FILTRO_BANCA_JB || !in_array(trim($jogo->abreviacao), self::JOGOS, true))
        {
            throw new Exception('Esta modalidade não aceita Palpite Cotado.');
        }
        $tamanho = (int) $jogo->tamanho_max;
        if (!preg_match('/^\d{' . $tamanho . '}$/', $palpite))
        {
            throw new Exception("Palpite de {$jogo->descricao} tem {$tamanho} dígitos.");
        }
        if (trim($jogo->abreviacao) === 'G' && ((int) $palpite < 1 || (int) $palpite > 25))
        {
            throw new Exception('Grupo vai de 01 a 25.');
        }
    }
}