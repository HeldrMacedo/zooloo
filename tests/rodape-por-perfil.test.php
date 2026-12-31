<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/service/auth/EscopoAcesso.php';
require_once dirname(__DIR__) . '/app/lib/util/RodapePorPerfil.php';

test('rodapé: Master vê ferramentas, Administrador só a unidade, os demais nada', function (): void {
    $html = 'A<!--[RODAPE]-->unidade<!--[FERRAMENTAS]-->DB<!--[/FERRAMENTAS]--><!--[/RODAPE]-->B<!--[FERRAMENTAS]-->trace<!--[/FERRAMENTAS]-->C';
    $limpo = static fn (string $perfil): string =>
        (string) preg_replace('/<!--.*?-->/', '', RodapePorPerfil::aplicar($html, $perfil));
    assertSameValue('AunidadeDBBtraceC', $limpo('master'));
    assertSameValue('AunidadeBC', $limpo('admin'));
    foreach (['gerente', 'vendedor', 'outro', ''] as $perfil) {
        assertSameValue('ABC', $limpo($perfil));
    }
});

test('rodapé: no layout real, Trace e DB só chegam ao Master', function (): void {
    $layout = (string) file_get_contents(dirname(__DIR__) . '/app/templates/zoo/layout.html');
    foreach (['SystemDatabaseExplorer', 'debug-panel', 'SystemModulesCheckView', 'SystemFilesDiff', 'SystemInformationView'] as $alvo) {
        assertTrue(str_contains(RodapePorPerfil::aplicar($layout, 'master'), $alvo), "Master sem {$alvo}");
        assertTrue(!str_contains(RodapePorPerfil::aplicar($layout, 'admin'), $alvo), "Administrador recebe {$alvo}");
    }
    assertTrue(str_contains(RodapePorPerfil::aplicar($layout, 'admin'), '<footer'), 'Administrador vê o rodapé');
    assertTrue(!str_contains(RodapePorPerfil::aplicar($layout, 'gerente'), '<footer'), 'Gerente não recebe rodapé');
    assertTrue(str_contains(RodapePorPerfil::aplicar($layout, 'gerente'), '{userunitname}'), 'Unidade fica no menu do usuário');
});

test('alerta do site: a chamada só chega a Master e Administrador', function (): void {
    $layout = (string) file_get_contents(dirname(__DIR__) . '/app/templates/zoo/layout.html');
    foreach (['master' => true, 'admin' => true, 'gerente' => false, 'vendedor' => false, '' => false] as $perfil => $recebe) {
        assertSameValue($recebe, str_contains(RodapePorPerfil::aplicar($layout, $perfil), 'vigiarSite'), $perfil);
    }
});
