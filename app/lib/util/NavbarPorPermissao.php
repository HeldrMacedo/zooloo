<?php

/**
 * Esconde da barra superior os atalhos do template (mensagens, notificações, drive, contatos,
 * suporte, wiki, posts) que o usuário logado não pode abrir. Sem isso o ícone aparece para todos
 * (template.navbar em application.php) e o clique dá "Permission denied" (decisão D4: essas
 * telas ficaram só para o Master).
 */
class NavbarPorPermissao
{
    /** Opção de template.navbar => tela que ela abre. */
    public const TELAS = [
        'has_notifications' => 'SystemNotificationList',
        'has_messages'      => 'SystemMessageList',
        'has_docs'          => 'SystemDriveList',
        'has_contacts'      => 'SystemContactsList',
        'has_support_form'  => 'SystemSupportForm',
        'has_wiki'          => 'SystemWikiSearchList',
        'has_news'          => 'SystemPostFeedView',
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
