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
    assertSameValue('light', $config['template']['theme']['menu_mode'] ?? null, 'menu_mode padrão deve ser light');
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

    $tokens = (string) file_get_contents($themeDir . '/css/zoo-tokens.css');
    assertTrue(str_contains($tokens, '--zoo-brand-600: #0066ff;'), 'zoo-tokens.css deve definir --zoo-brand-600');
    assertTrue(str_contains($tokens, '--zoo-canvas: #f4f6fb;'), 'zoo-tokens.css deve definir --zoo-canvas');
});
