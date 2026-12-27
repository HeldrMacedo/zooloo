<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

class BilheteRestService
{
    /**
     * Jogos sem ramo em `func_trg_mv_sorteio_regular`: a aposta nunca seria premiada.
     * Só `PS1/2` e `PS1/5` são apurados; `PS` sem sufixo e `DDCOMB` ficam bloqueados.
     */
    private const SEM_APURACAO = ['PS', 'DDCOMB'];

    /** Índice único (vendedor_id, chave_idempotencia) de mov_jb. */
    private const INDICE_CHAVE = 'uq_mov_jb_chave_idempotencia';

    /** Primeiro argumento de `pg_advisory_xact_lock(int, int)` da venda por vendedor (70001 é o fechamento, 70002 a coleta, 70004 a cota de cancelamento). */
    private const LOCK_NUMERACAO = 70003;

    /**
     * Registra um novo bilhete JB.
     *
     * Body esperado:
     * {
     *   "data": {
     *     "terminal_id": 1,
     *     "chave_idempotencia": "uuid",  // opcional: gerada pelo app por tentativa de venda
     *     "vendedor_esperado": 7,        // opcional: dono da venda no app; outro vendedor autenticado = 409
     *     "meio_pagamento": "DINHEIRO", // opcional: DINHEIRO (padrão) ou PIX
     *     "nome_cliente": "João",       // opcional
     *     "fone_cliente": "11999999999", // opcional
     *     "jogos": [
     *       {
     *         "sorteio_id": 123,
     *         "modalidade_id": 2,
     *         "palpites": ["1234", "5678"],
     *         "colocacao_inicial": 1,
     *         "colocacao_final": 5,
     *         "valor_palpite": 2.00,
     *         "rateado": true             // opcional (padrão true): valor dividido entre as colocações;
     *                                     // false = "por cada", valor cobrado em cada colocação
     *         // "ratear_sorteios": [123, 124] no lugar de sorteio_id: o valor do item é dividido
     *         // entre os sorteios, com o centavo que sobra nos primeiros.
     *       }
     *     ]
     *   }
     * }
     *
     * Resposta: o `detalhe` do bilhete + `reenvio` (true quando a chave já tinha bilhete gravado e
     * nada novo foi criado). No PIX ainda não há bilhete: `{ aguardando_pagamento: true, cobranca }`.
     */
    public static function registrar($param)
    {
        return MeioPagamento::ler($param['data']['meio_pagamento'] ?? null) === MeioPagamento::PIX
            ? self::cobrarPix($param)
            : self::gravar($param);
    }

    /** Emite o bilhete de uma cobrança Pix paga, com as mesmas regras de uma venda feita agora. */
    public static function registrarPago(array $cobranca): void
    {
        self::gravar([
            '_auth' => ['id' => (int) $cobranca['usuario_id']],
            'data'  => json_decode($cobranca['pedido'], true, 512, JSON_THROW_ON_ERROR),
        ], $cobranca);
    }

    /** Valida a venda e cria a cobrança; o bilhete nasce em `registrarPago`. A mesma chave devolve a mesma cobrança. */
    private static function cobrarPix($param): array
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            $data       = $param['data'] ?? [];
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            self::exigirCampos($data);
            // O que não cabe em mov_jb só falharia na emissão, com o Pix já pago.
            foreach (['nome_cliente' => 60, 'fone_cliente' => 30] as $campo => $maximo)
            {
                $valor = $data[$campo] ?? '';
                if (!is_string($valor) || mb_strlen($valor) > $maximo) throw new BusinessException("{$campo} inválido: use até {$maximo} caracteres.");
            }
            $chave = self::lerChave($data['chave_idempotencia'] ?? null);
            if ($chave === null) throw new BusinessException('Venda no Pix precisa da chave_idempotencia.');
            $esperado = self::lerVendedorEsperado($data['vendedor_esperado'] ?? null);

            TTransaction::open('permission');
            $conn        = TTransaction::get();
            $vendedor_id = (int) self::vendedorConferido($usuario_id, $esperado)->vendedor_id;
            // Mesmas travas da venda: o fechamento do dia vê a cobrança, e a chave repetida não cria outra.
            FechamentoDia::travarVenda($conn, $vendedor_id);
            self::travarVendasDoVendedor($vendedor_id);
            $vendedor = self::vendedorConferido($usuario_id, $esperado ?? $vendedor_id);

            $nova     = false;
            $cobranca = null;
            $jb_id    = self::bilhetePorChave($vendedor_id, $chave);
            if (!$jb_id)
            {
                if (self::chaveDescartada($vendedor_id, $chave))
                {
                    throw new BusinessException('Esta venda foi descartada e não pode mais ser gravada. Monte a aposta de novo.');
                }
                $cobranca = CobrancaPix::porChave($conn, $vendedor_id, $chave);
                if (!$cobranca)
                {
                    MeioPagamento::exigir($conn, MeioPagamento::PIX, $vendedor);
                    $validacao = self::validarPedido($param, $vendedor);
                    if (!$validacao['valido'])
                    {
                        throw new BusinessException($validacao['erro_geral'] ?? $validacao['erros'][0]['mensagem']);
                    }
                    $total  = Dinheiro::de($validacao['total_bilhete']);
                    $minimo = Dinheiro::de(CobrancaPix::VALOR_MINIMO);
                    if ($minimo->maiorQue($total)) throw new BusinessException("O valor mínimo no Pix é {$minimo->formatar()}.");

                    $pedido   = array_intersect_key($data, array_flip(['terminal_id', 'nome_cliente', 'fone_cliente', 'jogos']))
                        + ['chave_idempotencia' => $chave, 'vendedor_esperado' => $vendedor_id];
                    $cobranca = CobrancaPix::inserir($conn, $vendedor_id, (int) $usuario_id, $chave, $pedido, $total);
                    $nova     = true;
                }
            }
            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }

        if ($jb_id) return self::respostaRegistro($param, $jb_id, true, $esperado);
        if ($nova) $cobranca = CobrancaPix::gerarLink($cobranca);
        return ['aguardando_pagamento' => true, 'cobranca' => CobrancaPix::resposta($cobranca)];
    }

    /** Grava o bilhete. `$cobranca` = Pix já pago que o originou; sem ela, venda em dinheiro. */
    private static function gravar($param, ?array $cobranca = null)
    {
        $chave = null;
        $esperado = null;
        try
        {
            $usuario_id  = $param['_auth']['id'] ?? null;
            $data        = $param['data'] ?? [];
            $terminal_id = (int) ($data['terminal_id'] ?? 0);
            $jogos       = $data['jogos'] ?? [];

            if (!$usuario_id)                throw new BusinessException('Usuário não autenticado');
            if (!$terminal_id)               throw new BusinessException('terminal_id é obrigatório');
            if (!is_array($jogos) || empty($jogos)) throw new BusinessException('Nenhum jogo informado');
            $jogos = array_values($jogos);
            $jogos = array_merge(...array_map([self::class, 'expandirRateio'], $jogos, array_keys($jogos)));
            $chave = self::lerChave($data['chave_idempotencia'] ?? null);
            $esperado = self::lerVendedorEsperado($data['vendedor_esperado'] ?? null);

            TTransaction::open('permission');

            $vendedor = self::vendedorConferido($usuario_id, $esperado);

            // Reenvio de uma venda cuja resposta se perdeu: devolve o bilhete gravado sem revalidar
            // dia fechado, hora limite e limites, que podem ter mudado depois da venda.
            $jb_existente = $chave !== null ? self::bilhetePorChave((int) $vendedor->vendedor_id, $chave) : null;
            if ($jb_existente)
            {
                TTransaction::close();
                return self::respostaRegistro($param, $jb_existente, true, $esperado);
            }

            // Lock compartilhado com `fechar`: a venda ou entra antes do fechamento (e no retrato
            // do comprovante) ou enxerga o dia fechado. Ver FechamentoDia.
            FechamentoDia::travarVenda(TTransaction::get(), (int) $vendedor->vendedor_id);

            // Vendas do mesmo vendedor entram uma por vez (número diário sem repetição). A trava vem
            // antes das validações: a espera pode ter durado o commit de outra tentativa com a mesma
            // chave (e do fechamento que veio depois), então a chave é relida antes de recusar como
            // venda nova e as regras (sorteio aberto, limites) valem para o estado já confirmado.
            self::travarVendasDoVendedor((int) $vendedor->vendedor_id);
            self::vendedorConferido($usuario_id, $esperado); // o vínculo pode ter mudado na espera

            $jb_existente = $chave !== null ? self::bilhetePorChave((int) $vendedor->vendedor_id, $chave) : null;
            if ($jb_existente)
            {
                TTransaction::close();
                return self::respostaRegistro($param, $jb_existente, true, $esperado);
            }

            // Requisição atrasada de uma venda que o vendedor já descartou (`resolverPendencia`).
            if ($chave !== null && self::chaveDescartada((int) $vendedor->vendedor_id, $chave))
            {
                throw new BusinessException('Esta venda foi descartada e não pode mais ser gravada. Monte a aposta de novo.');
            }

            if ($cobranca)
            {
                CobrancaPix::travarPaga(TTransaction::get(), (int) $cobranca['cobranca_id']);
            }
            elseif ($chave !== null && CobrancaPix::porChave(TTransaction::get(), (int) $vendedor->vendedor_id, $chave))
            {
                throw new BusinessException('Esta venda já tem um Pix gerado. Cancele-o antes de receber de outra forma.');
            }

            // Últimas esperas da venda nova, antes de qualquer validação e até o commit. Ordem única das
            // travas: fechamento, vendas do vendedor, cartelas, sorteios, vendedor.
            self::travarCartelas($jogos);
            self::travarSorteios($jogos);
            self::travarCadastroDoVendedor((int) $vendedor->vendedor_id);

            // Um único instante local (depois das esperas) para o dia fechado, o número e a gravação.
            $agora = date('Y-m-d H:i:s');
            $dia   = substr($agora, 0, 10);

            // Relê o vendedor depois das esperas: limite de venda ou desativação mudados nesse meio tempo valem.
            $recarregado = self::vendedorConferido($usuario_id, $esperado);
            if ((int) $recarregado->vendedor_id !== (int) $vendedor->vendedor_id)
            {
                // As travas acima são deste vendedor; outro vendedor do usuário não as tem.
                throw new BusinessException('Vendedor do usuário mudou durante a venda. Tente de novo.');
            }
            $vendedor = $recarregado;

            // Só venda nova: o reenvio acima já devolveu o bilhete gravado, mesmo que a versão mínima
            // tenha subido depois. APK abaixo da mínima do painel não vende (o app só antecipa para a UX).
            // No Pix pago, versão e bloqueio do meio já foram conferidos na cobrança.
            if (!$cobranca)
            {
                AppVersao::exigirMinima(TTransaction::get(), $param['_app_versao'] ?? null);
                MeioPagamento::exigir(TTransaction::get(), MeioPagamento::DINHEIRO, $vendedor);
            }

            if (FechamentoDia::diaFechado(TTransaction::get(), (int) $vendedor->vendedor_id, $dia))
            {
                throw new BusinessException('Dia fechado. Novas vendas só a partir do próximo dia.');
            }

            self::validarTerminal($terminal_id, $vendedor->vendedor_id);

            // Valida e agrupa jogos por sorteio. Item instantâneo fica numa lista própria: cada um
            // ganha o seu sorteio na gravação, então não agrupa pela chave 0.
            $sorteiosMap   = [];
            $instantaneos  = [];
            $totalBilhete  = Dinheiro::zero();
            $totalBicho    = Dinheiro::zero();
            $sorteiosBicho = [];

            foreach ($jogos as $jogo)
            {
                $preparado = self::prepararJogo(is_array($jogo) ? $jogo : [], $vendedor);
                $totalBilhete = $totalBilhete->somar(Dinheiro::de($preparado['total_jogo']));
                if ($preparado['instantaneo'])
                {
                    $instantaneos[] = $preparado;
                }
                else
                {
                    $sorteiosMap[$preparado['sorteio_id']][] = $preparado;
                }
                if ($preparado['filtro_banca'] === 1)
                {
                    $totalBicho = $totalBicho->somar(Dinheiro::de($preparado['total_jogo']));
                    $sorteiosBicho[] = $preparado['sorteio_id'];
                }
            }

            self::exigirCarrinhoSeparado(!empty($instantaneos), !empty($sorteiosMap));
            if ($instantaneos && $chave === null)
            {
                // Sem a chave, o reenvio de uma venda cuja resposta se perdeu sortearia de novo.
                throw new BusinessException('Bilhete instantâneo precisa da chave_idempotencia.');
            }
            self::validarLimiteVenda($vendedor, $totalBilhete);
            if ($cobranca && $totalBilhete->comparar(Dinheiro::de($cobranca['valor'])) !== 0)
            {
                throw new BusinessException('O valor da aposta mudou depois da cobrança.');
            }

            if ($instantaneos)
            {
                // Provisório: regravado com os sorteios criados pela trigger depois dos itens.
                $sorteios_ids  = '0';
                $sorteios_qtde = count($instantaneos);
                $sorteiosMap   = [0 => $instantaneos];
            }
            else
            {
                $sorteios_ids  = implode(',', array_keys($sorteiosMap));
                $sorteios_qtde = count($sorteiosMap);
            }
            // Sob a trava de numeração (acima): só uma venda do vendedor por vez calcula e grava o número.
            $bilhete_numero    = self::proximoBilheteNumero((int) $vendedor->vendedor_id, $dia);
            $string_autorizacao = self::gerarAutorizacao();

            // Insere cabeçalho do bilhete
            $jb                     = new MovJb;
            $jb->area_id            = $vendedor->area_id;
            $jb->coletor_id         = $vendedor->coletor_id;
            $jb->terminal_id        = $terminal_id;
            $jb->sorteios_ids       = $sorteios_ids;
            $jb->sorteios_quantidade = $sorteios_qtde;
            $jb->vendedor_id        = $vendedor->vendedor_id;
            $jb->bilhete_numero     = $bilhete_numero;
            $jb->data_hora          = $agora;
            $jb->nome_cliente       = $data['nome_cliente'] ?? null;
            $jb->fone_cliente       = $data['fone_cliente'] ?? null;
            $jb->total_bilhete      = $totalBilhete->paraBanco();
            $jb->comissao_valor     = 0;
            $jb->comissao_pago      = 'N';
            $jb->string_autorizacao = $string_autorizacao;
            $jb->cancelado          = 'N';
            $jb->reimpressao        = 0;
            $jb->chave_idempotencia = $chave;
            $jb->meio_pagamento     = $cobranca ? MeioPagamento::PIX : MeioPagamento::DINHEIRO;
            $jb->store();

            $jb_id = (int) $jb->jb_id;

            // Insere mov_jb_sorteio e mov_jb_sort_palpite por sorteio × modalidade
            foreach ($sorteiosMap as $sorteio_id => $modalidades)
            {
                foreach ($modalidades as $mod)
                {
                    $palpites_str = implode(',', $mod['palpites']);

                    $jbSorteio                    = new MovJbSorteio;
                    $jbSorteio->jb_id             = $jb_id;
                    $jbSorteio->sorteio_id        = $sorteio_id;
                    $jbSorteio->modalidade_id     = $mod['modalidade_id'];
                    $jbSorteio->palpites          = $palpites_str;
                    $jbSorteio->palpites_quantidade = $mod['palpites_qtde'];
                    $jbSorteio->colocao_inicial   = $mod['colocao_inicial'];
                    $jbSorteio->colocao_final      = $mod['colocao_final'];
                    // valor de uma aposta numa colocação: base das triggers de previsão e de pagamento
                    $jbSorteio->valor_palpites     = $mod['valor_palpites'];
                    $jbSorteio->total_sorteio      = $mod['total_jogo'];
                    $jbSorteio->comissao_sorteio   = 0; // trigger calcula
                    $jbSorteio->sorteado           = 'N';
                    $jbSorteio->sorteado_colocacao = '0';
                    $jbSorteio->sorteado_valor     = 0;
                    $jbSorteio->sorteado_pago      = 'N';
                    $jbSorteio->previsao_premio    = 0;
                    $jbSorteio->sorteado_valor_pago = 0;
                    // A aposta como foi digitada, só para `repetir`: nenhum cálculo oficial lê estes campos.
                    $jbSorteio->rateado            = $mod['rateado'] ? 't' : 'f';
                    $jbSorteio->valor_digitado     = $mod['valor_digitado'];
                    $jbSorteio->rateio_grupo       = $mod['rateio_grupo'];
                    $jbSorteio->rateio_extracoes   = $mod['rateio_extracoes'];
                    $jbSorteio->store();

                    // A trigger trg_mv_jb_sorteio (func_trg_mv_jb_sorteio_atualiza_palpites)
                    // gera automaticamente os registros na tabela mov_jb_sort_palpite ao armazenar $jbSorteio.

                }
            }

            MilharBrinde::conceder(TTransaction::get(), $jb_id, $totalBicho, $sorteiosBicho);

            if ($instantaneos)
            {
                // A trigger do instantâneo grava em mov_jb.sorteios_ids só o sorteio da última linha.
                TTransaction::get()->prepare(
                    "UPDATE mov_jb SET sorteios_ids = s.ids, sorteios_quantidade = s.qtd
                       FROM (SELECT string_agg(sorteio_id::text, ',' ORDER BY sorteio_id) AS ids, COUNT(*) AS qtd
                               FROM mov_jb_sorteio WHERE jb_id = :jb) s
                      WHERE mov_jb.jb_id = :jb2"
                )->execute([':jb' => $jb_id, ':jb2' => $jb_id]);
            }

            if ($cobranca) CobrancaPix::concluir(TTransaction::get(), (int) $cobranca['cobranca_id'], $jb_id);

            TTransaction::close();

            return self::respostaRegistro($param, $jb_id, false, $esperado);
        }
        catch (Exception $e)
        {
            TTransaction::rollback();

            // Teto de tentativas de func_sorteio_milhar_instanaea: a aposta sempre premiaria
            // acima da trava da banca.
            if ($e instanceof PDOException && strpos($e->getMessage(), 'dentro do limite da banca') !== false)
            {
                throw new BusinessException(
                    'Não foi possível fazer o sorteio desta aposta dentro do limite da banca. Diminua o valor ou a quantidade de palpites.'
                );
            }

            // Duas tentativas com a mesma chave ao mesmo tempo: a que perdeu no índice único
            // devolve o bilhete da que gravou.
            if ($chave !== null && strpos($e->getMessage(), self::INDICE_CHAVE) !== false)
            {
                try
                {
                    TTransaction::open('permission');
                    $vendedor = self::vendedorConferido($param['_auth']['id'], $esperado);
                    $jb_existente = self::bilhetePorChave((int) $vendedor->vendedor_id, $chave);
                    TTransaction::close();
                }
                catch (Exception $falha)
                {
                    TTransaction::rollback();
                    throw $falha;
                }
                if ($jb_existente)
                {
                    return self::respostaRegistro($param, $jb_existente, true, $esperado);
                }
            }
            throw $e;
        }
    }

    /**
     * Pré-validação do carrinho: roda as validações do `registrar` sem gravar nada e devolve
     * o erro de cada jogo, para o app mostrar por item antes de confirmar a venda.
     *
     * Body: o mesmo do `registrar` (`chave_idempotencia` é ignorada).
     * Resposta:
     * {
     *   "valido": false,
     *   "total_bilhete": 10.00,        // soma dos jogos válidos
     *   "erro_geral": "Dia fechado...", // terminal, dia fechado, limite de venda; ou null
     *   "erros": [{ "indice": 1, "sorteio_id": 9, "modalidade_id": 2, "mensagem": "..." }]
     * }
     * `indice` é a posição do jogo em `jogos` (base 0). Passar aqui não garante o `registrar`:
     * hora limite e limites podem mudar entre as duas chamadas.
     */
    public static function validar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            self::exigirCampos((array) ($param['data'] ?? []));

            TTransaction::open('permission');
            $resposta = self::validarPedido($param, self::getVendedor($usuario_id));
            TTransaction::close();
            return $resposta;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function exigirCampos(array $data): void
    {
        $jogos = $data['jogos'] ?? [];
        if (!(int) ($data['terminal_id'] ?? 0)) throw new BusinessException('terminal_id é obrigatório');
        if (!is_array($jogos) || empty($jogos)) throw new BusinessException('Nenhum jogo informado');
    }

    /** Corpo do `validar`, na transação aberta por quem chama e com os campos já exigidos. */
    private static function validarPedido($param, $vendedor): array
    {
        $data        = $param['data'] ?? [];
        $terminal_id = (int) ($data['terminal_id'] ?? 0);
        $jogos       = $data['jogos'];
        $meio        = isset($data['meio_pagamento']) ? MeioPagamento::ler($data['meio_pagamento']) : null;

        AppVersao::exigirMinima(TTransaction::get(), $param['_app_versao'] ?? null);

        $erro_geral = null;
        if (FechamentoDia::diaFechado(TTransaction::get(), (int) $vendedor->vendedor_id))
        {
            $erro_geral = 'Dia fechado. Novas vendas só a partir do próximo dia.';
        }
        else
        {
            try
            {
                self::validarTerminal($terminal_id, $vendedor->vendedor_id);
                // O app valida o carrinho antes de o vendedor escolher o meio: sem o campo, basta haver um liberado.
                if ($meio !== null)
                {
                    MeioPagamento::exigir(TTransaction::get(), $meio, $vendedor);
                }
                elseif (!MeioPagamento::disponiveis(TTransaction::get(), $vendedor))
                {
                    throw new BusinessException('Nenhum meio de pagamento está liberado para este vendedor.');
                }
            }
            catch (Exception $e)
            {
                $erro_geral = self::mensagemValidacao($e);
            }
        }

        $erros = [];
        $total = Dinheiro::zero();
        $tipos = ['instantaneo' => false, 'outro' => false];
        foreach (array_values($jogos) as $indice => $jogo)
        {
            $jogo = is_array($jogo) ? $jogo : [];
            try
            {
                $partes = self::expandirRateio($jogo);
            }
            catch (BusinessException $e)
            {
                $erros[] = self::erroDoJogo($indice, $jogo, $e);
                continue;
            }
            foreach ($partes as $parte)
            {
                try
                {
                    $preparado = self::prepararJogo($parte, $vendedor);
                    $total = $total->somar(Dinheiro::de($preparado['total_jogo']));
                    $tipos[$preparado['instantaneo'] ? 'instantaneo' : 'outro'] = true;
                }
                catch (Exception $e)
                {
                    $erros[] = self::erroDoJogo($indice, $parte, $e);
                }
            }
        }

        if ($erro_geral === null)
        {
            try
            {
                self::exigirCarrinhoSeparado($tipos['instantaneo'], $tipos['outro']);
                self::validarLimiteVenda($vendedor, $total);
            }
            catch (Exception $e)
            {
                $erro_geral = self::mensagemValidacao($e);
            }
        }

        return [
            'valido'        => $erro_geral === null && empty($erros),
            'total_bilhete' => $total->paraFloat(),
            'erro_geral'    => $erro_geral,
            'erros'         => $erros,
        ];
    }

    private static function erroDoJogo(int $indice, array $jogo, Exception $e): array
    {
        return [
            'indice'        => $indice,
            'sorteio_id'    => (int) ($jogo['sorteio_id'] ?? 0),
            'modalidade_id' => (int) ($jogo['modalidade_id'] ?? 0),
            'mensagem'      => self::mensagemValidacao($e),
        ];
    }

    /** Mensagem de uma validação para o app; só recusa de negócio aparece, erro técnico fica genérico. */
    private static function mensagemValidacao(Exception $e): string
    {
        return $e instanceof BusinessException ? $e->getMessage() : 'Não foi possível validar esta aposta.';
    }

    /**
     * Bilhete do vendedor autenticado gravado com a chave de idempotência, ou `null`.
     * O app consulta antes de descartar uma venda que ficou sem resposta.
     *
     * Body: `{ chave_idempotencia, vendedor_esperado? }`. Resposta: o mesmo formato de `detalhe`, ou `null`.
     */
    public static function porChave($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            $chave = self::lerChave($param['chave_idempotencia'] ?? null);
            if ($chave === null) throw new BusinessException('chave_idempotencia é obrigatória');
            $esperado = self::lerVendedorEsperado($param['vendedor_esperado'] ?? null);

            TTransaction::open('permission');
            $vendedor = self::vendedorConferido($usuario_id, $esperado);
            $jb_id    = self::bilhetePorChave((int) $vendedor->vendedor_id, $chave);
            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }

        return $jb_id ? self::detalheDaVenda($param['_auth'], $jb_id, $esperado) : null;
    }

    /**
     * Decide o destino de uma venda sem resposta, antes de o app devolver os itens ao carrinho:
     * `confirmada` (com o bilhete) se a chave foi gravada; senão marca a chave como `descartada` e
     * o `registrar` passa a recusá-la. Usa a mesma trava da venda: só um dos dois vence.
     *
     * Body: `{ chave_idempotencia, vendedor_esperado? }`. Resposta: `{ estado: "confirmada", bilhete }` (formato de
     * `detalhe`) ou `{ estado: "descartada" }`.
     */
    public static function resolverPendencia($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            $chave = self::lerChave($param['chave_idempotencia'] ?? null);
            if ($chave === null) throw new BusinessException('chave_idempotencia é obrigatória');
            $esperado = self::lerVendedorEsperado($param['vendedor_esperado'] ?? null);

            TTransaction::open('permission');
            $vendedor_id = (int) self::vendedorConferido($usuario_id, $esperado)->vendedor_id;
            self::travarVendasDoVendedor($vendedor_id);
            self::travarCadastroDoVendedor($vendedor_id); // o vínculo não muda entre a conferência e o descarte
            if ((int) self::vendedorConferido($usuario_id, $esperado)->vendedor_id !== $vendedor_id)
            {
                throw new BusinessException('Vendedor do usuário mudou durante a consulta. Tente de novo.');
            }
            $jb_id = self::bilhetePorChave($vendedor_id, $chave);
            if (!$jb_id)
            {
                CobrancaPix::cancelar(TTransaction::get(), $vendedor_id, $chave);
                TTransaction::get()->prepare(
                    'INSERT INTO mov_jb_descarte (vendedor_id, chave_idempotencia) VALUES (:vid, :chave)
                     ON CONFLICT DO NOTHING'
                )->execute([':vid' => $vendedor_id, ':chave' => $chave]);
            }
            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }

        return $jb_id
            ? ['estado' => 'confirmada', 'bilhete' => self::detalheDaVenda($param['_auth'], $jb_id, $esperado)]
            : ['estado' => 'descartada'];
    }

    /**
     * Bilhete do vendedor autenticado pelo código de autorização impresso no pule (`Aut:` e QR
     * Code). O app lê o QR ou o vendedor digita o código.
     *
     * Body: `{ autorizacao }`. Resposta: o mesmo formato de `detalhe`.
     */
    public static function porAutorizacao($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            // Digitado: aceita minúsculas e espaços nas pontas.
            $codigo = strtoupper(trim((string) ($param['autorizacao'] ?? '')));
            if ($codigo === '') throw new BusinessException('Informe o código do bilhete');
            if (!preg_match('/^[A-Z0-9]{6,60}$/', $codigo))
            {
                throw new BusinessException('Código do bilhete inválido');
            }

            TTransaction::open('permission');
            $vendedor = self::getVendedor($usuario_id);
            // O código não é único no banco; num conflito improvável, vale o mais recente.
            $stmt = TTransaction::get()->prepare(
                'SELECT jb_id FROM mov_jb
                 WHERE vendedor_id = :vid AND string_autorizacao = :codigo
                 ORDER BY data_hora DESC LIMIT 1'
            );
            $stmt->execute([':vid' => $vendedor->vendedor_id, ':codigo' => $codigo]);
            $jb_id = $stmt->fetchColumn();
            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }

        if ($jb_id === false) throw new BusinessException('Bilhete não encontrado');

        return self::detalhe(['_auth' => $param['_auth'], 'bilhete_id' => (int) $jb_id]);
    }

    /**
     * Cancela um bilhete, respeitando as permissões do vendedor e o estado do bilhete
     * (PosVenda::motivoNaoCancela). Body: `{ bilhete_id, data: { motivo } }`, motivo de 3 a 200
     * caracteres.
     */
    public static function cancelar($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            $jb_id      = (int) ($param['bilhete_id'] ?? 0);

            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            if (!$jb_id)      throw new BusinessException('bilhete_id é obrigatório');
            $motivo = PosVenda::motivoCancelamento($param['data']['motivo'] ?? null);

            TTransaction::open('permission');
            $conn = TTransaction::get();

            $vendedor = self::getVendedor($usuario_id);

            if ($vendedor->pode_cancelar !== 'S')
            {
                throw new BusinessException('Vendedor não tem permissão para cancelar bilhetes');
            }

            // Ordem das travas igual à do PagamentoPremio::pagar (linha do bilhete, depois a do
            // fechamento): o pagamento grava os itens com a linha travada, então os itens lidos
            // depois daqui já mostram o prêmio pago.
            $jb = self::travarBilhete($jb_id);

            if (!$jb || $jb['vendedor_id'] != $vendedor->vendedor_id)
            {
                throw new BusinessException('Bilhete não pertence a este vendedor');
            }

            // Mesma trava da venda: um fechamento do dia em andamento espera o cancelamento, e vice-versa.
            FechamentoDia::travarVenda($conn, (int) $vendedor->vendedor_id);

            $erro = PosVenda::motivoNaoCancela(
                $jb,
                self::itensPosVenda($jb_id),
                FechamentoDia::diaFechado($conn, (int) $vendedor->vendedor_id, date('Y-m-d', strtotime($jb['data_hora'])))
            );
            if ($erro !== null) throw new BusinessException($erro);

            // Contar e gravar sob a mesma trava: dois cancelamentos de bilhetes distintos não leem a
            // mesma vaga. Dura até o commit/rollback (falha não consome a vaga). Vem antes de qualquer
            // regra de tempo: o instante só vale depois da espera.
            $com_cota = (int) $vendedor->pode_cancelar_qtde > 0;
            if ($com_cota) FechamentoDia::travarCotaCancelamento($conn, (int) $vendedor->vendedor_id);
            $agora = time();

            if (PosVenda::tempoEsgotado($vendedor->pode_cancelar_tempo, $jb['data_hora'], $agora))
            {
                throw new BusinessException('Tempo limite para cancelamento esgotado');
            }

            // Valida quantidade de cancelamentos do dia
            if ($com_cota)
            {
                $stmt = $conn->prepare(
                    "SELECT COUNT(*) FROM mov_jb
                     WHERE vendedor_id = :vid AND cancelado = 'S'
                       -- instantâneo só o painel cancela: não gasta a cota do vendedor
                       AND NOT EXISTS (SELECT 1 FROM mov_jb_sorteio js
                             JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                             JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                            WHERE js.jb_id = mov_jb.jb_id AND e.extracao_instantanea = 'S')
                       AND data_cancelamento >= :hoje AND data_cancelamento < :amanha"
                );
                // Dia local (America/Sao_Paulo), como data_cancelamento é gravada; o banco roda em UTC.
                $stmt->execute([
                    ':vid'    => $vendedor->vendedor_id,
                    ':hoje'   => date('Y-m-d', $agora),
                    ':amanha' => date('Y-m-d', strtotime('+1 day', $agora)),
                ]);
                $qtde_cancelados = (int) $stmt->fetchColumn();

                if ($qtde_cancelados >= (int) $vendedor->pode_cancelar_qtde)
                {
                    throw new BusinessException('Limite diário de cancelamentos atingido');
                }
            }

            $data_cancelamento = date('Y-m-d H:i:s', $agora);
            $conn->prepare(
                "UPDATE mov_jb SET cancelado = 'S', cancelado_motivo = :motivo, data_cancelamento = :data WHERE jb_id = :id"
            )->execute([':motivo' => $motivo, ':data' => $data_cancelamento, ':id' => $jb_id]);
            CobrancaPix::estornarBilhete($conn, $jb_id);

            TTransaction::close();

            return [
                'jb_id'    => $jb_id,
                'cancelado' => true,
                'data_cancelamento' => $data_cancelamento,
            ];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Retorna os dados completos de um bilhete para reimpressão.
     */
    public static function detalhe($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            $jb_id      = (int) ($param['bilhete_id'] ?? 0);

            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            if (!$jb_id)      throw new BusinessException('bilhete_id é obrigatório');

            TTransaction::open('permission');

            $vendedor = self::getVendedor($usuario_id);
            $jb       = MovJb::find($jb_id);

            if (!$jb || $jb->vendedor_id != $vendedor->vendedor_id)
            {
                throw new BusinessException('Bilhete não pertence a este vendedor');
            }

            // Reimpressão: valida e registra
            if ((int) ($param['reimprimir'] ?? 0) === 1)
            {
                self::processarReimpressao($jb, $vendedor);
            }

            $conn = TTransaction::get();

            // Busca sorteios do bilhete
            $stmtSorteios = $conn->prepare(
                "SELECT js.jb_sorteio_id, js.sorteio_id, js.modalidade_id,
                        js.palpites, js.colocao_inicial, js.colocao_final,
                        js.valor_palpites, js.total_sorteio,
                        js.sorteado, js.sorteado_valor, js.sorteado_pago, js.previsao_premio,
                        m.apresentacao AS modalidade_apresentacao,
                        TRIM(j.abreviacao) AS modalidade_sigla,
                        js.sorteado_colocacao,
                        ms.data_sorteio, ms.sorteio_numero, ms.numeros_sorteados,
                        e.extracao_instantanea, e.filtro_banca,
                        COALESCE(e.descricao_mobile, e.descricao) AS extracao_descricao
                 FROM mov_jb_sorteio js
                 JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id
                 JOIN int_jogo j ON j.jogo_id = m.jogo_id
                 JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
                 JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
                 WHERE js.jb_id = :jb_id
                 ORDER BY js.sorteio_id, js.modalidade_id"
            );
            $stmtSorteios->execute([':jb_id' => $jb_id]);
            $sorteios = $stmtSorteios->fetchAll(\PDO::FETCH_ASSOC);

            $area = Area::find($vendedor->area_id);
            // A extração instantânea também é filtro_banca 1; ela e a cartela não têm brinde.
            $bicho  = array_filter($sorteios, fn ($s) => (int) $s['filtro_banca'] === 1 && trim((string) $s['extracao_instantanea']) !== 'S');
            $brinde = array_values(array_filter($sorteios, fn ($s) => MilharBrinde::ehBrinde((string) $s['modalidade_sigla'], $s['total_sorteio'])));
            $pule = PuleParametros::montar(
                $conn,
                (bool) $bicho,
                $brinde ? Dinheiro::de($brinde[0]['previsao_premio']) : null
            );

            TTransaction::close();

            return [
                'jb_id'              => (int) $jb->jb_id,
                'bilhete_numero'     => (int) $jb->bilhete_numero,
                'string_autorizacao' => $jb->string_autorizacao,
                'data_hora'          => $jb->data_hora,
                'nome_cliente'       => $jb->nome_cliente,
                'fone_cliente'       => $jb->fone_cliente,
                'total_bilhete'      => Dinheiro::de($jb->total_bilhete)->paraFloat(),
                'cancelado'          => $jb->cancelado,
                'meio_pagamento'     => $jb->meio_pagamento,
                'reimpressao'        => (int) $jb->reimpressao,
                'vendedor_nome'      => $vendedor->nome,
                'area_descricao'     => $area ? $area->descricao : '',
                'sorteios'           => array_map(function($s) {
                    return [
                        'jb_sorteio_id'          => (int) $s['jb_sorteio_id'],
                        'sorteio_id'             => (int) $s['sorteio_id'],
                        'sorteio_numero'         => (int) $s['sorteio_numero'],
                        'data_sorteio'           => $s['data_sorteio'],
                        'extracao_descricao'     => $s['extracao_descricao'],
                        'modalidade_id'          => (int) $s['modalidade_id'],
                        'modalidade_apresentacao'=> $s['modalidade_apresentacao'],
                        'modalidade_sigla'       => trim((string) ($s['modalidade_sigla'] ?? '')),
                        'palpites'               => explode(',', $s['palpites']),
                        'colocao_inicial'        => (int) $s['colocao_inicial'],
                        'colocao_final'          => (int) $s['colocao_final'],
                        'valor_palpites'         => Dinheiro::de($s['valor_palpites'])->paraFloat(),
                        'total_sorteio'          => Dinheiro::de($s['total_sorteio'])->paraFloat(),
                        'sorteado'               => $s['sorteado'],
                        'sorteado_valor'         => Dinheiro::de($s['sorteado_valor'])->paraFloat(),
                        'sorteado_pago'          => $s['sorteado_pago'],
                        'previsao_premio'        => Dinheiro::de($s['previsao_premio'])->paraFloat(),
                        'instantanea'            => trim((string) $s['extracao_instantanea']) === 'S',
                        // Mesmo formato dos resultados; vazio enquanto o sorteio não sai.
                        'numeros_sorteados'      => ResultadoSorteio::numeros($s['numeros_sorteados'], (int) $s['filtro_banca']),
                        'sorteado_colocacao'     => trim((string) ($s['sorteado_colocacao'] ?? '')),
                    ];
                }, $sorteios),
                'premio_total'       => array_reduce(
                    $sorteios,
                    fn (Dinheiro $soma, $s) => $soma->somar(Dinheiro::de($s['sorteado_valor'])),
                    Dinheiro::zero()
                )->paraFloat(),
                'pule'               => $pule,
            ];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Itens de um bilhete do vendedor prontos para voltar ao carrinho do app ("Repetir").
     *
     * `formato` 2: a aposta como foi digitada (`repetirDigitado`). Sem ele, a conversão que todo APK
     * entende (`repetirConvertido`): o app antigo estima errado o total de um item "por cada".
     * Bilhete sem os dados originais é sempre convertido.
     *
     * A cópia do mesmo item em outra extração não conta: cada item volta tantas vezes quantas aparece
     * na extração em que mais aparece (os instantâneos, um sorteio cada, voltam todos). Modalidade
     * inativa fica de fora e conta em `ignorados`. `avisos` lista o que o app deve mostrar antes de
     * vender de novo.
     *
     * Body: `{ bilhete_id, formato? }`. Resposta: `{ jb_id, itens: [...], ignorados, avisos: [...] }`
     * e, no formato 2, `ratear_extracoes` e `avisos_sem_divisao`.
     */
    public static function repetir($param)
    {
        try
        {
            $usuario_id = $param['_auth']['id'] ?? null;
            $jb_id      = (int) ($param['bilhete_id'] ?? 0);
            $formato    = filter_var($param['formato'] ?? 1, FILTER_VALIDATE_INT);

            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');
            if (!$jb_id)      throw new BusinessException('bilhete_id é obrigatório');
            if (!in_array($formato, [1, 2], true)) throw new BusinessException('formato inválido');

            TTransaction::open('permission');

            $vendedor = self::getVendedor($usuario_id);
            $jb       = MovJb::find($jb_id);

            if (!$jb || $jb->vendedor_id != $vendedor->vendedor_id)
            {
                throw new BusinessException('Bilhete não pertence a este vendedor');
            }

            $stmt = TTransaction::get()->prepare(
                "SELECT js.jb_sorteio_id, js.sorteio_id, js.modalidade_id, js.palpites, js.palpites_quantidade,
                        js.colocao_inicial, js.colocao_final, js.total_sorteio,
                        js.rateado, js.valor_digitado, js.rateio_grupo, js.rateio_extracoes,
                        js.valor_palpites, j.filtro_banca, j.ativo AS jogo_ativo, m.ativo AS modalidade_ativa,
                        trim(j.abreviacao) AS sigla, COALESCE(j.qtd_colocacao_premio, 1) AS qtd_colocacao_premio
                 FROM mov_jb_sorteio js
                 JOIN cad_modalidade m ON m.modalidade_id = js.modalidade_id
                 JOIN int_jogo j ON j.jogo_id = m.jogo_id
                 WHERE js.jb_id = :jb_id
                 ORDER BY js.jb_sorteio_id"
            );
            $stmt->execute([':jb_id' => $jb_id]);
            $linhas = array_values(array_filter(
                $stmt->fetchAll(\PDO::FETCH_ASSOC),
                fn ($l) => !MilharBrinde::ehBrinde($l['sigla'], $l['total_sorteio'])
            ));

            $semOriginal = in_array(null, array_column($linhas, 'valor_digitado'), true);
            $r = $formato === 2 && !$semOriginal
                ? self::repetirDigitado($linhas, (int) $vendedor->area_id)
                : self::repetirConvertido($linhas, (int) $vendedor->area_id);

            TTransaction::close();

            if ($formato === 2 && $semOriginal)
            {
                $r['ratear_extracoes'] = false;
                $r['avisos_sem_divisao'] = [];
                $r['itens'] = array_map(fn ($i) => $i + ['valor_por_extracao' => null], $r['itens']);
                array_unshift($r['avisos'], 'Bilhete antigo: não dá para saber se era Por Cada. Confira o valor e o total.');
            }
            return ['jb_id' => $jb_id] + $r;
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    /**
     * Itens sem o valor digitado nem a opção rateado/por cada: voltam como `rateado` com
     * `valor_palpite` = total_sorteio / palpites_quantidade (10 casas), que cobra o mesmo valor e grava
     * o mesmo valor_palpites.
     */
    private static function repetirConvertido(array $linhas, int $area_id): array
    {
        $copias     = []; // item => extração => quantas vezes
        $totais     = []; // item => centavos cobrados por extração
        $itensPorId = [];
        $ignorados  = [];
        $avisos     = [];
        foreach ($linhas as $l)
        {
            $valor = Dinheiro::de($l['total_sorteio'])->fracaoPorParte(max(1, (int) $l['palpites_quantidade']));
            $item  = self::itemRepetido($l, $valor, true);
            $id    = json_encode($item);
            $extracao = self::extracaoRepetida($l);
            $itensPorId[$id] = $item;
            $totais[$id] = Dinheiro::de($l['total_sorteio'])->centavos();
            $copias[$id][$extracao] = ($copias[$id][$extracao] ?? 0) + 1;
            if (!self::linhaAtiva($l))
            {
                $ignorados[$id] = true;
                continue;
            }
            // Registro antigo pode ter outra regra de divisão: confere o que a nova venda gravaria.
            $novo = self::valoresRepetidos($l, $item);
            array_push($avisos, ...self::avisoValorMudou($l, $novo));
        }

        if (self::juntarRateio($itensPorId, $copias, $totais))
        {
            $avisos[] = 'O valor foi dividido entre as extrações e o centavo que sobrou não se repete. Confira o total.';
        }
        return self::montarRepeticao($itensPorId, $copias, $ignorados, $avisos, $linhas, $area_id);
    }

    /**
     * Itens como o vendedor digitou. As partes de um jogo dividido entre extrações viram um item só.
     *
     * `ratear_extracoes` = todos os itens foram divididos entre as mesmas extrações: `valor_palpite` é o
     * valor a dividir de novo, e `valor_por_extracao` serve ao carrinho em que a divisão não cabe (com
     * `rateado` true). Bilhete misto já volta com o valor de uma extração, porque a divisão vale para o
     * carrinho inteiro.
     */
    private static function repetirDigitado(array $linhas, int $area_id): array
    {
        $jogos = [];
        foreach ($linhas as $l)
        {
            $jogos[$l['rateio_grupo'] !== null ? "rateio{$l['rateio_grupo']}" : "item{$l['jb_sorteio_id']}"][] = $l;
        }
        // A maior parte primeiro: é a da posição 0 do rateio, qualquer que seja a ordem da gravação.
        foreach ($jogos as &$partes)
        {
            usort($partes, fn ($a, $b) => Dinheiro::de($b['total_sorteio'])->centavos() <=> Dinheiro::de($a['total_sorteio'])->centavos());
        }
        unset($partes);

        $divisoes = [];
        foreach ($jogos as $partes)
        {
            $sorteios = array_column($partes, 'sorteio_id');
            sort($sorteios);
            $divisoes[$partes[0]['rateio_grupo'] === null ? '' : implode(',', $sorteios)] = true;
        }
        $ratear = count($divisoes) === 1 && !isset($divisoes['']);

        $copias     = [];
        $itensPorId = [];
        $ignorados  = [];
        $avisos     = [];
        foreach ($jogos as $partes)
        {
            $l        = $partes[0];
            $dividido = $l['rateio_grupo'] !== null;
            $item     = self::itemRepetido($l, Dinheiro::unitarioParaFloat($l['valor_digitado']), $l['rateado'] === true) + ['valor_por_extracao' => null];
            $novo     = self::valoresRepetidos($l, $item);
            if ($dividido)
            {
                $novo = ApostaValorCalculator::parteDaExtracao($novo, 0, (int) $l['rateio_extracoes']);
                $porExtracao = Dinheiro::de(end($partes)['total_sorteio'])->fracaoPorParte(max(1, (int) $l['palpites_quantidade']));
                $item = $ratear
                    ? ['valor_por_extracao' => $porExtracao] + $item
                    : ['valor_palpite' => $porExtracao, 'rateado' => true] + $item;
            }
            // Grupos do rateio são jogos independentes; sem grupo, item igual em outra extração é cópia.
            $id = json_encode($item) . $l['rateio_grupo'];
            $itensPorId[$id] = $item;
            foreach ($partes as $p)
            {
                $extracao = self::extracaoRepetida($p);
                $copias[$id][$extracao] = ($copias[$id][$extracao] ?? 0) + 1;
            }
            if (!self::linhaAtiva($l))
            {
                $ignorados[$id] = true;
                continue;
            }
            array_push($avisos, ...self::avisoValorMudou($l, $novo));
            if ($dividido && !$ratear)
            {
                $avisos[] = 'Parte das apostas foi dividida entre extrações: cada uma voltou com o valor de uma extração. Confira o total.';
            }
        }

        $r = self::montarRepeticao(
            $itensPorId, $copias, $ignorados, $avisos, $linhas, $area_id, $ratear ? count(explode(',', (string) array_key_first($divisoes))) : 1
        );
        // Limite de hoje para o carrinho em que a divisão não cabe e o item entra por `valor_por_extracao`.
        $semDivisao = [];
        foreach ($ratear ? $r['itens'] : [] as $item)
        {
            $semDivisao[] = self::avisoLimite($item, $area_id, $item['valor_por_extracao'], 1);
        }
        return $r + [
            'ratear_extracoes'   => $ratear && $r['itens'],
            'avisos_sem_divisao' => array_values(array_unique(array_filter($semDivisao))),
        ];
    }

    private static function itemRepetido(array $l, float $valor, bool $rateado): array
    {
        return [
            'modalidade_id'     => (int) $l['modalidade_id'],
            'filtro_banca'      => (int) $l['filtro_banca'],
            'palpites'          => explode(',', $l['palpites']),
            'colocacao_inicial' => (int) $l['colocao_inicial'],
            'colocacao_final'   => (int) $l['colocao_final'],
            'valor_palpite'     => $valor,
            'rateado'           => $rateado,
        ];
    }

    /** O instantâneo tem um sorteio por item: todos contam como uma extração só. */
    private static function extracaoRepetida(array $l)
    {
        return JogoInstantaneo::eh($l['sigla']) ? 'instantanea' : (int) $l['sorteio_id'];
    }

    private static function linhaAtiva(array $l): bool
    {
        return trim((string) $l['modalidade_ativa']) === 'S' && trim((string) $l['jogo_ativo']) === 'S';
    }

    /** O que uma nova venda do item gravaria com as regras de hoje. */
    private static function valoresRepetidos(array $l, array $item): array
    {
        return ApostaValorCalculator::calcular(
            $l['sigla'], (int) $l['qtd_colocacao_premio'], $item['palpites'],
            $item['colocacao_inicial'], $item['colocacao_final'], $item['valor_palpite'], $item['rateado']
        );
    }

    private static function avisoValorMudou(array $l, array $novo): array
    {
        $igual = Dinheiro::de($novo['total_sorteio'])->centavos() === Dinheiro::de($l['total_sorteio'])->centavos()
            && Dinheiro::de($novo['valor_palpites'])->centavos() === Dinheiro::de($l['valor_palpites'])->centavos();
        return $igual ? [] : ['Palpite ' . $l['palpites'] . ': o total ou a base do prêmio da venda original não se repete. Confira antes de vender.'];
    }

    private static function avisoLimite(array $item, int $area_id, $valor, int $partes): ?string
    {
        try
        {
            self::validarLimitePalpite(0, $item['modalidade_id'], $area_id, $valor, $partes);
            return null;
        }
        catch (BusinessException $e)
        {
            return $e->getMessage() . '. Ajuste o valor antes de vender.';
        }
    }

    /** Conta as ocorrências, confere os limites de hoje e monta `itens`, `ignorados` e `avisos`. */
    private static function montarRepeticao(array $itensPorId, array $copias, array $ignorados, array $avisos,
                                            array $linhas, int $area_id, int $partes = 1): array
    {
        $extracoes    = count(array_unique(array_map([self::class, 'extracaoRepetida'], $linhas)));
        $itens        = [];
        $qtdIgnorados = 0;
        foreach ($itensPorId as $id => $item)
        {
            if (isset($ignorados[$id]))
            {
                $qtdIgnorados += max($copias[$id]);
                continue;
            }
            if (count($copias[$id]) !== $extracoes || min($copias[$id]) !== max($copias[$id]))
            {
                $avisos[] = 'As apostas não eram iguais em todas as extrações; o carrinho repetido vale inteiro para cada extração escolhida. Confira o total.';
            }
            $limite = self::avisoLimite($item, $area_id, $item['valor_palpite'], $partes);
            if ($limite !== null) $avisos[] = $limite;
            array_push($itens, ...array_fill(0, max($copias[$id]), $item));
        }
        return ['itens' => $itens, 'ignorados' => $qtdIgnorados, 'avisos' => array_values(array_unique($avisos))];
    }

    /**
     * Lista os bilhetes do vendedor autenticado com filtros opcionais.
     */
    public static function lista($param)
    {
        try
        {
            $usuario_id  = $param['_auth']['id'] ?? null;
            $data_inicio = $param['data_inicio'] ?? date('Y-m-d');
            $data_fim    = $param['data_fim']    ?? date('Y-m-d');
            $situacao    = $param['situacao']    ?? 'todos'; // todos|ativos|cancelados|premiados
            $pagina      = max(1, (int) ($param['pagina'] ?? 1));
            $por_pagina  = min(50, max(10, (int) ($param['por_pagina'] ?? 20)));
            $offset      = ($pagina - 1) * $por_pagina;

            if (!$usuario_id) throw new BusinessException('Usuário não autenticado');

            TTransaction::open('permission');

            $vendedor = self::getVendedor($usuario_id);
            $conn     = TTransaction::get();

            $where  = "WHERE jb.vendedor_id = :vid AND DATE(jb.data_hora) BETWEEN :di AND :df";
            $binds  = [':vid' => $vendedor->vendedor_id, ':di' => $data_inicio, ':df' => $data_fim];

            if ($situacao === 'ativos')     $where .= " AND jb.cancelado = 'N'";
            if ($situacao === 'cancelados') $where .= " AND jb.cancelado = 'S'";
            if ($situacao === 'premiados')
            {
                $where .= " AND jb.cancelado = 'N' AND EXISTS (
                    SELECT 1 FROM mov_jb_sorteio s WHERE s.jb_id = jb.jb_id AND s.sorteado = 'S')";
            }

            $sql = "
                SELECT
                    jb.jb_id, jb.bilhete_numero, jb.data_hora,
                    jb.total_bilhete, jb.comissao_valor,
                    jb.cancelado, jb.string_autorizacao,
                    jb.sorteios_ids, jb.sorteios_quantidade,
                    jb.nome_cliente
                FROM mov_jb jb
                {$where}
                ORDER BY jb.data_hora DESC
                LIMIT {$por_pagina} OFFSET {$offset}
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($binds);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $stmtTotal = $conn->prepare("SELECT COUNT(*) FROM mov_jb jb {$where}");
            $stmtTotal->execute($binds);
            $total = (int) $stmtTotal->fetchColumn();

            TTransaction::close();

            return [
                'total'     => $total,
                'pagina'    => $pagina,
                'por_pagina'=> $por_pagina,
                'bilhetes'  => array_map(fn($r) => [
                    'jb_id'              => (int)   $r['jb_id'],
                    'bilhete_numero'     => (int)   $r['bilhete_numero'],
                    'data_hora'          =>          $r['data_hora'],
                    'total_bilhete'      => Dinheiro::de($r['total_bilhete'])->paraFloat(),
                    'comissao_valor'     => $vendedor->exibe_comissao === 'S' ? Dinheiro::de($r['comissao_valor'])->paraFloat() : null,
                    'cancelado'          =>          $r['cancelado'],
                    'string_autorizacao' =>          $r['string_autorizacao'],
                    'sorteios_ids'       =>          $r['sorteios_ids'],
                    'nome_cliente'       =>          $r['nome_cliente'],
                ], $rows),
            ];
        }
        catch (Exception $e)
        {
            TTransaction::rollback();
            throw $e;
        }
    }

    // ─── helpers privados ────────────────────────────────────────────────────

    /** Chave vazia = venda sem idempotência (clientes antigos). */
    private static function lerChave($valor): ?string
    {
        $chave = trim((string) ($valor ?? ''));
        if ($chave === '') return null;
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $chave))
        {
            throw new BusinessException('chave_idempotencia inválida');
        }
        return $chave;
    }

    /** Vendedor que o app gravou como dono da venda. Ausente = app antigo, sem conferência. */
    public static function lerVendedorEsperado($valor): ?int
    {
        if ($valor === null) return null;
        $id = is_int($valor) || is_string($valor)
            ? filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($id === false) throw new BusinessException('vendedor_esperado inválido');
        return $id;
    }

    /**
     * Vendedor autenticado, conferido com o dono da venda. O 409 é só deste conflito e não diz nada
     * sobre a venda (o app mantém a pendência); a mensagem não identifica nenhum dos dois.
     */
    public static function vendedorConferido($usuario_id, ?int $esperado)
    {
        $vendedor = self::getVendedor($usuario_id);
        if ($esperado !== null && (int) $vendedor->vendedor_id !== $esperado)
        {
            http_response_code(409);
            throw new BusinessException('Seu usuário está ligado a outro vendedor. Entre de novo e confira a venda com a banca.', 409);
        }
        return $vendedor;
    }

    /**
     * Jogo com `ratear_sorteios` vira um jogo por sorteio, cada um com a sua parte (`_rateio`) do valor
     * digitado. Sem o campo, o jogo volta sozinho. `_rateio` enviado pelo cliente é descartado.
     * `$grupo` é a posição do jogo no pedido: liga as partes do mesmo jogo.
     */
    private static function expandirRateio($jogo, int $grupo = 0): array
    {
        $jogo = is_array($jogo) ? $jogo : [];
        unset($jogo['_rateio']);
        if (!isset($jogo['ratear_sorteios'])) return [$jogo];

        $ids = $jogo['ratear_sorteios'];
        $validos = is_array($ids) ? array_filter($ids, fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) : [];
        if (!$validos || count($validos) !== count($ids) || count(array_unique(array_map('intval', $ids))) !== count($ids))
        {
            throw new BusinessException('Extrações do rateio inválidas.');
        }
        unset($jogo['ratear_sorteios']);

        $partes = [];
        foreach (array_values($ids) as $posicao => $id)
        {
            $partes[] = ['sorteio_id' => (int) $id, '_rateio' => [$posicao, count($ids), $grupo]] + $jogo;
        }
        return $partes;
    }

    /**
     * Item rateado entre extrações com centavo residual fica gravado com dois totais (3,34 e 3,33). Em cada
     * aposta, ordena os totais de cada extração: o N-ésimo de todas é o mesmo item se difere em até 1
     * centavo, e volta no menor valor. Devolve se juntou algum.
     */
    private static function juntarRateio(array &$itensPorId, array &$copias, array $totais): bool
    {
        $porAposta = [];
        foreach ($itensPorId as $id => $item)
        {
            unset($item['valor_palpite']);
            foreach ($copias[$id] as $extracao => $vezes)
            {
                for (; $vezes > 0; $vezes--) $porAposta[json_encode($item)][$extracao][] = $id;
            }
        }
        $juntou = false;
        foreach ($porAposta as $porExtracao)
        {
            if (count(array_unique(array_map('count', $porExtracao))) !== 1) continue;
            foreach ($porExtracao as &$ids) usort($ids, fn ($a, $b) => $totais[$a] <=> $totais[$b]);
            unset($ids);

            $novas = [];
            $difere = 0;
            foreach (array_keys(reset($porExtracao)) as $n)
            {
                $mesmoItem = array_column($porExtracao, $n);
                usort($mesmoItem, fn ($a, $b) => $totais[$a] <=> $totais[$b]);
                $difere = max($difere, $totais[end($mesmoItem)] - $totais[$mesmoItem[0]]);
                foreach (array_keys($porExtracao) as $extracao)
                {
                    $novas[$mesmoItem[0]][$extracao] = ($novas[$mesmoItem[0]][$extracao] ?? 0) + 1;
                }
            }
            if ($difere !== 1) continue;
            foreach (array_unique(array_merge(...array_values($porExtracao))) as $id)
            {
                if (isset($novas[$id])) $copias[$id] = $novas[$id];
                else unset($itensPorId[$id], $copias[$id]);
            }
            $juntou = true;
        }
        return $juntou;
    }

    /**
     * Valida um jogo do `registrar` e calcula os valores do item. Lança a exceção da primeira
     * regra violada. Devolve o item de mov_jb_sorteio (com `sorteio_id` e `total_jogo`).
     */
    private static function prepararJogo(array $jogo, $vendedor): array
    {
        $sorteio_id    = (int) ($jogo['sorteio_id'] ?? 0);
        $modalidade_id = (int) ($jogo['modalidade_id'] ?? 0);
        $palpites      = $jogo['palpites'] ?? [];
        $col_ini       = (int) ($jogo['colocacao_inicial'] ?? 1);
        $col_fim       = (int) ($jogo['colocacao_final'] ?? 1);
        $valor_palpite = $jogo['valor_palpite'] ?? 0;
        $rateado       = filter_var($jogo['rateado'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if (!$modalidade_id) throw new BusinessException('modalidade_id inválido');
        if (!is_array($palpites) || empty($palpites)) throw new BusinessException('Palpites não informados');
        if (!is_numeric($valor_palpite) || $valor_palpite <= 0) throw new BusinessException('Valor do palpite deve ser maior que zero');

        // A modalidade vem antes do sorteio: o jogo instantâneo não tem sorteio escolhido.
        $jogo_info   = self::getJogoDaModalidade($modalidade_id);
        $instantaneo = JogoInstantaneo::eh($jogo_info['abreviacao']);
        $cartela     = CartelaDezenas::eh($jogo_info['abreviacao']);
        [$parte, $partes, $grupo] = $jogo['_rateio'] ?? [0, 1, 0];
        if (isset($jogo['_rateio']) && ($instantaneo || $cartela))
        {
            throw new BusinessException('Esta aposta não pode ser dividida entre extrações.');
        }

        if ($instantaneo)
        {
            // O sorteio nasce na gravação do item (func_trg_mov_jb_sorteio_instantaneo), na
            // extração instantânea; o sorteio_id enviado é ignorado.
            $sorteio_id = 0;
            $conn = TTransaction::get();
            if (trim((string) $jogo_info['jogo_ativo']) !== 'S'
                || ModalidadeRestService::jogoDesligado($conn, JogoInstantaneo::FILTRO_BANCA))
            {
                throw new BusinessException('Jogo instantâneo não está liberado para venda.');
            }
            JogoInstantaneo::extracaoId($conn);
            if (JogoInstantaneo::foraDaArea($conn, (int) $vendedor->area_id))
            {
                throw new BusinessException('Jogo instantâneo não está liberado para a sua área.');
            }
            JogoInstantaneo::exigirHorario($conn, (int) $vendedor->area_id);
        }
        else
        {
            if (!$sorteio_id) throw new BusinessException('sorteio_id inválido');
            self::validarSorteioAberto($sorteio_id, $vendedor->area_id);
        }
        self::validarLimitePalpite($sorteio_id, $modalidade_id, $vendedor->area_id, $valor_palpite, $partes);

        if (trim((string) $jogo_info['modalidade_ativa']) !== 'S')
        {
            throw new BusinessException('Modalidade inativa.');
        }
        if (in_array($jogo_info['abreviacao'], self::SEM_APURACAO, true))
        {
            throw new BusinessException("Modalidade {$jogo_info['abreviacao']} não pode ser vendida: o sorteio não apura este jogo");
        }

        $qtd_max   = $jogo_info['qtd_max_palpites'] !== null ? (int) $jogo_info['qtd_max_palpites'] : null;
        if ($instantaneo)
        {
            // Colocação até a qtd_premios da modalidade (no jogo normal, a premiacao_maxima da extração).
            $palpites = JogoInstantaneo::validarPalpites($jogo_info['abreviacao'], $palpites);
            JogoInstantaneo::validarQuantidade(count($palpites), $qtd_max);
            JogoInstantaneo::validarColocacao($col_ini, $col_fim, (int) $jogo_info['qtd_premios']);
            self::validarSemCotacaoZero($modalidade_id, $jogo_info['abreviacao'], $palpites);
        }
        else
        {
            $extracao = self::validarExtracao($sorteio_id, (int) $jogo_info['filtro_banca'], $modalidade_id);
            if (!$cartela)
            {
                $palpites = PalpiteJb::validar($jogo_info['abreviacao'], (int) $jogo_info['tamanho_max'], $palpites);
                JogoInstantaneo::validarQuantidade(count($palpites), $qtd_max);
                self::validarColocacaoDaExtracao($col_ini, $col_fim, (int) $extracao['premiacao_maxima']);
                PalpiteJb::validarJanela($jogo_info['abreviacao'], (int) $jogo_info['qtd_colocacao_premio'], $col_ini, $col_fim);
                self::validarSemCotacaoZero($modalidade_id, $jogo_info['abreviacao'], $palpites);
            }
        }

        if (strlen(implode(',', $palpites)) > 2000) throw new BusinessException('Palpites demais nesta aposta. Divida em duas.');

        if ($cartela)
        {
            // A Home esconde o jogo desligado; aqui fecha para quem já estava na cartela.
            self::validarJogoLigado($jogo_info);
            $palpites = CartelaDezenas::validar(
                $palpites, (int) $jogo_info['qtd_dezenas'], (int) $jogo_info['qtd_dezenas_grade']
            );
            $faixas = [$jogo_info['multiplicador_colocacao_01'], $jogo_info['multiplicador_colocacao_02'], $jogo_info['multiplicador_colocacao_03']];
            // CR-05: a configuração precisa ter chance de prêmio e de não ganhar. Modalidade histórica
            // incompatível não vende; bilhete já vendido não muda.
            CartelaDezenas::validarFaixas(
                $jogo_info['abreviacao'], (int) $jogo_info['qtd_dezenas'], Modalidade::gradeDaBanca((int) $jogo_info['filtro_banca']),
                $faixas
            );
            // Colocações que a trigger apura para o jogo; o app não escolhe.
            $col_ini = 1;
            $col_fim = CartelaDezenas::colocacaoFinal($jogo_info['abreviacao']);
        }
        $valores   = ApostaValorCalculator::calcular(
            $jogo_info['abreviacao'], (int) $jogo_info['qtd_colocacao_premio'],
            $palpites, $col_ini, $col_fim, $valor_palpite, $rateado
        );
        if ($partes > 1)
        {
            $valores = ApostaValorCalculator::parteDaExtracao($valores, $parte, $partes);
        }

        $total_jogo = $valores['total_sorteio'];
        // Ex.: R$ 0,01 rateado em 3 extrações no app; o item gravaria R$ 0,00.
        if ($total_jogo <= 0)
        {
            throw new BusinessException('Valor da aposta abaixo de R$ 0,01.');
        }
        // Base do prêmio zerada (R$ 0,02 em dez prêmios, R$ 1,00 em 264 combinações): cobraria e nunca pagaria.
        if ($valores['valor_palpites'] <= 0)
        {
            throw new BusinessException('Valor muito baixo para esta aposta: dividido entre os prêmios e as combinações, o prêmio seria R$ 0,00. Aumente o valor.');
        }
        self::validarValorMinimo($jogo_info, Dinheiro::de($total_jogo), $valores['colocacoes'] * ($cartela ? 1 : count($palpites)));
        if ($cartela)
        {
            $minimo = CartelaDezenas::valorMinimo($jogo_info['abreviacao'], $faixas);
            if ($minimo->maiorQue(Dinheiro::de($total_jogo)))
            {
                throw new BusinessException("Valor mínimo desta cartela: {$minimo->formatar()}. Abaixo disso, uma faixa de prêmio pagaria R$ 0,00.");
            }
        }

        return [
            'sorteio_id'       => $sorteio_id,
            'instantaneo'      => $instantaneo,
            'filtro_banca'     => (int) $jogo_info['filtro_banca'],
            'modalidade_id'    => $modalidade_id,
            'palpites'         => $palpites,
            // A cartela inteira é um palpite (um registro em mov_jb_sort_palpite).
            'palpites_qtde'    => $cartela ? 1 : count($palpites),
            'colocao_inicial'  => $col_ini,
            'colocao_final'    => $col_fim,
            'valor_palpites'   => $valores['valor_palpites'],
            'total_jogo'       => $total_jogo,
            'rateado'          => $cartela || $rateado, // a cartela é cobrada uma vez: a opção não existe
            'valor_digitado'   => $valor_palpite,
            'rateio_grupo'     => $partes > 1 ? $grupo : null,
            'rateio_extracoes' => $partes > 1 ? $partes : null,
        ];
    }

    /** `SELECT ... FOR UPDATE` da linha do bilhete (a mesma trava do pagamento), ou `null`. */
    private static function travarBilhete(int $jb_id): ?array
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT jb_id, vendedor_id, cancelado, data_hora, reimpressao FROM mov_jb WHERE jb_id = :id FOR UPDATE'
        );
        $stmt->execute([':id' => $jb_id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Itens do bilhete no formato de PosVenda (situação do prêmio e do sorteio). Chamar depois de
     * `travarBilhete`. `FOR SHARE` no sorteio: um resultado sendo lançado (situacao A -> F) espera
     * esta transação, ou esta espera ele e lê o sorteio já encerrado.
     */
    private static function itensPosVenda(int $jb_id): array
    {
        $stmt = TTransaction::get()->prepare(
            "SELECT js.sorteado, js.sorteado_pago, ms.situacao, e.extracao_instantanea
               FROM mov_jb_sorteio js
               JOIN mov_sorteio ms ON ms.sorteio_id = js.sorteio_id
               JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
              WHERE js.jb_id = :jb
              ORDER BY ms.sorteio_id
                FOR SHARE OF ms"
        );
        $stmt->execute([':jb' => $jb_id]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private static function bilhetePorChave(int $vendedor_id, string $chave): ?int
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT jb_id FROM mov_jb WHERE vendedor_id = :vid AND chave_idempotencia = :chave'
        );
        $stmt->execute([':vid' => $vendedor_id, ':chave' => $chave]);
        $jb_id = $stmt->fetchColumn();
        return $jb_id === false ? null : (int) $jb_id;
    }

    /** Trava das vendas do vendedor até o commit: `registrar` e `resolverPendencia` entram um por vez. */
    private static function travarVendasDoVendedor(int $vendedor_id): void
    {
        TTransaction::get()->prepare('SELECT pg_advisory_xact_lock(:ns, :vid)')
            ->execute([':ns' => self::LOCK_NUMERACAO, ':vid' => $vendedor_id]);
    }

    /**
     * Compartilhada entre vendas e exclusiva na edição de cartela (Modalidade::validarFaixasDaBanca):
     * a edição espera as vendas em curso e a venda lê a configuração já com a edição aplicada.
     */
    private static function travarCartelas(array $jogos): void
    {
        $conn = TTransaction::get();
        $stmt = $conn->prepare(
            "SELECT DISTINCT j.filtro_banca FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
              WHERE m.modalidade_id = ANY(CAST(:ids AS bigint[]))
                AND upper(trim(j.abreviacao)) IN ('" . implode("', '", CartelaDezenas::SIGLAS) . "')
              ORDER BY j.filtro_banca"
        );
        $stmt->execute([':ids' => self::idsDosJogos($jogos, 'modalidade_id')]);
        $trava = $conn->prepare('SELECT pg_advisory_xact_lock_shared(:chave)');
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $filtro_banca)
        {
            $trava->execute([':chave' => Modalidade::TRAVA_BANCA + (int) $filtro_banca]);
        }
    }

    /**
     * `FOR SHARE` conflita com o `FOR NO KEY UPDATE` de ResultadoGravacao::travar: ou o resultado espera
     * esta venda e apura os itens dela, ou a venda espera o resultado e a validação já vê o sorteio
     * lançado ou encerrado. Em ordem de id, para duas travas de vários sorteios não se cruzarem.
     */
    private static function travarSorteios(array $jogos): void
    {
        TTransaction::get()->prepare(
            'SELECT 1 FROM mov_sorteio WHERE sorteio_id = ANY(CAST(:ids AS bigint[])) ORDER BY sorteio_id FOR SHARE'
        )->execute([':ids' => self::idsDosJogos($jogos, 'sorteio_id')]);
    }

    /** Desativação, limite de venda e vínculo mudam antes desta venda (e valem para ela) ou só depois do commit. */
    private static function travarCadastroDoVendedor(int $vendedor_id): void
    {
        TTransaction::get()->prepare('SELECT 1 FROM cad_vendedor WHERE vendedor_id = :vid FOR SHARE')
            ->execute([':vid' => $vendedor_id]);
    }

    /** IDs do campo nos jogos, no formato de array do PostgreSQL. Jogo malformado é recusado depois, em `prepararJogo`. */
    private static function idsDosJogos(array $jogos, string $campo): string
    {
        return '{' . implode(',', array_unique(array_map(
            fn ($jogo) => (int) (is_array($jogo) ? ($jogo[$campo] ?? 0) : 0), $jogos
        ))) . '}';
    }

    private static function chaveDescartada(int $vendedor_id, string $chave): bool
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT 1 FROM mov_jb_descarte WHERE vendedor_id = :vid AND chave_idempotencia = :chave'
        );
        $stmt->execute([':vid' => $vendedor_id, ':chave' => $chave]);
        return $stmt->fetchColumn() !== false;
    }

    /** `detalhe` depois do commit: se o vínculo mudou nesse intervalo, responde o conflito, não "não pertence". */
    private static function detalheDaVenda(array $auth, int $jb_id, ?int $esperado): array
    {
        try
        {
            return self::detalhe(['_auth' => $auth, 'bilhete_id' => $jb_id]);
        }
        catch (BusinessException $e)
        {
            try
            {
                TTransaction::open('permission');
                self::vendedorConferido($auth['id'], $esperado);
                TTransaction::close();
            }
            catch (Exception $conflito)
            {
                TTransaction::rollback();
                throw $conflito;
            }
            throw $e;
        }
    }

    private static function respostaRegistro(array $param, int $jb_id, bool $reenvio, ?int $esperado): array
    {
        try
        {
            $detalhe = self::detalheDaVenda($param['_auth'], $jb_id, $esperado);
        }
        catch (BusinessException $e)
        {
            if ($e->getCode() === 409) throw $e; // conflito de vendedor: já mantém a pendência
            // A venda já está gravada: erro técnico, para o app manter a pendência.
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
        $detalhe['reenvio'] = $reenvio;
        return $detalhe;
    }

    private static function getVendedor($usuario_id)
    {
        $repo = new TRepository('Vendedor');
        $criteria = new TCriteria;
        $criteria->add(new TFilter('usuario_id', '=', $usuario_id));
        $criteria->add(new TFilter('ativo', '=', 'S'));
        $lista = $repo->load($criteria);

        // Exception (500), não BusinessException: no reenvio a venda pode já estar gravada, e um
        // 422 faria o app descartar a pendência.
        if (empty($lista)) throw new Exception('Vendedor não encontrado');
        return $lista[0];
    }

    private static function validarTerminal($terminal_id, $vendedor_id)
    {
        try
        {
            TerminalAuthHelper::validateForBilhete((int) $terminal_id, $vendedor_id);
        }
        catch (BusinessException $e)
        {
            // Mantém mensagem legada para o app quando o terminal não se aplica ao vendedor.
            throw new BusinessException('Terminal inválido para este vendedor');
        }
    }

    private static function getJogoDaModalidade($modalidade_id)
    {
        $conn = TTransaction::get();
        $stmt = $conn->prepare(
            "SELECT trim(j.abreviacao) AS abreviacao, COALESCE(j.qtd_colocacao_premio, 1) AS qtd_colocacao_premio,
                    j.filtro_banca, j.tamanho_max, COALESCE(m.multiplicador, 0)::int AS qtd_dezenas, m.qtd_dezenas_grade,
                    j.ativo AS jogo_ativo, m.ativo AS modalidade_ativa, m.qtd_premios, m.qtd_max_palpites,
                    m.valor_minimo_premio, m.valor_minimo_aposta,
                    m.multiplicador_colocacao_01, m.multiplicador_colocacao_02, m.multiplicador_colocacao_03
             FROM cad_modalidade m
             JOIN int_jogo j ON j.jogo_id = m.jogo_id
             WHERE m.modalidade_id = :mid"
        );
        $stmt->execute([':mid' => $modalidade_id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) throw new BusinessException("Modalidade {$modalidade_id} não encontrada");
        return $row;
    }

    private static function validarSorteioAberto($sorteio_id, $area_id)
    {
        // data do sorteio + hora limite da extração (regra única em SorteioDisponibilidade)
        if (!SorteioDisponibilidade::estaVendavel(TTransaction::get(), (int) $sorteio_id, (int) $area_id))
        {
            throw new BusinessException("Sorteio {$sorteio_id} não disponível para esta área ou já encerrado");
        }
    }

    /** Quininha/Seninha/Lotinha: jogo ligado em int_jogo e em cfg_parametros. */
    private static function validarJogoLigado(array $jogo_info)
    {
        $filtro = (int) $jogo_info['filtro_banca'];
        if (trim((string) $jogo_info['jogo_ativo']) !== 'S'
            || ModalidadeRestService::jogoDesligado(TTransaction::get(), $filtro))
        {
            throw new BusinessException(ModalidadeRestService::nomeDoJogo($filtro) . ' não está liberada para venda.');
        }
    }

    /**
     * A extração do sorteio é do jogo (a apuração só olha as extrações do filtro_banca) e aceita a
     * modalidade (cfg_extracao_modalidade). Devolve a linha da extração (`premiacao_maxima`).
     */
    private static function validarExtracao($sorteio_id, int $filtro_banca, int $modalidade_id): array
    {
        $stmt = TTransaction::get()->prepare(
            'SELECT e.filtro_banca, e.premiacao_maxima, '
            . ModalidadeRestService::sqlModalidadeNaExtracao('e.extracao_id', (string) $modalidade_id) . ' AS modalidade_liberada
             FROM mov_sorteio ms
             JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
             WHERE ms.sorteio_id = :sid'
        );
        $stmt->execute([':sid' => $sorteio_id]);
        $extracao = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$extracao || (int) $extracao['filtro_banca'] !== $filtro_banca)
        {
            throw new BusinessException('A extração escolhida não é deste jogo.');
        }
        if (!$extracao['modalidade_liberada'])
        {
            throw new BusinessException('Modalidade não disponível nesta extração.');
        }
        return $extracao;
    }

    /** JB comum: colocação dentro dos prêmios que a extração apura (cad_extracao.premiacao_maxima). */
    private static function validarColocacaoDaExtracao(int $col_ini, int $col_fim, int $premiacao_maxima): void
    {
        if ($col_ini < 1 || $col_ini > $col_fim || $col_fim > $premiacao_maxima)
        {
            $faixa = $premiacao_maxima <= 1 ? 'só o 1º' : "do 1º ao {$premiacao_maxima}º";
            throw new BusinessException("Colocação inválida: esta extração paga {$faixa}.");
        }
    }

    /** Palpite cotado (cfg_palpite_cotado ativo) a 0% nunca paga: a venda é recusada, como no legado. */
    private static function validarSemCotacaoZero(int $modalidade_id, string $sigla, array $palpites): void
    {
        $cotados = ModalidadeRestService::palpitesCotados(TTransaction::get(), $modalidade_id, $sigla);
        foreach ($cotados as $c)
        {
            if ($c['cotacao'] > 0) continue;
            foreach ($palpites as $p)
            {
                if (PalpiteJb::casaCotado($sigla, $p, $c['componente'], $c['palpite']))
                {
                    throw new BusinessException("Número {$c['palpite']} indisponível");
                }
            }
        }
    }

    /**
     * Mínimos da modalidade (nulo = sem mínimo; igual passa), sobre o que é cobrado em cada extração: por
     * prêmio compara o valor de um palpite numa colocação, por aposta o total do item.
     */
    private static function validarValorMinimo(array $jogo_info, Dinheiro $total, int $partes): void
    {
        $premio = Dinheiro::de($jogo_info['valor_minimo_premio']);
        // Multiplica o mínimo em vez de dividir o total: sem arredondamento.
        if (Dinheiro::produto($premio->paraBanco(), $partes)->maiorQue($total))
        {
            throw new BusinessException("O valor mínimo por prêmio é {$premio->formatar()} nesta modalidade. Verifique o valor, os palpites e os prêmios.");
        }
        $aposta = Dinheiro::de($jogo_info['valor_minimo_aposta']);
        if ($aposta->maiorQue($total))
        {
            throw new BusinessException("O valor mínimo por aposta é {$aposta->formatar()}. Valor apostado: {$total->formatar()}");
        }
    }

    /** $extracoes: em quantas extrações o valor é dividido; o limite vale para a parte de cada uma. */
    private static function validarLimitePalpite($sorteio_id, $modalidade_id, $area_id, $valor, int $extracoes = 1)
    {
        $conn = TTransaction::get();
        $stmt = $conn->prepare(
            "SELECT COALESCE(al.limite_palpite, m.limite_palpite, 0) AS limite
             FROM cad_modalidade m
             LEFT JOIN cfg_area_limite al
                ON al.modalidade_id = m.modalidade_id AND al.area_id = :area_id
             WHERE m.modalidade_id = :mid"
        );
        $stmt->execute([':area_id' => $area_id, ':mid' => $modalidade_id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $limite = Dinheiro::de($row['limite'] ?? null);
        $valor  = Dinheiro::de($valor);
        if ($row && $limite->ehPositivo() && $valor->maiorQue(Dinheiro::produto($limite->paraBanco(), $extracoes)))
        {
            $divisao = $extracoes > 1 ? " dividido em {$extracoes} extrações" : '';
            throw new BusinessException("Valor {$valor->formatar()}{$divisao} excede o limite de {$limite->formatar()} para esta modalidade");
        }
    }

    /** Bilhete instantâneo tem carrinho próprio: os quatro jogos instantâneos misturam só entre si. */
    private static function exigirCarrinhoSeparado(bool $temInstantaneo, bool $temOutroJogo): void
    {
        if ($temInstantaneo && $temOutroJogo)
        {
            throw new BusinessException('Jogo instantâneo é vendido em bilhete separado.');
        }
    }

    private static function validarLimiteVenda($vendedor, Dinheiro $total)
    {
        $limite = Dinheiro::de($vendedor->limite_venda ?? null);
        if ($limite->ehPositivo() && $total->maiorQue($limite))
        {
            throw new BusinessException("Total do bilhete {$total->formatar()} excede o limite de venda do vendedor");
        }
    }

    /**
     * Número visível do bilhete: sequência por vendedor e dia local. Chamar com a trava de numeração
     * do vendedor já obtida em `registrar` (advisory de transação, liberada no commit/rollback), para
     * duas vendas do mesmo vendedor não lerem o mesmo MAX. A trava vem depois da do fechamento
     * (compartilhada) e o fechamento não espera por ela, então não há ciclo. Vendedores diferentes
     * não se esperam; do mesmo vendedor se serializam até o commit.
     */
    private static function proximoBilheteNumero(int $vendedor_id, string $dia): int
    {
        $conn = TTransaction::get();
        $stmt = $conn->prepare(
            "SELECT COALESCE(MAX(bilhete_numero), 0) + 1 FROM mov_jb
             WHERE vendedor_id = :vid AND data_hora >= :hoje AND data_hora < :amanha"
        );
        // Dia local (America/Sao_Paulo), como data_hora é gravada; o banco roda em UTC.
        $stmt->execute([
            ':vid'    => $vendedor_id,
            ':hoje'   => $dia,
            ':amanha' => date('Y-m-d', strtotime($dia . ' +1 day')),
        ]);
        return (int) $stmt->fetchColumn();
    }

    private static function gerarAutorizacao()
    {
        return strtoupper(date('ymd') . substr(md5(uniqid('', true)), 0, 6));
    }

    private static function processarReimpressao($jb, $vendedor)
    {
        // Trava como o pagamento: contador e situação do prêmio lidos sem corrida.
        $travado = self::travarBilhete((int) $jb->jb_id);
        $erro = PosVenda::motivoNaoReimprime(
            $vendedor->toArray(),
            $travado,
            self::itensPosVenda((int) $jb->jb_id),
            time()
        );
        if ($erro !== null) throw new BusinessException($erro);

        // UPDATE só das duas colunas: `$jb` foi lido antes da trava e um store() desfaria um
        // cancelamento confirmado nesse meio-tempo.
        $jb->reimpressao      = (int) $travado['reimpressao'] + 1;
        $jb->data_reimpressao = date('Y-m-d H:i:s');
        $jb->cancelado        = $travado['cancelado'];
        TTransaction::get()->prepare('UPDATE mov_jb SET reimpressao = :r, data_reimpressao = :d WHERE jb_id = :id')
            ->execute([':r' => $jb->reimpressao, ':d' => $jb->data_reimpressao, ':id' => $jb->jb_id]);
    }
}
