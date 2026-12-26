<?php

declare(strict_types=1);

/**
 * Parâmetros divididos em duas telas (plano 2026-11-29-perfis-master-admin-gerente, Fase 1b):
 * ParametrosForm (dados da banca, Master e Administrador) e ParametrosSistemaForm (o resto, só
 * Master). As duas gravam a mesma linha de cfg_parametros, cada uma só nas suas colunas.
 */

const PF_BANCA = [
    'nome_banca', 'cnpj', 'telefone', 'cidade', 'estado', 'site', 'email',
    'mensagem_01', 'mensagem_02', 'mensagem_03', 'mensagem_04', 'mensagem_05',
    'valor_milhar_brinde', 'qtde_num_mi', 'qtde_num_ci', 'qtde_num_mci',
];

const PF_SISTEMA = [
    'ativo_modalidade', 'ativo_bilhetinho', 'ativo_instantaneo', 'ativo_quininha', 'ativo_seninha',
    'ativo_lotinha', 'ativo_jb', 'limite_extracao', 'sena_inc_quina', 'sena_inc_quadra',
    'quina_inc_quadra', 'quina_inc_terno', 'ativo_milharpremiada', 'valor_milharpremiada',
    'valor_bilhetinho', 'coleta_data_inicio', 'dias_prazo_premio', 'app_versao_minima',
    'app_versao_atual', 'app_url_apk', 'modo_resultado_instantaneo',
];

/** POST válido da tela da banca. */
function pf_post_banca(array $campos = []): array
{
    return array_merge([
        'parametros_id' => '', 'nome_banca' => 'Banca Teste', 'cnpj' => '11.111.111/0001-11',
        'telefone' => '(11) 1111-1111', 'cidade' => 'Cidade', 'estado' => 'SP', 'site' => 'banca.test',
        'email' => 'banca@test', 'mensagem_01' => 'msg 1', 'mensagem_02' => '', 'mensagem_03' => '',
        'mensagem_04' => '', 'mensagem_05' => '', 'valor_milhar_brinde' => '10,00',
        'qtde_num_mi' => '5', 'qtde_num_ci' => '4', 'qtde_num_mci' => '6',
    ], $campos);
}

/** POST válido da tela do sistema. */
function pf_post_sistema(array $campos = []): array
{
    return array_merge([
        'parametros_id' => '', 'ativo_modalidade' => 'S', 'ativo_bilhetinho' => 'N', 'ativo_instantaneo' => 'N',
        'ativo_quininha' => 'S', 'ativo_seninha' => 'S', 'ativo_lotinha' => 'N', 'ativo_jb' => 'S',
        'limite_extracao' => 'N', 'sena_inc_quina' => 'S', 'sena_inc_quadra' => 'N', 'quina_inc_quadra' => 'S',
        'quina_inc_terno' => 'N', 'ativo_milharpremiada' => 'N', 'valor_milharpremiada' => '0,00',
        'valor_bilhetinho' => '2,00', 'coleta_data_inicio' => '01/11/2026', 'dias_prazo_premio' => '6',
        'app_versao_minima' => '3', 'app_versao_atual' => '5', 'app_url_apk' => 'https://x.test/app.apk',
        'modo_resultado_instantaneo' => 'N',
    ], $campos);
}

/** Envia o POST para a tela como o navegador faria e devolve o HTML/JS emitido. */
function pf_salvar(string $classe, array $post): string
{
    $postAntes = $_POST;
    $_POST = $post;
    ob_start();
    try {
        (new $classe())->onSave($post);
    } finally {
        $saida = (string) ob_get_clean();
        $_POST = $postAntes;
    }
    return $saida;
}

function pf_form(string $classe)
{
    ob_start();
    try {
        $page = new $classe();
        return (new ReflectionProperty($classe, 'form'))->getValue($page);
    } finally {
        ob_end_clean();
    }
}

/** @return array<int, array> todas as linhas de cfg_parametros */
function pf_linhas(): array
{
    return fx_pdo()->query('SELECT * FROM cfg_parametros ORDER BY parametros_id')->fetchAll(PDO::FETCH_ASSOC);
}

/** Roda $fn com cfg_parametros vazia e devolve a tabela ao estado original. */
function pf_com_tabela_vazia(callable $fn): void
{
    $pdo = fx_pdo();
    $antes = pf_linhas();
    $pdo->exec('DELETE FROM cfg_parametros');
    try {
        $fn($pdo);
    } finally {
        $pdo->exec('DELETE FROM cfg_parametros');
        foreach ($antes as $linha) {
            $cols = array_keys($linha);
            $st = $pdo->prepare('INSERT INTO cfg_parametros (' . implode(',', $cols) . ') VALUES ('
                . implode(',', array_map(fn ($c) => ':' . $c, $cols)) . ')');
            $st->execute(array_combine(array_map(fn ($c) => ':' . $c, $cols), array_values($linha)));
        }
    }
}

test('parâmetros: cada tela só tem os seus campos', function () {
    $banca = pf_form('ParametrosForm');
    $sistema = pf_form('ParametrosSistemaForm');
    foreach (PF_BANCA as $c) {
        assertTrue($banca->getField($c) !== null, "ParametrosForm sem {$c}");
        assertTrue($sistema->getField($c) === null, "ParametrosSistemaForm não pode ter {$c}");
    }
    foreach (PF_SISTEMA as $c) {
        assertTrue($sistema->getField($c) !== null, "ParametrosSistemaForm sem {$c}");
        assertTrue($banca->getField($c) === null, "ParametrosForm não pode ter {$c}");
    }
    assertSameValue(PF_BANCA, ParametrosForm::CAMPOS);
    assertSameValue(PF_SISTEMA, ParametrosSistemaForm::CAMPOS);
});

test('parâmetros: toda coluna do model está em exatamente uma tela', function () {
    $atributos = array_values((new Parametros())->getAttributes());
    sort($atributos);
    $telas = array_merge(PF_BANCA, PF_SISTEMA);
    sort($telas);
    assertSameValue($atributos, $telas);
});

test('parâmetros: títulos das telas', function () {
    $raiz = dirname(__DIR__, 2) . '/app/control/parametros/';
    assertContainsText("setFormTitle('Parâmetros')", (string) file_get_contents($raiz . 'ParametrosForm.php'));
    assertContainsText("setFormTitle('Parâmetros do Sistema')", (string) file_get_contents($raiz . 'ParametrosSistemaForm.php'));
});

test('parâmetros: banca cria a linha; sistema completa sem criar outra', function () {
    pf_com_tabela_vazia(function () {
        assertContainsText('Registro salvo', pf_salvar('ParametrosForm', pf_post_banca()));
        assertSameValue(1, count(pf_linhas()));
        assertContainsText('Registro salvo', pf_salvar('ParametrosSistemaForm', pf_post_sistema()));
        $linhas = pf_linhas();
        assertSameValue(1, count($linhas));
        assertSameValue('Banca Teste', $linhas[0]['nome_banca']);
        assertSameValue(5, (int) $linhas[0]['app_versao_atual']);
        assertSameValue('2026-11-01', $linhas[0]['coleta_data_inicio']);
        // Segundo salvamento da banca (sem id no POST) atualiza a mesma linha.
        assertContainsText('Registro salvo', pf_salvar('ParametrosForm', pf_post_banca(['nome_banca' => 'Banca 2'])));
        assertSameValue(1, count(pf_linhas()));
        assertSameValue('Banca 2', pf_linhas()[0]['nome_banca']);
    });
});

test('parâmetros: salvar a banca não muda coluna do sistema, nem com POST forjado', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        pf_salvar('ParametrosSistemaForm', pf_post_sistema());
        $antes = pf_linhas()[0];
        $forjado = pf_post_banca([
            'nome_banca' => 'Banca Nova', 'ativo_jb' => 'N', 'app_versao_minima' => '99',
            'dias_prazo_premio' => '999', 'valor_bilhetinho' => '50,00',
        ]);
        assertContainsText('Registro salvo', pf_salvar('ParametrosForm', $forjado));
        $depois = pf_linhas()[0];
        assertSameValue('Banca Nova', $depois['nome_banca']);
        foreach (PF_SISTEMA as $c) {
            assertSameValue($antes[$c], $depois[$c], "coluna {$c} mudou ao salvar a banca");
        }
    });
});

test('parâmetros: salvar o sistema não muda coluna da banca, nem com POST forjado', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        $antes = pf_linhas()[0];
        $forjado = pf_post_sistema(['nome_banca' => 'Hackeada', 'qtde_num_mi' => '9', 'mensagem_01' => 'x']);
        assertContainsText('Registro salvo', pf_salvar('ParametrosSistemaForm', $forjado));
        $depois = pf_linhas()[0];
        foreach (PF_BANCA as $c) {
            assertSameValue($antes[$c], $depois[$c], "coluna {$c} mudou ao salvar o sistema");
        }
    });
});

test('parâmetros: id forjado no POST não cria nem grava outra linha', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        $id = (int) pf_linhas()[0]['parametros_id'];
        pf_salvar('ParametrosForm', pf_post_banca(['parametros_id' => (string) ($id + 50), 'nome_banca' => 'Outra']));
        pf_salvar('ParametrosSistemaForm', pf_post_sistema(['parametros_id' => (string) ($id + 51)]));
        $linhas = pf_linhas();
        assertSameValue(1, count($linhas));
        assertSameValue($id, (int) $linhas[0]['parametros_id']);
    });
});

test('parâmetros: validações de quantidade ficam na tela da banca', function () {
    pf_com_tabela_vazia(function () {
        assertContainsText('Campo milhar não pode ser menor que 4', pf_salvar('ParametrosForm', pf_post_banca(['qtde_num_mi' => '3'])));
        assertContainsText('Campo centena não pode ser menor que 3', pf_salvar('ParametrosForm', pf_post_banca(['qtde_num_ci' => '11'])));
        assertContainsText('Campo milhar centena não pode ser menor que 4', pf_salvar('ParametrosForm', pf_post_banca(['qtde_num_mci' => '2'])));
        assertSameValue(0, count(pf_linhas()));
    });
});

test('parâmetros: validações de versão e prazo ficam na tela do sistema', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        $antes = pf_linhas()[0];
        assertContainsText('A versão mínima do app não pode ser maior que a versão atual',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['app_versao_minima' => '9', 'app_versao_atual' => '5'])));
        assertContainsText('Versão mínima do app deve ser numérico',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['app_versao_minima' => '1.2'])));
        assertContainsText('prazo para pagar prêmio',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['dias_prazo_premio' => '0'])));
        assertSameValue($antes, pf_linhas()[0]);

        // Versão vazia grava NULL (sem bloqueio).
        assertContainsText('Registro salvo',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['app_versao_minima' => '', 'app_url_apk' => ''])));
        assertSameValue(null, pf_linhas()[0]['app_versao_minima']);
        assertSameValue(null, pf_linhas()[0]['app_url_apk']);
    });
});

test('B60: versão do app aceita espaços em volta e só dígitos de 1 a 2147483647', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        $versoes = fn () => array_map(fn ($c) => pf_linhas()[0][$c], ['app_versao_minima', 'app_versao_atual']);
        $salvar = fn (string $minima, string $atual) => pf_salvar('ParametrosSistemaForm',
            pf_post_sistema(['app_versao_minima' => $minima, 'app_versao_atual' => $atual]));

        assertContainsText('Registro salvo', $salvar(' 123 ', "\t124 "));
        assertSameValue([123, 124], array_map('intval', $versoes()));
        assertContainsText('Registro salvo', $salvar('2147483647', '2147483647'));
        assertSameValue([2147483647, 2147483647], array_map('intval', $versoes()));
        assertContainsText('Registro salvo', $salvar('   ', ''));
        assertSameValue([null, null], $versoes());

        foreach (['0', '000', '-1', '+1', '1 2', '1.2', '2147483648', '99999999999999999999'] as $invalida) {
            foreach ([['Versão mínima do app', $invalida, ''], ['Versão atual do app', '', $invalida]] as [$rotulo, $minima, $atual]) {
                $saida = $salvar($minima, $atual);
                assertContainsText("O campo {$rotulo} deve ser numérico, de 1 a 2147483647.", $saida, "valor {$invalida}");
                assertTrue(!str_contains($saida, 'SQLSTATE'), "erro bruto com {$invalida}");
                assertSameValue([null, null], $versoes(), "gravou {$invalida}");
            }
        }
    });
});

test('parâmetros: tela do sistema sem linha da banca avisa e não cria', function () {
    pf_com_tabela_vazia(function () {
        assertContainsText('Cadastre os Parâmetros primeiro', pf_salvar('ParametrosSistemaForm', pf_post_sistema()));
        assertSameValue(0, count(pf_linhas()));

        ob_start();
        try {
            (new ParametrosSistemaForm())->onEdit([]);
        } finally {
            $saida = (string) ob_get_clean();
        }
        assertContainsText('Cadastre os Parâmetros primeiro', $saida);
    });
});

test('parâmetros: tela do sistema carrega a linha existente no onEdit', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        pf_salvar('ParametrosSistemaForm', pf_post_sistema());
        ob_start();
        try {
            $page = new ParametrosSistemaForm();
            $page->onEdit([]);
            $form = (new ReflectionProperty(ParametrosSistemaForm::class, 'form'))->getValue($page);
        } finally {
            ob_end_clean();
        }
        assertSameValue('5', (string) $form->getField('app_versao_atual')->getValue());
        assertSameValue('S', (string) $form->getField('ativo_quininha')->getValue());
    });
});

test('parâmetros: modo do resultado instantâneo grava N, C ou A e recusa outro', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        assertContainsText('Registro salvo',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['ativo_instantaneo' => 'S', 'modo_resultado_instantaneo' => 'A'])));
        assertSameValue('A', pf_linhas()[0]['modo_resultado_instantaneo']);

        $antes = pf_linhas()[0];
        assertContainsText('Resultado do instantâneo inválido',
            pf_salvar('ParametrosSistemaForm', pf_post_sistema(['modo_resultado_instantaneo' => 'X'])));
        assertSameValue($antes, pf_linhas()[0]);
    });
});

test('parâmetros: campo do modo só aparece com o instantâneo ligado', function () {
    $saida = function (array $param): string {
        ob_start();
        try {
            ParametrosSistemaForm::onChangeInstantaneo($param);
        } finally {
            return (string) ob_get_clean();
        }
    };
    assertContainsText("tform_show_field('form_parametros_sistema', 'modo_resultado_instantaneo'",
        $saida(['ativo_instantaneo' => 'S']));
    assertContainsText("tform_hide_field('form_parametros_sistema', 'modo_resultado_instantaneo'",
        $saida(['ativo_instantaneo' => 'N']));
    assertContainsText("tform_hide_field('form_parametros_sistema', 'modo_resultado_instantaneo'",
        $saida([]));
});

test('parâmetros: onEdit esconde o modo quando o instantâneo está desligado', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        pf_salvar('ParametrosSistemaForm', pf_post_sistema(['ativo_instantaneo' => 'N']));
        ob_start();
        try {
            (new ParametrosSistemaForm())->onEdit([]);
        } finally {
            $saida = (string) ob_get_clean();
        }
        assertContainsText("tform_hide_field('form_parametros_sistema', 'modo_resultado_instantaneo'", $saida);
    });
});

test('parâmetros: combo do modo não tem opção vazia (escondido, ela travaria o salvar)', function () {
    pf_com_tabela_vazia(function () {
        pf_salvar('ParametrosForm', pf_post_banca());
        $form = new ParametrosSistemaForm();
        ob_start();
        try {
            $form->onEdit([]);
            $form->show();
        } finally {
            $html = (string) ob_get_clean();
        }
        assertSameValue(1, preg_match('/<select[^>]*name="modo_resultado_instantaneo".*?<\/select>/s', $html, $select));
        assertSameValue(3, preg_match_all('/<option\b/', $select[0]));
    });
});
