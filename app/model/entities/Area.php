<?php


use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;

class Area extends TRecord
{
    const TABLENAME = 'cad_area';
    const PRIMARYKEY = 'area_id';
    const IDPOLICY = 'max';

    public function __construct($id = null, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('descricao');
        parent::addAttribute('ativo');
        parent::addAttribute('instantaneo_hora_inicial');
        parent::addAttribute('instantaneo_hora_final');
    }

    /**
     * Duas áreas com o mesmo nome (ativas ou não, sem diferenciar maiúsculas e espaços nas pontas) confundem os
     * combos. Só confere quem muda o nome: uma área já duplicada continua podendo ser desativada.
     */
    public function onBeforeStore($object)
    {
        $conn = TTransaction::get();
        // Um cadastro de área por vez até o commit: dois operadores não gravam o mesmo nome juntos.
        $conn->query("SELECT pg_advisory_xact_lock(hashtext('cad_area.descricao'))");
        $stmt = $conn->prepare(
            'SELECT 1 FROM cad_area WHERE upper(trim(descricao)) = upper(trim(:nome)) AND area_id <> :id
                AND NOT EXISTS (SELECT 1 FROM cad_area WHERE area_id = :id2 AND descricao = :nome2) LIMIT 1'
        );
        $id = (int) ($object->area_id ?? 0);
        $stmt->execute([':nome' => $object->descricao, ':id' => $id, ':id2' => $id, ':nome2' => $object->descricao]);
        if ($stmt->fetchColumn() !== false)
        {
            throw new BusinessException('Já existe uma área com este nome.');
        }
    }
}
