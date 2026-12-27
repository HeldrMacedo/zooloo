<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TRepository;
use Adianti\Database\TTransaction;

/** Avisos da banca para o vendedor autenticado. Regra em app/service/jb/Circular.php. */
class CircularRestService
{
    /** Sem parâmetros. Usuário sem vendedor ativo (coletor) recebe a lista vazia. */
    public static function pendentes($param)
    {
        return self::executar($param, fn (PDO $conn, int $usuario_id, $vendedor) => [
            'circulares' => $vendedor ? Circular::pendentes($conn, $usuario_id, (int) $vendedor->area_id) : [],
        ]);
    }

    /** Body: `{ circular_id, versao }`, como vieram de `pendentes`. Repetir devolve o mesmo. */
    public static function marcarLida($param)
    {
        $id = filter_var($param['circular_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        return self::executar($param, function (PDO $conn, int $usuario_id, $vendedor) use ($id, $param) {
            if (!$vendedor) throw new BusinessException('Vendedor não encontrado');
            if (!$id) throw new BusinessException('Aviso não encontrado.');
            Circular::marcarLida($conn, $id, $param['versao'] ?? null, $usuario_id, (int) $vendedor->area_id);
            return ['circular_id' => $id, 'lida' => true];
        });
    }

    private static function executar($param, callable $fn): array
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            TTransaction::open('permission');
            $criteria = new TCriteria;
            $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
            $criteria->add(new TFilter('ativo', '=', 'S'));
            $vendedores = (new TRepository('Vendedor'))->load($criteria);
            $resposta = $fn(TTransaction::get(), (int) $usuario_id, $vendedores[0] ?? null);
            TTransaction::close();
            return $resposta;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }
}
