<?php

use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;


class Gerente extends TRecord
{
    const TABLENAME = 'cad_coletor';
    const PRIMARYKEY = 'coletor_id';
    const IDPOLICY = 'max';
    

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('nome');
        parent::addAttribute('area_id');
        parent::addAttribute('usuario_id');
        parent::addAttribute('acesso_web');
        parent::addAttribute('outras_areas');
        parent::addAttribute('ativo');
        
    }

    public function get_usuario()
    {
        return SystemUser::find($this->usuario_id);
    }

    public function get_area()
    {
        return Area::find($this->area_id);
    }

    /** Nomes das áreas do gerente, para a listagem. */
    public function get_areas_descricao(): string
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT a.descricao FROM cfg_coletor_area ca JOIN cad_area a ON a.area_id = ca.area_id
             WHERE ca.coletor_id = :cid AND ca.ativo ORDER BY a.descricao'
        );
        $stmt->execute([':cid' => (int) $this->coletor_id]);
        return implode(', ', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Áreas ativas do gerente (cfg_coletor_area). Exige transação aberta. @return int[] */
    public static function areaIds(int $coletor_id): array
    {
        return EscopoAcesso::areasDoColetor(TTransaction::get(), $coletor_id);
    }

    /**
     * Áreas que o gerente pode receber: as que não têm outro gerente ativo vinculado.
     * Exige transação aberta. @return array<int,string> area_id => descricao
     */
    public static function areasDisponiveis(?int $coletor_id): array
    {
        $stmt = TTransaction::get()->prepare(
            "SELECT a.area_id, a.descricao FROM cad_area a
             WHERE NOT EXISTS (SELECT 1 FROM cfg_coletor_area ca
                               WHERE ca.area_id = a.area_id AND ca.ativo AND ca.coletor_id <> :cid)
             ORDER BY a.descricao"
        );
        $stmt->execute([':cid' => (int) $coletor_id]);
        $areas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $areas[(int) $r['area_id']] = (string) $r['descricao'];
        }
        return $areas;
    }

    /**
     * Grava as áreas do gerente (substitui as atuais). Uma área tem no máximo um gerente: área de
     * outro gerente é recusada aqui e, por garantia, pelo índice uq_coletor_area_area_ativa.
     * Também atualiza a área principal (cad_coletor.area_id = menor área) e o gerente dos
     * vendedores dessas áreas (cad_vendedor.coletor_id). Exige transação aberta.
     *
     * @param int[] $areas
     */
    public static function gravarAreas(int $coletor_id, array $areas): void
    {
        $areas = array_values(array_unique(array_filter(array_map('intval', $areas))));
        if (!$areas) {
            throw new BusinessException('Selecione ao menos uma área.');
        }

        $conn = TTransaction::get();
        $in = implode(',', $areas);

        $existentes = array_map('intval', $conn->query("SELECT area_id FROM cad_area WHERE area_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
        if (count($existentes) !== count($areas)) {
            throw new BusinessException('Área inexistente.');
        }

        $stmt = $conn->prepare(
            "SELECT a.descricao, c.nome FROM cfg_coletor_area ca
             JOIN cad_area a ON a.area_id = ca.area_id
             JOIN cad_coletor c ON c.coletor_id = ca.coletor_id
             WHERE ca.ativo AND ca.coletor_id <> :cid AND ca.area_id IN ({$in})
             ORDER BY a.descricao LIMIT 1"
        );
        $stmt->execute([':cid' => $coletor_id]);
        if ($ocupada = $stmt->fetch(PDO::FETCH_ASSOC)) {
            throw new BusinessException("A área {$ocupada['descricao']} já tem o gerente {$ocupada['nome']}.");
        }

        $nome = $conn->prepare('SELECT nome FROM cad_coletor WHERE coletor_id = ?');
        $nome->execute([$coletor_id]);
        $nome = $nome->fetchColumn();

        $conn->prepare("DELETE FROM cfg_coletor_area WHERE coletor_id = :cid AND area_id NOT IN ({$in})")
             ->execute([':cid' => $coletor_id]);
        $upsert = $conn->prepare(
            'INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome) VALUES (:cid, :aid, true, :nome)
             ON CONFLICT (coletor_id, area_id) DO UPDATE SET ativo = true, nome = EXCLUDED.nome'
        );
        foreach ($areas as $area_id) {
            $upsert->execute([':cid' => $coletor_id, ':aid' => $area_id, ':nome' => $nome]);
        }

        $conn->prepare('UPDATE cad_coletor SET area_id = :aid WHERE coletor_id = :cid')
             ->execute([':aid' => min($areas), ':cid' => $coletor_id]);
        $conn->prepare("UPDATE cad_vendedor SET coletor_id = :cid WHERE area_id IN ({$in}) AND coletor_id <> :cid2")
             ->execute([':cid' => $coletor_id, ':cid2' => $coletor_id]);
    }

    /** Gerente ativo da área, se houver. Exige transação aberta. */
    public static function daArea(int $area_id): ?int
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT coletor_id FROM cfg_coletor_area WHERE area_id = :aid AND ativo LIMIT 1'
        );
        $stmt->execute([':aid' => $area_id]);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }
}