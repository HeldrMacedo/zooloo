<?php

use Adianti\Widget\Base\TElement;
use Adianti\Widget\Container\TPanelGroup;
use Adianti\Widget\Container\TVBox;
use Adianti\Widget\Datagrid\TDataGrid;
use Adianti\Widget\Datagrid\TDataGridAction;
use Adianti\Widget\Datagrid\TDataGridColumn;
use Adianti\Widget\Util\TXMLBreadCrumb;
use Adianti\Wrapper\BootstrapDatagridWrapper;

/** Montagem comum das telas do menu Site. */
class TelaSite
{
    public static function moldura(string $programa): TVBox
    {
        $caixa = new TVBox;
        $caixa->style = 'width: 100%';
        $caixa->add(new TXMLBreadCrumb('menu.xml', $programa));
        $aviso = new TElement('div');
        $aviso->class = 'zoo-note mb-3';
        $aviso->add('Site: esta carteira é a das pessoas que jogam pelo site. Não é o caixa da banca.');
        $caixa->add($aviso);
        return $caixa;
    }

    /** @param array<string, string> $colunas campo => rótulo */
    public static function grade(array $colunas): BootstrapDatagridWrapper
    {
        $grade = new BootstrapDatagridWrapper(new TDataGrid);
        $grade->style = 'width: 100%';
        foreach ($colunas as $campo => $rotulo) {
            $grade->addColumn(new TDataGridColumn($campo, $rotulo, in_array($campo, ['valor', 'saldo'], true) ? 'right' : 'left'));
        }
        return $grade;
    }

    /**
     * Quadro com uma tabela só de leitura. O datagrid escapa cada célula.
     *
     * @param array<string, string> $colunas
     * @param list<array<string, mixed>> $linhas
     */
    public static function tabela(string $titulo, array $colunas, array $linhas, ?TDataGridAction $acao = null): TPanelGroup
    {
        $grade = self::grade($colunas);
        if ($acao !== null) {
            $grade->addAction($acao);
        }
        $grade->createModel();
        foreach ($linhas as $linha) {
            $grade->addItem((object) $linha);
        }
        return self::quadro($titulo, $linhas === [] ? '<span class="text-muted">Nada para mostrar.</span>' : $grade);
    }

    public static function quadro(string $titulo, mixed $conteudo): TPanelGroup
    {
        $quadro = new TPanelGroup($titulo);
        $quadro->add($conteudo)->style = 'overflow-x:auto';
        return $quadro;
    }

    /** Links numa linha só: cada `addFooter` repetiria o rodapé inteiro. @param list<TElement> $links */
    public static function rodape(array $links): TElement
    {
        $linha = new TElement('div');
        $linha->class = 'd-flex flex-wrap gap-3';
        foreach ($links as $link) {
            $linha->add($link);
        }
        return $linha;
    }

    public static function hora(?string $valor): string
    {
        return $valor === null ? '' : (new DateTimeImmutable($valor))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i');
    }

    /** Valor digitado em reais, como 1.234,56, em centavos. */
    public static function centavos(mixed $valor): int
    {
        if (!is_string($valor) || !preg_match('/^(\d{1,3}(\.\d{3})+|\d{1,9})(,\d{1,2})?$/D', trim($valor))) {
            throw new BusinessException('Informe um valor válido, como 1.234,56.');
        }
        return Dinheiro::de(str_replace(['.', ','], ['', '.'], trim($valor)))->centavos();
    }

    /** Centavos para campo de formulário, sem o símbolo. */
    public static function reais(int $centavos): string
    {
        return number_format($centavos / 100, 2, ',', '.');
    }
}
