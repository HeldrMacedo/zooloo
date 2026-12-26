<?php

use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Venda aguardando o Pix (`mov_pix_cobranca`, ADR-003). O bilhete só entra em `mov_jb` depois que o
 * `payment_check` confirma o pagamento:
 *
 *   PENDENTE -> CONFIRMANDO -> PAGA (bilhete emitido) -> ESTORNAR (bilhete cancelado)
 *                           -> ESTORNAR (emissão recusada: hora-limite, dia fechado...) -> ESTORNADA
 *   PENDENTE -> CANCELADA -> ESTORNAR (pago depois de cancelar)
 *
 * "Expirada" é a PENDENTE depois de `expira_em`: nada foi reservado, então não há o que liberar. O aviso
 * que chega atrasado ainda emite o bilhete se o sorteio estiver aberto (decisão da banca, 2026-12-26).
 */
final class CobrancaPix
{
    public const PRAZO_SEGUNDOS = 300;
    public const VALOR_MINIMO   = '1.00';

    public const STATUS = [
        'ESTORNAR'    => 'Pago — estornar',
        'ESTORNADA'   => 'Estornada',
        'PAGA'        => 'Paga',
        'CONFIRMANDO' => 'Paga, emitindo bilhete',
        'PENDENTE'    => 'Aguardando ou expirada',
        'CANCELADA'   => 'Cancelada',
    ];

    public static function porChave(PDO $conn, int $vendedor_id, string $chave): ?array
    {
        $stmt = $conn->prepare('SELECT * FROM mov_pix_cobranca WHERE vendedor_id = ? AND chave_idempotencia = ?');
        $stmt->execute([$vendedor_id, $chave]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Grava a cobrança. O link é criado depois do commit (`gerarLink`): sem HTTP com as travas da venda. */
    public static function inserir(PDO $conn, int $vendedor_id, int $usuario_id, string $chave, array $pedido, Dinheiro $valor): array
    {
        $agora = time();
        $stmt = $conn->prepare(
            'INSERT INTO mov_pix_cobranca (order_nsu, vendedor_id, usuario_id, chave_idempotencia, pedido, valor, criado_em, expira_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING *'
        );
        $stmt->execute([
            'zoo-' . bin2hex(random_bytes(16)), $vendedor_id, $usuario_id, $chave,
            json_encode($pedido, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $valor->paraBanco(),
            date('Y-m-d H:i:s', $agora), date('Y-m-d H:i:s', $agora + self::PRAZO_SEGUNDOS),
        ]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Cria o link. Se falhar, ninguém recebeu a URL: a cobrança é cancelada e o app pode tentar de novo. */
    public static function gerarLink(array $cobranca): array
    {
        try
        {
            $cobranca['url'] = InfinitePay::criarLink(
                $cobranca['order_nsu'], Dinheiro::de($cobranca['valor']), $cobranca['expira_em'], self::comprador((int) $cobranca['vendedor_id'])
            );
        }
        catch (Exception $e)
        {
            error_log('[pix] ' . $e->getMessage());
            self::executar(
                "UPDATE mov_pix_cobranca SET status = 'CANCELADA', motivo = 'Falha ao gerar o link' WHERE cobranca_id = ? AND status = 'PENDENTE'",
                [$cobranca['cobranca_id']]
            );
            throw new BusinessException('Não foi possível gerar o Pix. Tente de novo ou escolha outro meio de pagamento.');
        }
        self::executar('UPDATE mov_pix_cobranca SET url = ? WHERE cobranca_id = ?', [$cobranca['url'], $cobranca['cobranca_id']]);
        return $cobranca;
    }

    /**
     * O checkout exige contato antes do pagamento: vai o do vendedor, com o e-mail da banca. O que faltar no cadastro
     * fica para digitar no checkout.
     *
     * @return array<string,string>
     */
    private static function comprador(int $vendedor_id): array
    {
        $v = self::linha('SELECT nome, telefone, (SELECT email FROM cfg_parametros ORDER BY parametros_id LIMIT 1) AS email
                            FROM cad_vendedor WHERE vendedor_id = ?', [$vendedor_id]) ?? [];
        return array_filter([
            'name'         => trim((string) ($v['nome'] ?? '')),
            'email'        => (string) filter_var(trim((string) ($v['email'] ?? '')), FILTER_VALIDATE_EMAIL),
            'phone_number' => empty($v['telefone']) ? '' : "+55{$v['telefone']}",
        ]);
    }

    /** Situação para o app. `segundos_restantes` vem do servidor: o relógio do aparelho não conta. */
    public static function resposta(array $c): array
    {
        $restantes = max(0, (int) strtotime($c['expira_em']) - time());
        $situacao = match ($c['status']) {
            'PENDENTE'    => $restantes > 0 ? 'aguardando' : 'expirada',
            'CONFIRMANDO' => 'confirmando',
            'PAGA'        => 'paga',
            'CANCELADA'   => 'cancelada',
            default       => 'estorno',
        };
        return [
            'chave_idempotencia' => $c['chave_idempotencia'],
            'situacao'           => $situacao,
            'valor'              => Dinheiro::de($c['valor'])->paraFloat(),
            'url'                => $situacao === 'aguardando' ? $c['url'] : null,
            'segundos_restantes' => $restantes,
            'motivo'             => $c['motivo'],
        ];
    }

    /**
     * Aviso de pagamento (webhook ou volta do checkout). O conteúdo não é confiável: só serve para
     * perguntar à InfinitePay. Devolve o código HTTP; com 400 a InfinitePay reenvia.
     */
    public static function receberAviso(array $dados): int
    {
        $campos = [$dados['order_nsu'] ?? null, $dados['transaction_nsu'] ?? null, $dados['invoice_slug'] ?? $dados['slug'] ?? null];
        foreach ($campos as $valor)
        {
            if (!is_string($valor) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $valor)) return 400;
        }
        try
        {
            return self::confirmar(...$campos) ? 200 : 400;
        }
        catch (Throwable $e)
        {
            error_log('[pix] aviso: ' . $e->getMessage());
            return 400; // a InfinitePay só documenta reenvio para 400
        }
    }

    /** `false` = cobrança desconhecida ou pagamento não confirmado. Repetir o aviso não muda nada. */
    private static function confirmar(string $order_nsu, string $transaction_nsu, string $slug): bool
    {
        $cobranca = self::linha('SELECT * FROM mov_pix_cobranca WHERE order_nsu = ?', [$order_nsu]);
        if (!$cobranca) return false;

        if ($cobranca['transaction_nsu'] !== $transaction_nsu)
        {
            $pagamento = InfinitePay::consultar($order_nsu, $transaction_nsu, $slug);
            if ($pagamento === null) return false;

            $recusa = null;
            if ($pagamento['capture_method'] !== 'pix') $recusa = 'Pago com cartão';
            elseif (Dinheiro::de($cobranca['valor'])->maiorQue($pagamento['valor'])) $recusa = 'Pago valor menor que o cobrado';

            // Um UPDATE só: o cancelamento do vendedor ou entra antes (e vira estorno) ou não acha mais a PENDENTE.
            $mudou = self::executar(
                "UPDATE mov_pix_cobranca
                    SET motivo = CASE WHEN status = 'CANCELADA' THEN 'Pago depois de cancelada' ELSE CAST(:recusa AS varchar) END,
                        status = CASE WHEN status = 'CANCELADA' OR CAST(:recusa2 AS varchar) IS NOT NULL THEN 'ESTORNAR' ELSE 'CONFIRMANDO' END,
                        transaction_nsu = :nsu, slug = :slug, capture_method = :meio, valor_pago = :valor, pago_em = :agora
                  WHERE cobranca_id = :id AND status IN ('PENDENTE', 'CANCELADA')",
                [
                    ':recusa' => $recusa, ':recusa2' => $recusa, ':nsu' => $transaction_nsu, ':slug' => $slug,
                    ':meio' => substr($pagamento['capture_method'], 0, 30), ':valor' => $pagamento['valor']->paraBanco(),
                    ':agora' => date('Y-m-d H:i:s'), ':id' => $cobranca['cobranca_id'],
                ]
            );
            if ($mudou === 0) self::registrarRepetido((int) $cobranca['cobranca_id'], $transaction_nsu, $slug, $pagamento);
        }
        self::emitir((int) $cobranca['cobranca_id']);
        return true;
    }

    /**
     * Outro pagamento do mesmo link (sem chave de API ele não é de pagamento único). Vira uma linha própria em
     * ESTORNAR; o UNIQUE da chave segura o aviso repetido.
     *
     * @param array{capture_method:string, valor:Dinheiro} $pagamento
     */
    private static function registrarRepetido(int $cobranca_id, string $transaction_nsu, string $slug, array $pagamento): void
    {
        $chave = 'repetido-' . substr(hash('sha256', "{$cobranca_id}|{$transaction_nsu}"), 0, 40);
        $agora = date('Y-m-d H:i:s');
        self::executar(
            "INSERT INTO mov_pix_cobranca (order_nsu, vendedor_id, usuario_id, chave_idempotencia, pedido, valor, status, criado_em,
                                           expira_em, transaction_nsu, slug, capture_method, valor_pago, pago_em, motivo)
             SELECT ?, vendedor_id, usuario_id, ?, pedido, valor, 'ESTORNAR', ?, ?, ?, ?, ?, ?, ?, ?
               FROM mov_pix_cobranca WHERE cobranca_id = ? AND transaction_nsu <> ?
             ON CONFLICT DO NOTHING",
            [
                $chave, $chave, $agora, $agora, $transaction_nsu, $slug, substr($pagamento['capture_method'], 0, 30),
                $pagamento['valor']->paraBanco(), $agora, "Pago de novo (cobrança {$cobranca_id}). Confira na InfinitePay antes de estornar",
                $cobranca_id, $transaction_nsu,
            ]
        );
    }

    /**
     * Emite o bilhete da cobrança paga. Recusa de regra vira estorno; erro técnico sobe e a cobrança
     * continua CONFIRMANDO, para o próximo aviso, a consulta do app ou o `reprocessar` tentar de novo.
     */
    public static function emitir(int $cobranca_id): void
    {
        $cobranca = self::linha(
            "SELECT c.*, EXISTS (SELECT 1 FROM cad_vendedor v WHERE v.vendedor_id = c.vendedor_id
                                    AND v.usuario_id = c.usuario_id AND v.ativo = 'S') AS vendedor_ok
               FROM mov_pix_cobranca c WHERE c.cobranca_id = ? AND c.status = 'CONFIRMANDO'",
            [$cobranca_id]
        );
        if (!$cobranca) return;

        try
        {
            if (!$cobranca['vendedor_ok']) throw new BusinessException('Vendedor inativo ou com outro usuário');
            BilheteRestService::registrarPago($cobranca);
        }
        catch (BusinessException | PDOException $e)
        {
            $motivo = $e->getMessage();
            if ($e instanceof PDOException)
            {
                // SQLSTATE 22xxx (dado que não cabe ou inválido) falharia sempre; os outros são técnicos.
                if (!str_starts_with((string) $e->getCode(), '22')) throw $e;
                error_log("[pix] cobrança {$cobranca_id}: {$motivo}");
                $motivo = 'Dados da aposta não puderam ser gravados';
            }
            // Recusa daqui não é a resposta desta requisição (o conflito de vendedor marca 409).
            if (http_response_code() === 409) http_response_code(200);
            self::executar(
                "UPDATE mov_pix_cobranca SET status = 'ESTORNAR', motivo = ? WHERE cobranca_id = ? AND status = 'CONFIRMANDO'",
                [mb_substr($motivo, 0, 300), $cobranca_id]
            );
        }
    }

    /** Tenta de novo as pagas sem bilhete. Agendável: `php cmd.php "class=CobrancaPix&method=reprocessar&static=1"`. */
    public static function reprocessar($param = null, ?int $usuario_id = null): void
    {
        TTransaction::open('permission');
        try
        {
            $stmt = TTransaction::get()->prepare(
                "SELECT cobranca_id FROM mov_pix_cobranca
                  WHERE status = 'CONFIRMANDO' AND usuario_id = COALESCE(CAST(? AS integer), usuario_id) ORDER BY cobranca_id"
            );
            $stmt->execute([$usuario_id]);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
        foreach ($ids as $id)
        {
            try
            {
                self::emitir((int) $id);
            }
            catch (Throwable $e)
            {
                error_log("[pix] cobrança {$id}: " . $e->getMessage());
            }
        }
    }

    /** Trava a cobrança na transação da venda: só a CONFIRMANDO emite, e uma vez. */
    public static function travarPaga(PDO $conn, int $cobranca_id): void
    {
        $stmt = $conn->prepare("SELECT 1 FROM mov_pix_cobranca WHERE cobranca_id = ? AND status = 'CONFIRMANDO' FOR UPDATE");
        $stmt->execute([$cobranca_id]);
        if ($stmt->fetchColumn() === false) throw new BusinessException('Cobrança Pix não está paga.');
    }

    public static function concluir(PDO $conn, int $cobranca_id, int $jb_id): void
    {
        $conn->prepare("UPDATE mov_pix_cobranca SET status = 'PAGA', jb_id = ? WHERE cobranca_id = ?")->execute([$jb_id, $cobranca_id]);
    }

    /** O vendedor desistiu. O link não pode ser cancelado na InfinitePay: se alguém pagar, vira estorno. */
    public static function cancelar(PDO $conn, int $vendedor_id, string $chave): void
    {
        $conn->prepare(
            "UPDATE mov_pix_cobranca SET status = 'CANCELADA', motivo = 'Cancelada pelo vendedor'
              WHERE vendedor_id = ? AND chave_idempotencia = ? AND status = 'PENDENTE'"
        )->execute([$vendedor_id, $chave]);
        if ((self::porChave($conn, $vendedor_id, $chave)['status'] ?? null) === 'CONFIRMANDO')
        {
            throw new BusinessException('O pagamento já foi recebido. Aguarde a emissão do bilhete.');
        }
    }

    /** Bilhete pago no Pix e cancelado depois: o dinheiro está na InfinitePay, o vendedor não devolve. */
    public static function estornarBilhete(PDO $conn, int $jb_id): void
    {
        $conn->prepare("UPDATE mov_pix_cobranca SET status = 'ESTORNAR', motivo = 'Bilhete cancelado' WHERE jb_id = ? AND status = 'PAGA'")
            ->execute([$jb_id]);
    }

    /** Cobrança que ainda pode virar bilhete agora: impede fechar o dia. */
    public static function emAberto(PDO $conn, int $vendedor_id): bool
    {
        $stmt = $conn->prepare(
            "SELECT 1 FROM mov_pix_cobranca
              WHERE vendedor_id = ? AND (status = 'CONFIRMANDO' OR (status = 'PENDENTE' AND expira_em > ?)) LIMIT 1"
        );
        $stmt->execute([$vendedor_id, date('Y-m-d H:i:s')]);
        return $stmt->fetchColumn() !== false;
    }

    public static function podeEstornar(): bool
    {
        return in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true);
    }

    /** Registra que o estorno foi feito no app da InfinitePay (a API não estorna). */
    public static function marcarEstornada(int $cobranca_id): void
    {
        if (!self::podeEstornar()) throw new BusinessException('Só Master e Administrador marcam o estorno.');
        $mudou = self::executar(
            "UPDATE mov_pix_cobranca SET status = 'ESTORNADA', estornado_em = ?, estornado_usuario_id = ?
              WHERE cobranca_id = ? AND status = 'ESTORNAR'",
            [date('Y-m-d H:i:s'), (int) TSession::getValue('userid'), $cobranca_id]
        );
        if ($mudou === 0) throw new BusinessException('Esta cobrança não está aguardando estorno.');
    }

    private static function linha(string $sql, array $params): ?array
    {
        TTransaction::open('permission');
        try
        {
            $stmt = TTransaction::get()->prepare($sql);
            $stmt->execute($params);
            $linha = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            TTransaction::close();
            return $linha;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function executar(string $sql, array $params): int
    {
        TTransaction::open('permission');
        try
        {
            $stmt = TTransaction::get()->prepare($sql);
            $stmt->execute($params);
            $linhas = $stmt->rowCount();
            TTransaction::close();
            return $linhas;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }
}
