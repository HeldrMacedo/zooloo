<?php

declare(strict_types=1);

use Adianti\Core\AdiantiTemplateParser;
use Adianti\Registry\TSession;

test('integração: AdiantiMenuBuilder e AdiantiTemplateParser renderizam tema zoo', function (): void {
    $root = dirname(__DIR__, 2);
    $prevPrograms = TSession::getValue('programs');

    try {
        TSession::setValue('programs', ['AreaList' => true, 'GerenteList' => true]);
        $menuHtml = AdiantiMenuBuilder::parse($root . '/menu.xml', 'zoo');

        assertTrue(is_string($menuHtml) && trim($menuHtml) !== '', 'Menu HTML do tema zoo não pode ser vazio');
        assertTrue(str_contains($menuHtml, 'id="side-menu"') || str_contains($menuHtml, "id='side-menu'"), 'Menu zoo deve conter id side-menu');
        assertTrue(str_contains($menuHtml, 'sidebar-nav'), 'Menu zoo deve conter classe sidebar-nav');

        $layout = (string) file_get_contents($root . '/app/templates/zoo/layout.html');
        $layout = str_replace('{MENU}', $menuHtml, $layout);
        $layout = str_replace('{MENUTOP}', '', $layout);
        $layout = str_replace('{MENUBOTTOM}', '', $layout);

        $parsed = AdiantiTemplateParser::parse($layout);
        assertTrue(str_contains($parsed, 'app/templates/zoo/css/zoo-tokens.css'), 'Template parseado deve apontar para app/templates/zoo/css/zoo-tokens.css');
        assertTrue(str_contains($parsed, 'app/templates/zoo/css/zoo-adianti.css'), 'Template parseado deve apontar para app/templates/zoo/css/zoo-adianti.css');
        assertTrue(str_contains($parsed, 'app/templates/zoo/css/zoo-layout.css'), 'Template parseado deve apontar para app/templates/zoo/css/zoo-layout.css');
        assertTrue(str_contains($parsed, 'AreaList'), 'Layout final deve conter item AreaList do menu');
    } finally {
        TSession::setValue('programs', $prevPrograms);
    }
});
