<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Fechamento manual do dia do vendedor autenticado.
 *
 * Fechar o dia bloqueia novas vendas (`BilheteRestService::registrar`) até o dia seguinte.
 * A trava é por data (America/Sao_Paulo): não há "reabrir" pela API (só no painel, `FechamentoReabertura`). Regras de concorrência
 * em `FechamentoDia`.
 */
class FechamentoDiaRestService
{
    /**
     * Situação do dia de hoje: `{ data, fechado, fechado_em, ja_fechado, resumo? }`.
     * Só leitura. Com o dia fechado devolve `resumo` = retrato gravado no fechamento
     * (é o que a reimpressão do comprovante usa).
     */
    public static function situacao($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            $hoje = date('Y-m-d');

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            $conn     = TTransaction::get();
            $fechamento = FechamentoDia::buscar($conn, (int) $vendedor->vendedor_id, $hoje);

            $r = self::montar($hoje, $fechamento['fechado_em'] ?? null, $fechamento !== null);
            if ($fechamento !== null)
            {
                $r['resumo'] = CaixaResumo::aplicarPermissao(
                    $fechamento['resumo'] ?? CaixaResumo::calcular($conn, $vendedor, $hoje, $hoje),
                    $vendedor->exibe_comissao
                );
            }
            TTransaction::close();

            return $r;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Fecha o dia de hoje (idempotente) e devolve o retrato do resumo gravado no fechamento.
     * `ja_fechado` indica que o dia já estava fechado (instante e resumo originais são mantidos).
     *
     * `data` (opcional, `Y-m-d`): o dia que o usuário viu na tela. Se não for hoje no servidor
     * (tela aberta desde ontem), recusa em vez de fechar um dia que ele não confirmou.
     */
    public static function fechar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            $hoje = date('Y-m-d');

            if (isset($param['data']) && $param['data'] !== $hoje)
            {
                throw new BusinessException('O dia mudou desde que a tela foi aberta. Confira e tente de novo.');
            }

            CobrancaPix::reprocessar(null, (int) $usuario_id); // Pix pago sem bilhete entra antes do retrato

            TTransaction::open('permission');
            $vendedor    = self::getVendedor($usuario_id);
            $vendedor_id = (int) $vendedor->vendedor_id;
            $conn        = TTransaction::get();

            // Espera as vendas em andamento; novas vendas esperam este commit.
            FechamentoDia::travarFechamento($conn, $vendedor_id);

            $fechou = FechamentoDia::inserir($conn, $vendedor_id, $hoje, date('Y-m-d H:i:s'));
            if ($fechou && CobrancaPix::emAberto($conn, $vendedor_id))
            {
                throw new BusinessException('Há um Pix aguardando pagamento. Espere pagar, expirar ou cancele antes de fechar o dia.');
            }
            $fechamento = FechamentoDia::buscar($conn, $vendedor_id, $hoje);
            $resumo = $fechamento['resumo'] ?? null;

            if ($resumo === null)
            {
                $resumo = CaixaResumo::calcular($conn, $vendedor, $hoje, $hoje);
                FechamentoDia::gravarResumo($conn, $vendedor_id, $hoje, $resumo);
            }

            // A trava pode ter esperado vendas: a permissão vale a de agora, não a de antes da espera.
            $exibe = $conn->prepare('SELECT exibe_comissao FROM cad_vendedor WHERE vendedor_id = :id');
            $exibe->execute([':id' => $vendedor_id]);
            $exibe_comissao = $exibe->fetchColumn() ?: null;
            TTransaction::close();

            $r = self::montar($hoje, $fechamento['fechado_em'], !$fechou);
            $r['resumo'] = CaixaResumo::aplicarPermissao($resumo, $exibe_comissao);
            return $r;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function montar(string $data, ?string $fechado_em, bool $ja_fechado): array
    {
        return [
            'data'       => $data,
            'fechado'    => $fechado_em !== null,
            'fechado_em' => $fechado_em,
            'ja_fechado' => $ja_fechado,
        ];
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        if (empty($lista)) throw new BusinessException('Vendedor não encontrado');
        return $lista[0];
    }
}
