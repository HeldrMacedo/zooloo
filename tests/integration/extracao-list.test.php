<?php

declare(strict_types=1);

use Adianti\Registry\TSession;

test('extracaoList: lista apenas extrações com filtro_banca = 1', function () {
    $pdo = fx_pdo();
    $prefixo = 'TESTE-EXTLIST-' . uniqid();
    $ids = [];

    try {
        foreach ([1, 2, 3, 4] as $banca) {
            $ids[$banca] = fx_criar_extracao($pdo, [
                'filtro_banca' => $banca,
                'descricao'    => "{$prefixo}-BANCA-{$banca}",
            ]);
        }

        TSession::setValue('Extracao_filter_data', null);
        TSession::setValue('ExtracaoList_filter_data', null);
        TSession::setValue('ExtracaoList_limit', 1000);
        TSession::setValue('Extracao_filter_0', null);
        TSession::setValue('Extracao_filter_1', null);

        $page = new ExtracaoList();
        $objects = $page->onReload();

        $retornados = array_map(fn ($o) => (int) $o->extracao_id, $objects ?: []);
        assertTrue(in_array($ids[1], $retornados, true), 'extração com filtro_banca = 1 deveria ser listada');

        foreach ([2, 3, 4] as $banca) {
            assertTrue(!in_array($ids[$banca], $retornados, true), "extração com filtro_banca = {$banca} não deveria ser listada");
        }
    } finally {
        TSession::setValue('ExtracaoList_limit', null);
        foreach ($ids as $id) {
            fx_limpar_extracao($pdo, $id);
        }
    }
});

/** POST do ExtracaoForm como o navegador envia. */
function ef_post(array $campos = []): array
{
    return array_merge([
        'extracao_id'          => '',
        'descricao'            => 'TESTE-EXTFORM-' . uniqid(),
        'descricao_mobile'     => 'TESTE',
        'hora_limite'          => '10:00',
        'premiacao_maxima'     => '5',
        'dia_sorteio_inicial'  => date('d/m/Y'),
        'calculo_id'           => '1',
        'semanas'              => ['segunda'],
        'ativo'                => 'S',
        'extracao_instantanea' => 'N',
    ], $campos);
}

function ef_salvar(array $post): string
{
    $postAntes = $_POST;
    $_POST = $post;
    ob_start();
    try {
        (new ExtracaoForm())->onSave($post);
    } finally {
        $saida = (string) ob_get_clean();
        $_POST = $postAntes;
    }
    return $saida;
}

/**
 * Roda $fn($pdo) sem extração instantânea no banco (a que existir sai do caminho e volta no
 * fim) e apaga as extrações com descrição TESTE-EXTFORM criadas.
 */
function ef_sem_instantanea(callable $fn): void
{
    $pdo = fx_pdo();
    $existente = (int) $pdo->query("SELECT MIN(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S'")->fetchColumn();
    if ($existente) {
        $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'N' WHERE extracao_id = {$existente}");
    }
    try {
        $fn($pdo);
    } finally {
        foreach ($pdo->query("SELECT extracao_id FROM cad_extracao WHERE descricao LIKE 'TESTE-EXTFORM-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            fx_limpar_extracao($pdo, (int) $id);
        }
        if ($existente) {
            $pdo->exec("UPDATE cad_extracao SET extracao_instantanea = 'S' WHERE extracao_id = {$existente}");
        }
    }
}

function ef_extracao(PDO $pdo, string $descricao): ?array
{
    $st = $pdo->prepare('SELECT * FROM cad_extracao WHERE descricao = ?');
    $st->execute([$descricao]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

test('extracaoForm: extração instantânea grava com os valores do legado e sem sorteio aberto', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $post = ef_post(['extracao_instantanea' => 'S', 'hora_limite' => '08:00', 'premiacao_maxima' => '3',
                         'semanas' => ['terca']]);
        $saida = ef_salvar($post);
        assertContainsText('Extração salva com sucesso!', $saida);
        $e = ef_extracao($pdo, $post['descricao']);
        assertTrue($e !== null, 'extração não gravada');
        assertSameValue('S', $e['extracao_instantanea']);
        assertSameValue('23:59:00', $e['hora_limite']);
        assertSameValue(10, (int) $e['premiacao_maxima']);
        assertSameValue(1, (int) $e['filtro_banca']);
        assertSameValue('N', $e['gerar_restante']);
        foreach (['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'] as $dia) {
            assertSameValue('S', $e[$dia], $dia);
        }
        $abertos = (int) $pdo->query("SELECT COUNT(*) FROM mov_sorteio WHERE extracao_id = {$e['extracao_id']}")->fetchColumn();
        assertSameValue(0, $abertos);
    });
});

test('extracaoForm: segunda extração instantânea é recusada', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $primeira = ef_post(['extracao_instantanea' => 'S']);
        ef_salvar($primeira);
        $segunda = ef_post(['extracao_instantanea' => 'S']);
        $saida = ef_salvar($segunda);
        assertContainsText('Já existe uma extração instantânea: ' . $primeira['descricao'] . '.', $saida);
        assertSameValue(null, ef_extracao($pdo, $segunda['descricao']));
    });
});

test('extracaoForm: a edição não liga nem desliga a extração instantânea', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $normal = ef_post();
        ef_salvar($normal);
        $e = ef_extracao($pdo, $normal['descricao']);
        $saida = ef_salvar(ef_post(['extracao_id' => (string) $e['extracao_id'], 'descricao' => $normal['descricao'],
                                    'extracao_instantanea' => 'S']));
        assertContainsText('Extração salva com sucesso!', $saida);
        assertSameValue('N', ef_extracao($pdo, $normal['descricao'])['extracao_instantanea']);

        $inst = ef_post(['extracao_instantanea' => 'S']);
        ef_salvar($inst);
        $i = ef_extracao($pdo, $inst['descricao']);
        ef_salvar(ef_post(['extracao_id' => (string) $i['extracao_id'], 'descricao' => $inst['descricao'],
                           'extracao_instantanea' => 'N', 'hora_limite' => '09:00']));
        $depois = ef_extracao($pdo, $inst['descricao']);
        assertSameValue('S', $depois['extracao_instantanea']);
        assertSameValue('23:59:00', $depois['hora_limite']);
    });
});

const EF_TODOS_DIAS = ['segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado', 'domingo'];

test('extracaoForm: Número do Último Sorteio na criação numera o primeiro sorteio; a edição não muda', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $post = ef_post(['ultimo_sorteio_numero' => '120', 'semanas' => EF_TODOS_DIAS, 'hora_limite' => '23:59']);
        assertContainsText('Extração salva com sucesso!', ef_salvar($post));
        $e = ef_extracao($pdo, $post['descricao']);
        $primeiro = $pdo->query("SELECT MIN(sorteio_numero) FROM mov_sorteio WHERE extracao_id = {$e['extracao_id']}")->fetchColumn();
        assertSameValue(121, (int) $primeiro);

        ef_salvar(ef_post(['extracao_id' => (string) $e['extracao_id'], 'descricao' => $post['descricao'],
                           'ultimo_sorteio_numero' => '5', 'semanas' => EF_TODOS_DIAS, 'hora_limite' => '23:59']));
        assertTrue((int) ef_extracao($pdo, $post['descricao'])['ultimo_sorteio_numero'] >= 120, 'edição não troca o número');
    });
});

test('extracaoForm: abreviação com mais de 6 caracteres é recusada', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $post = ef_post(['descricao_mobile' => 'ABCDEFG']);
        assertContainsText('Abreviação com no máximo 6 caracteres.', ef_salvar($post));
        assertSameValue(null, ef_extracao($pdo, $post['descricao']));
    });
});

test('extracaoForm: ativa sem nenhum dia avisa que ficará inativa', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $post = ef_post(['semanas' => []]);
        assertContainsText('A extração ficará inativa: marque ao menos um dia.', ef_salvar($post));
        assertSameValue('N', ef_extracao($pdo, $post['descricao'])['ativo']);
        assertTrue(!str_contains(ef_salvar(ef_post()), 'ficará inativa'), 'com dia marcado não avisa');
    });
});

test('B17: extração sem cálculo ou com cálculo inexistente é recusada com mensagem, na criação e na edição', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        foreach (['', '999999', '1abc', '99999999999999999999', ['1']] as $calculo) {
            $post = ef_post(['calculo_id' => $calculo]);
            $calculo = json_encode($calculo);
            $saida = ef_salvar($post);
            assertContainsText('Escolha um Cálculo Sorteio válido.', $saida, "cálculo {$calculo}");
            assertTrue(!str_contains($saida, 'SQLSTATE'), "erro bruto com {$calculo}");
            assertSameValue(null, ef_extracao($pdo, $post['descricao']));
        }

        $post = ef_post();
        assertContainsText('Extração salva com sucesso!', ef_salvar($post));
        $e = ef_extracao($pdo, $post['descricao']);
        assertSameValue(1, (int) $e['calculo_id']);
        assertContainsText('Escolha um Cálculo Sorteio válido.',
            ef_salvar(ef_post(['extracao_id' => (string) $e['extracao_id'], 'descricao' => $post['descricao'],
                               'premiacao_maxima' => '7', 'calculo_id' => ''])));
        assertSameValue($e, ef_extracao($pdo, $post['descricao']), 'edição recusada não grava');
    });
});

test('B17: extração nova abre com o cálculo 1; a edição mostra o gravado', function () {
    ef_sem_instantanea(function (PDO $pdo) {
        $calculo = function (?array $param): string {
            ob_start();
            try {
                $page = new ExtracaoForm();
                $page->onEdit($param);
                return (string) (new ReflectionProperty(ExtracaoForm::class, 'form'))->getValue($page)->getField('calculo_id')->getValue();
            } finally {
                ob_end_clean();
            }
        };
        assertSameValue('1', $calculo([]));

        $outro = (int) $pdo->query('SELECT MAX(calculo_id) + 1 FROM int_calculo_sorteio')->fetchColumn();
        $pdo->exec("INSERT INTO int_calculo_sorteio (calculo_id, descricao) VALUES ({$outro}, 'TESTE-EXTFORM')");
        try {
            $post = ef_post(['calculo_id' => (string) $outro]);
            assertContainsText('Extração salva com sucesso!', ef_salvar($post));
            $id = (int) ef_extracao($pdo, $post['descricao'])['extracao_id'];
            assertSameValue((string) $outro, $calculo(['key' => $id]));
        } finally {
            if (isset($id)) {
                fx_limpar_extracao($pdo, $id);
            }
            $pdo->exec("DELETE FROM int_calculo_sorteio WHERE calculo_id = {$outro}");
        }
    });
});
