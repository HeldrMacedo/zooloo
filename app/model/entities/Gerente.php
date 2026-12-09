<?php

use Adianti\Database\TRecord;
use Adianti\Database\TTransaction;


class Gerente extends TRecord
{
    const TABLENAME = 'cad_coletor';
    const PRIMARYKEY = 'coletor_id';
    const IDPOLICY = 'max';

    /** Tabelas que saem junto com o usuário do gerente (SystemUser::delete ou cascata). */
    private const TABELAS_DO_USUARIO = [
        'system_user_group', 'system_user_unit', 'system_user_program', 'system_user_role',
        'system_user_old_password', 'system_user_area',
    ];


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

    /**
     * Desativa o gerente e solta as áreas dele (cfg_coletor_area.ativo = false), como o legado,
     * que só considera gerente ativo dono da área. Exige transação aberta.
     */
    public static function desativar(int $coletor_id): void
    {
        $conn = TTransaction::get();
        $conn->prepare("UPDATE cad_coletor SET ativo = 'N' WHERE coletor_id = ?")->execute([$coletor_id]);
        $conn->prepare('UPDATE cfg_coletor_area SET ativo = false WHERE coletor_id = ?')->execute([$coletor_id]);
    }

    /**
     * Reativa o gerente e devolve só as áreas dele que continuam sem outro gerente ativo (mesma
     * regra de areasDisponiveis). A área principal passa para a menor área recuperada.
     * Exige transação aberta.
     *
     * @return string[] descrição das áreas que ficaram com outro gerente
     */
    public static function reativar(int $coletor_id): array
    {
        $conn = TTransaction::get();
        $conn->prepare("UPDATE cad_coletor SET ativo = 'S' WHERE coletor_id = ?")->execute([$coletor_id]);
        $conn->prepare(
            'UPDATE cfg_coletor_area ca SET ativo = true
             WHERE ca.coletor_id = :cid
               AND NOT EXISTS (SELECT 1 FROM cfg_coletor_area o
                               WHERE o.area_id = ca.area_id AND o.ativo AND o.coletor_id <> :cid2)'
        )->execute([':cid' => $coletor_id, ':cid2' => $coletor_id]);

        if ($areas = self::areaIds($coletor_id)) {
            $conn->prepare('UPDATE cad_coletor SET area_id = :aid WHERE coletor_id = :cid')
                 ->execute([':aid' => min($areas), ':cid' => $coletor_id]);
        }

        $stmt = $conn->prepare(
            'SELECT a.descricao FROM cfg_coletor_area ca JOIN cad_area a ON a.area_id = ca.area_id
             WHERE ca.coletor_id = :cid AND NOT ca.ativo ORDER BY a.descricao'
        );
        $stmt->execute([':cid' => $coletor_id]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Exclui o gerente, as áreas dele e o usuário, como o legado (ColetorService.delete), mas sem
     * chegar ao erro de FK: gerente com vendedor ou movimento é recusado com mensagem de negócio.
     * Usuário com outros grupos (ex.: Administrador) fica; perde só o grupo Gerente.
     * Exige transação aberta.
     */
    public static function excluir(int $coletor_id): void
    {
        $conn = TTransaction::get();
        $gerente = self::find($coletor_id);
        if (!$gerente) {
            throw new BusinessException('Gerente não encontrado.');
        }
        $usuario_id = $gerente->usuario_id ? (int) $gerente->usuario_id : null;
        if ($usuario_id) {
            GestaoUsuarios::exigirVisivel($usuario_id);
        }

        $tabelas = self::referencias($conn, 'cad_coletor', $coletor_id, ['cfg_coletor_area']);
        if (in_array('cad_vendedor', $tabelas, true)) {
            throw new BusinessException('Gerente tem vendedores; desative em vez de excluir.');
        }
        if ($tabelas) {
            throw new BusinessException('Gerente tem movimento; desative em vez de excluir.');
        }

        $conn->prepare('DELETE FROM cfg_coletor_area WHERE coletor_id = ?')->execute([$coletor_id]);
        $conn->prepare('DELETE FROM cad_coletor WHERE coletor_id = ?')->execute([$coletor_id]);
        if (!$usuario_id) {
            return;
        }

        $outros_grupos = $conn->prepare('SELECT 1 FROM system_user_group WHERE system_user_id = ? AND system_group_id <> ? LIMIT 1');
        $outros_grupos->execute([$usuario_id, SystemGroup::GERENTE_GROUP_ID]);
        if ($outros_grupos->fetchColumn()) {
            $conn->prepare('DELETE FROM system_user_group WHERE system_user_id = ? AND system_group_id = ?')
                 ->execute([$usuario_id, SystemGroup::GERENTE_GROUP_ID]);
            return;
        }
        // Vendedor, outro gerente, pagamento ou lançamento com este usuário: o chamador desfaz a transação.
        if (self::referencias($conn, 'system_users', $usuario_id, self::TABELAS_DO_USUARIO)) {
            throw new BusinessException('O usuário do gerente está em uso em outro cadastro ou movimento; desative em vez de excluir.');
        }
        (new SystemUser($usuario_id))->delete();
    }

    /**
     * Tabelas (fora de $ignorar) com linha apontando para o registro $id de $tabela, por FK.
     * Lê as FKs do catálogo para não esquecer tabela nova. @return string[]
     */
    private static function referencias(PDO $conn, string $tabela, int $id, array $ignorar): array
    {
        $fks = $conn->prepare(
            "SELECT c.conrelid::regclass::text AS tabela, quote_ident(a.attname) AS coluna
             FROM pg_constraint c
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
             WHERE c.contype = 'f' AND c.confrelid = ?::regclass AND array_length(c.conkey, 1) = 1"
        );
        $fks->execute([$tabela]);

        $achadas = [];
        foreach ($fks->fetchAll(PDO::FETCH_ASSOC) as $fk) {
            if (in_array($fk['tabela'], $ignorar, true) || in_array($fk['tabela'], $achadas, true)) {
                continue;
            }
            $existe = $conn->prepare("SELECT 1 FROM {$fk['tabela']} WHERE {$fk['coluna']} = ? LIMIT 1");
            $existe->execute([$id]);
            if ($existe->fetchColumn()) {
                $achadas[] = $fk['tabela'];
            }
        }
        return $achadas;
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