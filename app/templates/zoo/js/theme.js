Template.start = function() {
    $("#sidebar-toggle").click(function() {
        $("#sidebar").toggleClass("collapsed");
    });

    $('#side-menu a[generator="adianti"]').click(function(el) {
        $('#side-menu a[generator="adianti"]').removeClass('active');
        $(el.target).closest('a').addClass('active');

        if ($(window).width() < 767) {
            $("#sidebar").addClass("collapsed");
        }
    });

    if (Template.navbarOptions['has_main_mode_switch'] == '1') {
        Template.setGlobalTheme(Template.getGlobalTheme());
    }

    $(window).resize(__adianti_debounce(function() {
        if (Template.width !== $(window).width()) {
            Template.adjustMenu();
        }
        Template.width = $(window).width();
    }, 100));

    Template.adjustMenu();
    Template.width = $(window).width();
    Template.markCurrentMenuItem();

    // compatibility for jquery-ui with new BS5
    var bootstrapButton = $.fn.button.noConflict();
    $.fn.bootstrapBtn = bootstrapButton;

    // customize edit in line colors
    $.fn.editInPlace.defaults['bg_over'] = 'var(--zoo-slate-50)';
};

Template.adjustMenu = function() {
    if ($(window).width() > 767) {
        $("#sidebar").removeClass("collapsed");
    } else {
        $("#sidebar").addClass("collapsed");
    }
};

Template.setGlobalTheme = function(theme) {
    document.documentElement.setAttribute('data-bs-theme', theme);
    $('#has_main_mode_switch').attr('aria-checked', theme == 'dark');
};

Template.toggleGlobalTheme = function() {
    let next = (document.documentElement.getAttribute('data-bs-theme') == 'dark') ? 'light' : 'dark';

    Template.setGlobalTheme(next);
    localStorage.setItem((Adianti.applicationName || '') + ".bs-theme", next);
};

Template.getGlobalTheme = function() {
    let appname = Adianti.applicationName || '';
    let saved = localStorage.getItem(appname + ".bs-theme");
    return (saved !== null) ? saved : (document.documentElement.getAttribute('data-bs-theme') || 'light');
};

// Marca no menu a tela aberta direto pela URL e abre o grupo dela
Template.markCurrentMenuItem = function() {
    let atual = new URLSearchParams(window.location.search).get('class');
    let link = $('#side-menu a[generator="adianti"]').filter(function() {
        return atual && new URLSearchParams(this.search).get('class') == atual;
    }).first();

    link.addClass('active').parents('.sidebar-dropdown').addClass('show')
        .prev('a.sidebar-link').removeClass('collapsed').attr('aria-expanded', 'true');
};

Template.setNavbarOptions = function(options) {
    Template.navbarOptions = options;

    if ((options['has_program_search'] == '1') && ($("#navbar-wrapper").length > 0) && ($('html').data('public') !== 'yes')) {
        $.get("engine.php?class=SearchBox", function(data) {
            $("#navbar-wrapper").append(data);
        });
    }

    if (options['has_notifications'] == '1') {
        $('#has_notifications').css('display', 'inline-block');
    }

    if (options['has_main_mode_switch'] == '1') {
        $('#has_main_mode_switch').css('display', 'inline-flex');
    }
};

Template.setThemeOptions = function(options) {
    Template.themeOptions = options;

    if (options['main_mode']) {
        let appname = Adianti.applicationName || '';
        if (localStorage.getItem(appname + ".bs-theme") == null || Template.navbarOptions['has_main_mode_switch'] == '0') {
            Template.setGlobalTheme(options['main_mode']);
        }
    }
};

Template.setDialogOptions = function(options) {
    Template.dialogOptions = options;

    if (options['use_swal'] == '1') {
        window.__adianti_dialog_std = __adianti_dialog;

        window.__adianti_dialog = function(options) {
            setTimeout(function() {
                if ($('.swal2-container').length == 0) {
                    Swal.fire({
                        title: options.title,
                        html: options.message,
                        icon: options.type,
                        allowEscapeKey: true,
                        allowOutsideClick: true
                    }).then((result) => {
                        if (result.isConfirmed || typeof (result.dismiss !== 'undefined')) {
                            if (typeof options.callback != 'undefined') {
                                options.callback();
                            }
                        }
                    });
                } else {
                    window.__adianti_dialog_std(options);
                }
            }, 100);
        };

        window.__adianti_message = function(title, message, callback) {
            __adianti_dialog({ type: 'success', title: title, message: message, callback: callback });
        };

        window.__adianti_question = function(title, message, callback_yes, callback_no, label_yes, label_no) {
            setTimeout(function() {
                Swal.fire({
                    title: title,
                    html: message,
                    icon: 'question',
                    showDenyButton: true,
                    confirmButtonText: label_yes,
                    denyButtonText: label_no
                }).then((result) => {
                    if (result.isConfirmed) {
                        if (typeof callback_yes != 'undefined') {
                            callback_yes();
                        }
                    } else if (result.isDenied) {
                        if (typeof callback_no != 'undefined') {
                            callback_no();
                        }
                    }
                });
            }, 100);
        };
    }
};

Template.configure = function(options, context = 'main') {
    Template.options = options;
    if (context !== 'login') {
        Template.setNavbarOptions(options['navbar'] ?? {});
        Template.setThemeOptions(options['theme'] ?? {});
    } else {
        Template.navbarOptions = {};
        Template.themeOptions = {};
    }

    Template.setDialogOptions(options['dialogs'] ?? {});
};

Template.getConfigureOptions = function() {
    return Template.options;
};
