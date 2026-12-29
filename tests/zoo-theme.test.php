<?php

declare(strict_types=1);

test('tema zoo possui todos os arquivos esperados e está ativo no application.php', function (): void {
    $root = dirname(__DIR__);
    $themeDir = $root . '/app/templates/zoo';

    $requiredFiles = [
        'layout.html',
        'layout-basic.html',
        'public.html',
        'login.html',
        'iframe.html',
        'libraries.html',
        'theme.css',
        'custom.css',
        'js/theme.js',
        'css/zoo-tokens.css',
        'css/zoo-adianti.css',
        'css/zoo-layout.css',
    ];

    foreach ($requiredFiles as $file) {
        assertTrue(file_exists($themeDir . '/' . $file), "Arquivo ausente no tema zoo: {$file}");
    }

    $config = require $root . '/app/config/application.php';
    assertSameValue('zoo', $config['general']['theme'] ?? null, 'Tema padrão deve ser zoo');
    assertSameValue('light', $config['template']['theme']['main_mode'] ?? null, 'main_mode padrão deve ser light');

    // Menu lateral sempre escuro, seja qual for a configuração do servidor ou o valor salvo no navegador.
    foreach (['layout.html', 'layout-basic.html', 'public.html'] as $html) {
        assertTrue(str_contains((string) file_get_contents("{$themeDir}/{$html}"), 'data-menu-theme="dark"'), "{$html}: menu deve ser escuro");
    }
    assertTrue(!str_contains((string) file_get_contents($themeDir . '/js/theme.js'), 'menu-theme'), 'theme.js não pode trocar o tema do menu');
});

test('tema zoo referencia arquivos CSS zoo-* nos templates HTML e não possui prefixo eco residual', function (): void {
    $root = dirname(__DIR__);
    $themeDir = $root . '/app/templates/zoo';

    $htmlFiles = ['layout.html', 'layout-basic.html', 'public.html', 'login.html', 'iframe.html'];
    foreach ($htmlFiles as $html) {
        $content = (string) file_get_contents($themeDir . '/' . $html);
        assertTrue(str_contains($content, 'css/zoo-tokens.css'), "{$html} deve incluir css/zoo-tokens.css");
        assertTrue(str_contains($content, 'css/zoo-adianti.css'), "{$html} deve incluir css/zoo-adianti.css");
        assertTrue(str_contains($content, 'css/zoo-layout.css'), "{$html} deve incluir css/zoo-layout.css");
        assertTrue(str_contains($content, 'data-bs-theme="light"'), "{$html} deve iniciar com data-bs-theme=light");
    }

    $cssFiles = ['css/zoo-tokens.css', 'css/zoo-adianti.css', 'css/zoo-layout.css'];
    foreach ($cssFiles as $css) {
        $content = (string) file_get_contents($themeDir . '/' . $css);
        assertTrue(!str_contains($content, '--eco-'), "{$css} não pode conter variável --eco-");
        assertTrue(!str_contains($content, '.eco-'), "{$css} não pode conter classe .eco-");
    }
});

test('tokens do tema seguem a identidade visual, com fontes locais', function (): void {
    $dir = dirname(__DIR__) . '/app/templates/zoo';
    $css = (string) file_get_contents($dir . '/css/zoo-tokens.css');
    [$claro, $escuro] = explode('[data-bs-theme="dark"]', $css, 2);
    foreach (['--zoo-canvas: #f5f1eb;', '--zoo-surface: #faf7f2;', '--zoo-brand-600: #16324a;', '--zoo-on-brand: #ffffff;',
        '--zoo-borda-campo: #3c849c;', '--zoo-destaque: #e59934;', '--zoo-menu: #16324a;', '--bs-link-color: #2d6e85;'] as $token) {
        assertTrue(str_contains($claro, $token), "Claro sem {$token}");
    }
    foreach (['--zoo-canvas: #0b1d2c;', '--zoo-surface: #132b3e;', '--zoo-brand-600: #c7d8e2;', '--zoo-on-brand: #0e2231;',
        '--zoo-menu: #0e2231;', '--bs-link-color: #c7d8e2;'] as $token) {
        assertTrue(str_contains($escuro, $token), "Escuro sem {$token}");
    }
    assertTrue(!str_contains($css, 'googleapis'), 'Fonte não pode vir do Google Fonts');
    preg_match_all('/url\(["\']?([^"\')]+)/', $css, $urls);
    assertTrue(count($urls[1]) >= 4, 'Tokens devem declarar as quatro fontes locais');
    foreach ($urls[1] as $url) {
        assertTrue(is_file($dir . '/css/' . $url), "Arquivo de fonte ausente: {$url}");
    }
});

test('componentes do tema não fixam cor nem texto abaixo de 14px', function (): void {
    foreach (['zoo-adianti.css', 'zoo-layout.css'] as $arquivo) {
        $css = (string) file_get_contents(dirname(__DIR__) . "/app/templates/zoo/css/{$arquivo}");
        assertSameValue(0, preg_match('/#[0-9a-f]{3,8}\b(?=[^{}]*;)|rgba?\(/i', $css), "{$arquivo} tem cor fora do token");
        preg_match_all('/font-size:\s*([\d.]+)(px|rem)/', $css, $m, PREG_SET_ORDER);
        foreach ($m as [$trecho, $valor, $unidade]) {
            assertTrue((float) $valor * ($unidade === 'rem' ? 16 : 1) >= 14, "{$arquivo}: {$trecho}");
        }
    }
});

test('painel se apresenta como Zooloo, só em português', function (): void {
    $root = dirname(__DIR__);
    $geral = (require $root . '/app/config/application.php')['general'];
    assertSameValue('Zooloo', $geral['title']);
    assertSameValue('0', $geral['multi_lang']);
    assertSameValue('pt', $geral['language']);
    assertSameValue('template', $geral['application'], 'chave das preferências salvas no navegador');

    $manifesto = json_decode((string) file_get_contents($root . '/manifest.json'), true);
    assertSameValue('Zooloo', $manifesto['name']);
    assertSameValue('Zooloo', $manifesto['short_name']);
});

test('ícones do menu: toda classe zi-* do menu.xml tem SVG e regra no CSS', function (): void {
    $root = dirname(__DIR__);
    $css = (string) file_get_contents($root . '/app/templates/zoo/css/zoo-adianti.css');
    preg_match_all('/fas:zi-([a-z-]+)/', (string) file_get_contents($root . '/menu.xml'), $m);
    assertTrue(count($m[1]) >= 9, 'Visão geral e os oito grupos usam ícone próprio');
    foreach (array_unique($m[1]) as $nome) {
        assertTrue(is_file($root . "/app/templates/zoo/img/icones/{$nome}.svg"), "SVG ausente: {$nome}");
        assertTrue(str_contains($css, "fa-zi-{$nome} {"), "CSS sem fa-zi-{$nome}");
    }
});
