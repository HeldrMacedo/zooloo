<?php

/**
 * Esconde da barra superior o atalho de notificações quando o usuário logado não pode abrir a
 * tela. Sem isso o ícone aparece para todos (template.navbar em application.php) e o clique dá
 * "Permission denied" (decisão D4: a tela ficou só para o Master).
 */
class NavbarPorPermissao
{
    /** Opção de template.navbar => tela que ela abre. */
    public const TELAS = [
        'has_notifications' => 'SystemNotificationList',
    ];

    public static function aplicar(): void
    {
        $ini = AdiantiApplicationConfig::get();
        foreach (self::TELAS as $opcao => $classe) {
            if (($ini['template']['navbar'][$opcao] ?? '0') === '1' && !SystemPermission::checkPermission($classe)) {
                $ini['template']['navbar'][$opcao] = '0';
            }
        }
        AdiantiApplicationConfig::load($ini);
    }
}
