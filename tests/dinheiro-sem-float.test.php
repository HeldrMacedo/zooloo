<?php

declare(strict_types=1);

/**
 * Arquivos migrados para Dinheiro (ADR-001) não voltam a fazer conta de dinheiro com float.
 * Arquivo novo com regra de dinheiro entra nesta lista.
 */

const DINHEIRO_SEM_FLOAT = [
    'app/service/jb/PainelGestao.php',
    'app/resources/painel-gestao.php',
    'app/service/jb/ApostaValorCalculator.php',
    'app/service/jb/ApostaRegras.php',
    'app/service/rest/BilheteRestService.php',
    'app/service/jb/Coleta.php',
    'app/service/jb/CaixaResumo.php',
    'app/service/jb/CobrancaPix.php',
    'app/service/jb/InfinitePay.php',
    'app/service/rest/PagamentoRestService.php',
    'app/service/jb/PagamentoPremio.php',
    'app/control/ExtracaoDescarga/ExtracaoDescargaForm.php',
    'app/service/auth/ApplicationAuthenticationRestService.php',
    'app/service/rest/ModalidadeRestService.php',
    'app/service/rest/VendasJbRestService.php',
    'app/service/rest/VendedorRestService.php',
    'app/control/descarrego/DescarregoList.php',
    'app/control/premiacao/PremiacaoList.php',
    'app/control/relatorio/ApuracaoList.php',
    'app/control/relatorio/BilheteList.php',
    'app/control/relatorio/ColetaList.php',
    'app/control/relatorio/ConsultaVendasList.php',
    'app/control/relatorio/GeralCaixaJbList.php',
    'app/control/relatorio/GeralComissaoList.php',
    'app/control/relatorio/GeralFinanceiroList.php',
    'app/control/relatorio/MapaApostasList.php',
    'app/control/relatorio/MovimentoExtracaoList.php',
    'app/control/relatorio/MovimentoVendasExtracaoList.php',
    'app/control/relatorio/MovimentoVendasModalidadeList.php',
    'app/control/relatorio/MovimentoVendasVendedorList.php',
    'app/control/relatorio/VendasPorSorteioList.php',
];

/** Campos que não são dinheiro (ADR-001) e saem como float. `comissao` aqui é o percentual do cadastro; em outros arquivos é valor. */
const NAO_E_DINHEIRO = [
    'app/service/rest/ModalidadeRestService.php' => "/'(multiplicador(_colocacao_\\d+)?|mult_col_\\d+|cotacao)'\\s*=>/",
    'app/service/rest/VendedorRestService.php' => "/'comissao'\\s*=>/",
    'app/service/auth/ApplicationAuthenticationRestService.php' => "/'comissao'\\s*=>/",
];

test('Dinheiro: arquivos migrados não usam (float), floatval nem round', function () {
    $achados = [];
    foreach (DINHEIRO_SEM_FLOAT as $arquivo) {
        $livre = NAO_E_DINHEIRO[$arquivo] ?? null;
        foreach (file(__DIR__ . '/../' . $arquivo) as $n => $linha) {
            if (!($livre && preg_match($livre, $linha)) && preg_match('/\(float\)|\bfloatval\s*\(|\bround\s*\(/', $linha)) {
                $achados[] = $arquivo . ':' . ($n + 1) . ' ' . trim($linha);
            }
        }
    }
    assertSameValue([], $achados, 'use Dinheiro (app/lib/util/Dinheiro.php)');
});
