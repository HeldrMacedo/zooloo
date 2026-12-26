<?php

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Cancelamento de bilhete instantâneo pelo painel (B16), só Master e Administrador. O app não
 * cancela (PosVenda::motivoNaoCancela). Premiado nunca é cancelado (como no legado), então um
 * cancelado não sobra consumindo o limite diário do jogo.
 */
final class CancelamentoPainel
{
    public static function permitido(): bool
    {
        return in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true);
    }

    public static function cancelar(int $jbId, $motivo): void
    {
        if (!self::permitido()) {
            throw new BusinessException('Só Master e Administrador cancelam bilhetes.');
        }
        $motivo = PosVenda::motivoCancelamento($motivo);

        TTransaction::open('permission');
        try {
            $conn = TTransaction::get();
            // Mesma ordem de travas do app e do pagamento: linha do bilhete, depois a do fechamento.
            $stmt = $conn->prepare('SELECT vendedor_id, cancelado, data_hora FROM mov_jb WHERE jb_id = ? FOR UPDATE');
            $stmt->execute([$jbId]);
            $jb = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$jb) {
                throw new BusinessException('Bilhete não encontrado.');
            }
            FechamentoDia::travarVenda($conn, (int) $jb['vendedor_id']);

            $stmt = $conn->prepare(
                'SELECT js.sorteado, e.extracao_instantanea
                   FROM mov_jb_sorteio js
                   JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                   JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                  WHERE js.jb_id = ?'
            );
            $stmt->execute([$jbId]);
            $erro = PosVenda::motivoNaoCancelaPainel(
                $jb,
                $stmt->fetchAll(PDO::FETCH_ASSOC),
                FechamentoDia::diaFechado($conn, (int) $jb['vendedor_id'], date('Y-m-d', strtotime($jb['data_hora'])))
            );
            if ($erro !== null) {
                throw new BusinessException($erro);
            }

            $agora = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
            $conn->prepare("UPDATE mov_jb SET cancelado = 'S', cancelado_motivo = ?, data_cancelamento = ? WHERE jb_id = ?")
                ->execute([$motivo, $agora, $jbId]);
            CobrancaPix::estornarBilhete($conn, $jbId);
            self::registrarLog($jbId, $motivo);
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** Quem cancelou: system_change_log (conexão `log`), como o ResultadoGravacao. */
    private static function registrarLog(int $jbId, string $motivo): void
    {
        TTransaction::open('log');
        try {
            $log = new SystemChangeLog;
            $log->logdate        = date('Y-m-d H:i:s');
            $log->log_year       = date('Y');
            $log->log_month      = date('m');
            $log->log_day        = date('d');
            $log->login          = TSession::getValue('login');
            $log->tablename      = 'mov_jb';
            $log->primarykey     = 'jb_id';
            $log->pkvalue        = $jbId;
            $log->operation      = 'Cancelamento';
            $log->columnname     = 'cancelado';
            $log->oldvalue       = 'N';
            $log->newvalue       = "S: {$motivo}";
            $log->access_ip      = $_SERVER['REMOTE_ADDR'] ?? null;
            $log->transaction_id = TTransaction::getUniqId();
            $log->session_id     = session_id();
            $log->class_name     = self::class;
            $log->php_sapi       = php_sapi_name();
            $log->store();
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }
}
