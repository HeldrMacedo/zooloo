<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class SorteioRestService
{
    /**
     * Sorteios vendáveis da área do vendedor autenticado na data pedida (padrão: hoje).
     * Regra de "vendável" em SorteioDisponibilidade: situacao = 'A', extração ativa e ligada à
     * área, e data_sorteio + hora_limite ainda no futuro (America/Sao_Paulo).
     * Data anterior a hoje é recusada.
     */
    public static function abertos($param)
    {
        try {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) {
                throw new BusinessException('Usuário não autenticado');
            }

            $data_sorteio = self::validarData($param['data']['data_sorteio'] ?? self::hoje());
            $filtro_banca = self::filtroBanca($param);

            TTransaction::open('permission');
            $conn = TTransaction::get();
            $vendedor = self::getVendedor($usuario_id);

            if (SorteioDisponibilidade::dataAnteriorAHoje($conn, $data_sorteio)) {
                throw new BusinessException('Data do sorteio não pode ser anterior a hoje');
            }

            $rows = SorteioDisponibilidade::listarAbertos($conn, (int) $vendedor->area_id, $data_sorteio, $filtro_banca);
            TTransaction::close();

            $sorteios = [];
            foreach ($rows as $row) {
                $minutos_restantes = self::minutosAteHoraLimite($row['data_sorteio'], $row['hora_limite']);
                $sorteios[] = [
                    'sorteio_id' => (int) $row['sorteio_id'],
                    'sorteio_numero' => (int) $row['sorteio_numero'],
                    'data_sorteio' => $row['data_sorteio'],
                    'hora_sorteio' => $row['hora_sorteio'],
                    'situacao' => $row['situacao'],
                    'extracao_id' => (int) $row['extracao_id'],
                    'descricao_mobile' => $row['extracao_descricao'],
                    'descricao' => $row['extracao_descricao_completa'],
                    'hora_limite' => $row['hora_limite'],
                    'extracao_instantanea' => $row['extracao_instantanea'],
                    'premiacao_maxima' => (int) $row['premiacao_maxima'],
                    'minutos_restantes' => $minutos_restantes,
                    'urgente' => $minutos_restantes <= 30,
                ];
            }

            return $sorteios;
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Datas (Y-m-d, crescentes) com ao menos um sorteio vendável do jogo (`filtro_banca`,
     * padrão 1) na área do vendedor. Alimenta o calendário do app.
     */
    public static function datas($param)
    {
        try {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) {
                throw new BusinessException('Usuário não autenticado');
            }
            $filtro_banca = self::filtroBanca($param);

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $datas = SorteioDisponibilidade::listarDatas(TTransaction::get(), (int) $vendedor->area_id, $filtro_banca);
            TTransaction::close();

            return $datas;
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function hoje(): string
    {
        return (new \DateTime('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    }

    /** 1 = Jogo do Bicho, 2 = Quininha, 3 = Seninha, 4 = Lotinha. App antigo não manda: JB. */
    private static function filtroBanca($param): int
    {
        $valor = $param['data']['filtro_banca'] ?? $param['filtro_banca'] ?? 1;
        $filtro = filter_var($valor, FILTER_VALIDATE_INT);
        if ($filtro === false || $filtro < 1 || $filtro > 4) {
            throw new BusinessException('filtro_banca inválido');
        }
        return $filtro;
    }

    private static function validarData($data): string
    {
        $d = is_string($data) ? \DateTime::createFromFormat('!Y-m-d', $data) : false;
        if (!$d || $d->format('Y-m-d') !== $data) {
            throw new BusinessException('data_sorteio inválida');
        }
        return $data;
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista)) {
            throw new BusinessException('Vendedor não encontrado');
        }
        return $lista[0];
    }

    private static function minutosAteHoraLimite($data_sorteio, $hora_limite)
    {
        $fuso = new \DateTimeZone('America/Sao_Paulo');
        $agora = new \DateTime('now', $fuso);
        $limite = \DateTime::createFromFormat('Y-m-d H:i:s', $data_sorteio . ' ' . $hora_limite, $fuso);
        if (!$limite) {
            return 0;
        }
        if ($agora >= $limite) {
            return 0;
        }
        $diff = $agora->diff($limite);
        return ($diff->days * 24 * 60) + ($diff->h * 60) + $diff->i;
    }
}
