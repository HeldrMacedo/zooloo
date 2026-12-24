<?php

/**
 * Arquivos do escopo de cobertura (ver scripts/coverage.php) que ainda ficam fora do gate de 90%.
 * Todo arquivo do escopo está aqui ou em coverage-targets.php: arquivo novo sem classificação derruba o check.
 * Ao passar de 90%, o arquivo sai daqui e entra nos alvos.
 */
$modelo = 'arquivo do template Adianti, sem regra nossa';
$semTeste = 'nenhuma suíte carrega o arquivo';

return [
    'app/control/CommonPage.php' => $modelo,
    'app/control/ExtracaoDescarga/ExtracaoDescargaForm.php' => '78,8% em 2026-12-23',
    'app/control/SearchBox.php' => $modelo,
    'app/control/WelcomeView.php' => $modelo,
    'app/control/area-cotacao/AreaCotacaoForm.php' => '47,9% em 2026-12-23',
    'app/control/area-cotacao/AreaCotacaoList.php' => '83,5% em 2026-12-23',
    'app/control/area-extracao/AreaExtracaoList.php' => '76,6% em 2026-12-23',
    'app/control/area-limite/AreaLimiteForm.php' => '78,6% em 2026-12-23',
    'app/control/area-limite/AreaLimiteList.php' => '85,0% em 2026-12-23',
    'app/control/area/AreaForm.php' => '1,4% em 2026-12-23',
    'app/control/extracao/ExtracaoForm.php' => '89,94% em 2026-12-24',
    'app/control/instantanea/InstantaneaModalidadeList.php' => '85,5% em 2026-12-23',
    'app/control/lotinha/LotinhaExtracaoForm.php' => $semTeste,
    'app/control/lotinha/LotinhaExtracaoList.php' => $semTeste,
    'app/control/lotinha/LotinhaModalidadeForm.php' => '1,3% em 2026-12-23',
    'app/control/lotinha/LotinhaResultadoForm.php' => '73,4% em 2026-12-23',
    'app/control/lotinha/LotinhaResultadoList.php' => '88,0% em 2026-12-23',
    'app/control/modalidade/ModalidadeForm.php' => '88,5% em 2026-12-23',
    'app/control/modalidade/ModalidadeList.php' => '86,4% em 2026-12-23',
    'app/control/palpite-cotado/PalpiteCotadoForm.php' => '76,9% em 2026-12-23',
    'app/control/parametros/ParametrosForm.php' => '87,1% em 2026-12-23',
    'app/control/parametros/ParametrosSistemaList.php' => '78,7% em 2026-12-23',
    'app/control/quininha/QuininhaExtracaoForm.php' => $semTeste,
    'app/control/quininha/QuininhaExtracaoList.php' => $semTeste,
    'app/control/quininha/QuininhaResultadoForm.php' => '73,2% em 2026-12-23',
    'app/control/quininha/QuininhaResultadoList.php' => '89,0% em 2026-12-23',
    'app/control/relatorio/ConsultaVendasList.php' => '72,7% em 2026-12-23',
    'app/control/relatorio/VendasPorSorteioList.php' => '68,1% em 2026-12-23',
    'app/control/seninha/SeninhaExtracaoForm.php' => $semTeste,
    'app/control/seninha/SeninhaExtracaoList.php' => $semTeste,
    'app/control/seninha/SeninhaModalidadeForm.php' => '60,9% em 2026-12-23',
    'app/control/seninha/SeninhaResultadoForm.php' => '73,4% em 2026-12-23',
    'app/control/seninha/SeninhaResultadoList.php' => '88,0% em 2026-12-23',
    'app/control/terminal/TerminalForm.php' => '71,8% em 2026-12-23',
    'app/control/usuario/UsuarioForm.php' => '85,3% em 2026-12-23',
    'app/control/usuario/UsuarioList.php' => '82,4% em 2026-12-23',
    'app/control/vendedor-mod-comissao/VendedorModComissaoForm.php' => '82,4% em 2026-12-23',
    'app/control/vendedor-mod-comissao/VendedorModComissaoList.php' => '86,7% em 2026-12-23',
    'app/control/vendedor/VendedorForm.php' => '86,1% em 2026-12-23',
    'app/service/auth/ApplicationAuthenticationService.php' => $modelo,
    'app/service/auth/LdapAuthenticationService.php' => $modelo,
    'app/service/auth/RecaptchaServices.php' => $modelo,
    'app/service/rest/RestEndpoints.php' => '75,0% em 2026-12-23',
    'app/service/rest/TerminalRestService.php' => '30,3% em 2026-12-23',
    'app/service/rest/VendasJbRestService.php' => $semTeste,
];
