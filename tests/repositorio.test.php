<?php

declare(strict_types=1);

/**
 * Sobras do template Adianti e skills dos agentes.
 * Plano: docs/exec-plans/completed/2026-12-22-dt-repositorio.md (B45, B49)
 */

test('conexões: toda conexão citada no código tem config em app/config', function () {
    $raiz = dirname(__DIR__);
    $citadas = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/app', FilesystemIterator::SKIP_DOTS)) as $arquivo) {
        if ($arquivo->getExtension() !== 'php') {
            continue;
        }
        preg_match_all(
            '/(?:(?:TTransaction|TConnection)::(?:open|openFake|getDatabaseInfo)\(|setDatabase\(|findInTransaction\(|new TDB\w+\([^,()]+,)\s*[\'"]([^\'"]+)[\'"]/',
            (string) file_get_contents($arquivo->getPathname()),
            $m
        );
        foreach ($m[1] as $conexao) {
            $citadas[$conexao] = substr($arquivo->getPathname(), strlen($raiz) + 1);
        }
    }
    assertTrue(isset($citadas['permission']), 'a varredura encontra as conexões');
    foreach ($citadas as $conexao => $onde) {
        assertTrue(is_file("{$raiz}/app/config/{$conexao}.php"), "{$onde} abre a conexão {$conexao}, sem config");
    }
});

test('conexões: nenhuma config aponta para banco do template (SQLite)', function () {
    foreach (glob(dirname(__DIR__) . '/app/config/*.php') ?: [] as $config) {
        $fonte = (string) file_get_contents($config);
        assertTrue(!preg_match('/[\'"]sqlite[\'"]|unit_database/', $fonte), basename($config) . ' é sobra do template');
    }
});

/** @return array<string, string> caminho relativo => hash do conteúdo, por skill */
function repo_skills(string $dir): array
{
    $hashes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $arquivo) {
        $rel = str_replace('\\', '/', substr($arquivo->getPathname(), strlen($dir) + 1));
        if (strpos($rel, '__pycache__') === false) {
            $hashes[$rel] = (string) md5_file($arquivo->getPathname());
        }
    }
    ksort($hashes);
    return $hashes;
}

test('skills: .claude/skills é cópia de .agents/skills (fonte)', function () {
    $fonte = repo_skills(dirname(__DIR__) . '/.agents/skills');
    // executar-task é comando só do Claude Code: pede a revisão ao Codex.
    $copia = array_filter(
        repo_skills(dirname(__DIR__) . '/.claude/skills'),
        fn (string $rel) => strpos($rel, 'executar-task/') !== 0,
        ARRAY_FILTER_USE_KEY
    );
    assertTrue(isset($fonte['adianti-expert/SKILL.md']), 'adianti-expert está na fonte');
    $diferentes = array_keys(array_diff_assoc($fonte, $copia) + array_diff_assoc($copia, $fonte));
    assertSameValue([], $diferentes, 'edite em .agents/skills e rode: cp -r .agents/skills/. .claude/skills/ (apague da cópia o que saiu da fonte)');
});
