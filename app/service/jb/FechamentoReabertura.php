<?php

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Reabertura, pelo painel, do dia que o vendedor fechou (B13): só Master e Administrador, só o dia de
 * hoje e com motivo. O fechamento anterior, com o resumo, fica em system_change_log; fechar de novo
 * grava outro resumo. O saldo da coleta não depende do fechamento e não muda.
 */
final class FechamentoReabertura
{
    public const SEM_PERMISSAO = 'Só Master e Administrador reabrem o dia.';

    public static function permitida(): bool
    {
        return in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true);
    }

    public static function exigirPermissao(): void
    {
        if (!self::permitida()) {
            throw new BusinessException(self::SEM_PERMISSAO);
        }
    }

    /** @return int[] vendedores com o dia de hoje fechado */
    public static function fechadosHoje(): array
    {
        TTransaction::open('permission');
        try {
            $stmt = TTransaction::get()->prepare('SELECT vendedor_id FROM mov_fechamento_dia WHERE data_referencia = ?');
            $stmt->execute([date('Y-m-d')]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            TTransaction::close();
            return $ids;
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** `$fechado_em` = o fechamento que o operador viu: um diálogo antigo não reabre um fechamento novo. */
    public static function reabrir(int $vendedor_id, $motivo, $fechado_em): void
    {
        self::exigirPermissao();
        $motivo = is_string($motivo) ? trim($motivo) : '';
        if ($motivo === '') {
            throw new BusinessException('Informe o motivo da reabertura.');
        }

        TTransaction::open('permission');
        try {
            $conn = TTransaction::get();
            FechamentoDia::travarFechamento($conn, $vendedor_id);
            $anterior = FechamentoDia::remover($conn, $vendedor_id, date('Y-m-d'));
            if ($anterior === null) {
                throw new BusinessException('O dia de hoje não está fechado para este vendedor.');
            }
            if ($anterior['fechado_em'] !== $fechado_em) {
                throw new BusinessException('O fechamento mudou desde que a tela foi aberta. Confira e tente de novo.');
            }
            self::registrarLog($vendedor_id, $anterior, $motivo);
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    /** Na transação da reabertura (mesmo banco da conexão `log`): ou reabre com log, ou nada muda. */
    private static function registrarLog(int $vendedor_id, array $anterior, string $motivo): void
    {
        $log = new SystemChangeLog;
        $log->logdate        = date('Y-m-d H:i:s');
        $log->log_year       = date('Y');
        $log->log_month      = date('m');
        $log->log_day        = date('d');
        $log->login          = TSession::getValue('login');
        $log->tablename      = 'mov_fechamento_dia';
        $log->primarykey     = 'vendedor_id';
        $log->pkvalue        = $vendedor_id;
        $log->operation      = 'Fechamento';
        $log->columnname     = 'Reabrir';
        $log->oldvalue       = json_encode($anterior, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $log->newvalue       = 'reaberto ' . date('Y-m-d') . "; motivo: {$motivo}";
        $log->access_ip      = $_SERVER['REMOTE_ADDR'] ?? null;
        $log->transaction_id = TTransaction::getUniqId();
        $log->session_id     = session_id();
        $log->class_name     = self::class;
        $log->php_sapi       = php_sapi_name();
        $log->store();
    }
}
