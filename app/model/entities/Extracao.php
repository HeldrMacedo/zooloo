<?php

use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;

class Extracao extends TRecord
{
    const TABLENAME = 'cad_extracao';
    const PRIMARYKEY = 'extracao_id';
    const IDPOLICY = 'max';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('filtro_banca');
        parent::addAttribute('descricao');
        parent::addAttribute('descricao_mobile');
        parent::addAttribute('hora_limite');
        parent::addAttribute('segunda');
        parent::addAttribute('terca');
        parent::addAttribute('quarta');
        parent::addAttribute('quinta');
        parent::addAttribute('sexta');
        parent::addAttribute('sabado');
        parent::addAttribute('domingo');
        parent::addAttribute('premiacao_maxima');
        parent::addAttribute('ultimo_sorteio_numero');
        parent::addAttribute('gerar_restante');
        parent::addAttribute('ativo');
        parent::addAttribute('dia_sorteio_inicial');
        parent::addAttribute('extracao_instantanea');
        parent::addAttribute('calculo_id');


    }

    /**
     * A trigger de cad_extracao muda ou apaga vários sorteios abertos de uma vez. Travados aqui em ordem
     * de id, como na venda (BilheteRestService::travarSorteios), as duas não entram em deadlock.
     */
    public function onBeforeStore($object)
    {
        // Quininha, Seninha e Lotinha gravam 0: a premiação delas não usa este campo.
        // Inativa não vende: um cadastro antigo fora da faixa ainda pode ser desativado.
        if ((int) $object->filtro_banca === 1 && ($object->ativo === 'S' || empty($object->extracao_id))
            && filter_var($object->premiacao_maxima, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]) === false)
        {
            throw new BusinessException('Prêmio Máximo deve ser de 1 a 10.');
        }
        if (!empty($object->extracao_id)) {
            TTransaction::get()->prepare(
                "SELECT 1 FROM mov_sorteio WHERE extracao_id = :id AND situacao = 'A' ORDER BY sorteio_id FOR NO KEY UPDATE"
            )->execute([':id' => $object->extracao_id]);
        }
    }
}