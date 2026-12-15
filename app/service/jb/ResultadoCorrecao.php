<?php

use Adianti\Control\TAction;
use Adianti\Core\AdiantiCoreApplication;
use Adianti\Database\TTransaction;
use Adianti\Widget\Base\TScript;
use Adianti\Widget\Dialog\TInputDialog;
use Adianti\Widget\Dialog\TMessage;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TText;
use Adianti\Wrapper\BootstrapFormBuilder;

/**
 * Correção do resultado de um sorteio já encerrado, comum aos quatro *ResultadoForm. Só Master e
 * Administrador, com motivo, e só enquanto nenhum prêmio do sorteio foi pago (ResultadoGravacao). A
 * trigger de mov_sorteio reapura os ganhadores quando os números mudam, mesmo com o sorteio encerrado.
 * Regra de negócio: docs/product-specs/dominio.md, seção "Lançamento de resultado".
 */
final class ResultadoCorrecao
{
    public const SEM_PERMISSAO = 'Só Master e Administrador corrigem sorteio encerrado.';

    public static function permitida(): bool
    {
        return in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true);
    }

    /** Abre o diálogo com os números atuais e o motivo. $classe = form que trata onConfirmCorrigir. */
    public static function dialogo(string $classe, array $param): void
    {
        try {
            self::exigirPermissao();
            TTransaction::open('permission');
            $sorteio = new MovSorteio($param['sorteio_id'] ?? null);
            self::exigirEncerrado($sorteio);
            TTransaction::close();

            $sorteio_id = new THidden('sorteio_id');
            $sorteio_id->setValue($sorteio->sorteio_id);
            $numeros = new TEntry('numeros_sorteados');
            $numeros->setValue($sorteio->numeros_sorteados);
            $numeros->setSize('100%');
            $motivo = new TText('motivo');
            $motivo->setSize('100%', 60);

            $form = new BootstrapFormBuilder('form_corrigir_resultado');
            $form->addFields([$sorteio_id]);
            $form->addFields([new TLabel('Números corretos:')], [$numeros]);
            $form->addFields([new TLabel('Motivo:')], [$motivo]);

            $acao = new TAction([$classe, 'onConfirmCorrigir']);
            $acao->setParameter('stay-open', 1); // um erro de digitação não apaga o motivo
            $form->addAction('Corrigir', $acao, 'fa:check green');

            new TInputDialog('Corrigir resultado encerrado', $form);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Grava a correção e recarrega o form.
     *
     * @param callable(MovSorteio, string): string $validar regras do jogo; devolve os números normalizados
     */
    public static function confirmar(string $classe, array $param, callable $validar): void
    {
        try {
            self::exigirPermissao();
            $motivo = trim((string) ($param['motivo'] ?? ''));
            if ($motivo === '') {
                throw new BusinessException('Informe o motivo da correção.');
            }

            TTransaction::open('permission');
            $sorteio = ResultadoGravacao::travar($param['sorteio_id'] ?? 0);
            self::exigirEncerrado($sorteio);
            $numeros = $validar($sorteio, (string) ($param['numeros_sorteados'] ?? ''));
            if ($numeros === (string) $sorteio->numeros_sorteados) {
                throw new BusinessException('Os números informados são iguais aos do resultado atual.');
            }
            ResultadoGravacao::numeros('Corrigir', $sorteio, $numeros, $classe, $motivo);
            TTransaction::close();

            if (preg_match('/^tinputdialog_\d+$/', (string) ($param['modalId'] ?? ''))) {
                TScript::create("tdialog_close('{$param['modalId']}');");
            }
            new TMessage('info', 'Resultado corrigido. Os ganhadores foram reapurados.');
            AdiantiCoreApplication::loadPage($classe, 'onEdit', ['key' => $sorteio->sorteio_id]);
        } catch (Exception $e) {
            TTransaction::rollback();
            new TMessage('error', $e->getMessage());
        }
    }

    private static function exigirPermissao(): void
    {
        if (!self::permitida()) {
            throw new BusinessException(self::SEM_PERMISSAO);
        }
    }

    private static function exigirEncerrado(MovSorteio $sorteio): void
    {
        if ($sorteio->situacao !== 'F') {
            throw new BusinessException('Só sorteio encerrado é corrigido. Use Salvar no sorteio aberto.');
        }
    }
}
