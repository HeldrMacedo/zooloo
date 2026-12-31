<?php

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Toda gravação de resultado pelo painel (lançar, limpar, encerrar e corrigir) passa por aqui: trava
 * do sorteio, recusa com prêmio pago e log. Chamar com a transação `permission` aberta.
 * Regra de negócio: docs/product-specs/dominio.md, seção "Lançamento de resultado".
 */
final class ResultadoGravacao
{
    public const PREMIO_PAGO = 'Este sorteio já tem prêmio pago: o resultado não pode ser alterado.';

    /**
     * Carrega o sorteio já travado até o fim da transação. Sem a trava, o store() de quem leu antes
     * devolveria um sorteio encerrado por outro usuário para aberto (o TRecord grava todos os campos).
     * Conflita com o `FOR SHARE` da venda (BilheteRestService::travarSorteios): espera as vendas em
     * gravação, para apurar os itens delas, e segura as novas até o commit.
     */
    public static function travar($sorteio_id): MovSorteio
    {
        $stmt = TTransaction::get()->prepare('SELECT 1 FROM mov_sorteio WHERE sorteio_id = :id FOR NO KEY UPDATE');
        $stmt->execute([':id' => (int) $sorteio_id]);
        if (!$stmt->fetchColumn()) {
            throw new BusinessException('Sorteio não encontrado.');
        }
        return new MovSorteio((int) $sorteio_id);
    }

    /** Troca os números ('' limpa) e grava o log. A trigger de mov_sorteio reapura os ganhadores. */
    public static function numeros(string $acao, MovSorteio $sorteio, string $numeros, string $classe, string $motivo = ''): void
    {
        $antes = (string) $sorteio->numeros_sorteados;
        if ($numeros !== $antes) {
            $pago = self::travarItens((int) $sorteio->sorteio_id);
            if ($antes !== '' && $pago) {
                throw new BusinessException(self::PREMIO_PAGO);
            }
        }
        $sorteio->numeros_sorteados = $numeros;
        $sorteio->store();
        self::registrarLog($acao, $sorteio, $antes, $numeros . ($motivo === '' ? '' : "; motivo: {$motivo}"), $classe);
    }

    public static function encerrar(MovSorteio $sorteio, string $classe): void
    {
        $sorteio->situacao = 'F';
        $sorteio->store();
        self::registrarLog('Encerrar', $sorteio, (string) $sorteio->numeros_sorteados, (string) $sorteio->numeros_sorteados, $classe);
    }

    /**
     * Trava os itens do sorteio e diz se algum já foi pago. O FOR UPDATE espera um pagamento em
     * andamento. PagamentoPremio::pagar trava as mesmas linhas na mesma ordem (jb_sorteio_id), e a trigger
     * de apuração as muda sem ordem: travar antes evita o deadlock também no primeiro lançamento. Olha
     * `sorteado_pago`, não `pago_em`: pagamentos antigos ficaram sem data. Prêmio de bilhete do site não conta: ele é
     * crédito em saldo, e SiteApuracao lança a diferença depois da correção.
     */
    private static function travarItens(int $sorteio_id): bool
    {
        $stmt = TTransaction::get()->prepare(
            "SELECT CASE WHEN jb.meio_pagamento = 'SALDO' THEN 'N' ELSE js.sorteado_pago END
               FROM mov_jb_sorteio js JOIN mov_jb jb ON jb.jb_id = js.jb_id
              WHERE js.sorteio_id = :id ORDER BY js.jb_sorteio_id FOR UPDATE OF js"
        );
        $stmt->execute([':id' => $sorteio_id]);
        return in_array('S', $stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** system_change_log (conexão `log`), no formato do DescarregoList::registrarLog. */
    private static function registrarLog(string $acao, MovSorteio $sorteio, string $antes, string $depois, string $classe): void
    {
        TTransaction::open('log');
        try {
            $log = new SystemChangeLog;
            $log->logdate        = date('Y-m-d H:i:s');
            $log->log_year       = date('Y');
            $log->log_month      = date('m');
            $log->log_day        = date('d');
            $log->login          = TSession::getValue('login');
            $log->tablename      = 'mov_sorteio';
            $log->primarykey     = 'sorteio_id';
            $log->pkvalue        = $sorteio->sorteio_id;
            $log->operation      = 'Resultado';
            $log->columnname     = $acao;
            $log->oldvalue       = $antes;
            $log->newvalue       = $depois;
            $log->access_ip      = $_SERVER['REMOTE_ADDR'] ?? null;
            $log->transaction_id = TTransaction::getUniqId();
            $log->session_id     = session_id();
            $log->class_name     = $classe;
            $log->php_sapi       = php_sapi_name();
            $log->store();
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }
}
