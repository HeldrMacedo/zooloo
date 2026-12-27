<?php

/**
 * Formato do palpite do Jogo do Bicho comum, pela sigla e pelo `int_jogo.tamanho_max`. A trigger
 * `func_trg_mv_jb_sorteio_atualiza_palpites` aceita qualquer texto e recorta pelo tamanho; aqui fica
 * a regra. O app (`../app-zooloo/utils/palpiteRegras.ts`) espelha esta classe só para UX.
 * Plano: docs/exec-plans/completed/2026-12-07-app-venda-validacoes.md.
 */
final class PalpiteJb
{
    /** Siglas de tamanho fixo: exatamente `tamanho_max` dígitos. */
    private const FIXAS = ['M', 'C', 'D', 'MC', 'MCD', 'CD', 'MB', 'MBP'];

    /** Invertidas: a trigger permuta 4 (milhar) ou 3 (centena) dígitos; o palpite vai até `tamanho_max`. */
    private const MIN_INVERTIDA = ['MI' => 4, 'CI' => 3, 'MCI' => 4];

    /** Sem apuração no sorteio (BIL inativo; PS sem sufixo e DDCOMB sem ramo na trigger). */
    private const NAO_SUPORTADAS = ['BIL', 'PS', 'DDCOMB'];

    /** Dígitos de cada modalidade base dos jogos compostos. */
    private const TAMANHO_COMPONENTE = ['M' => 4, 'C' => 3, 'D' => 2];

    /**
     * Palpites validados e sem espaços nas pontas, na ordem recebida. Lança BusinessException
     * "<motivo>: <palpite>" na primeira regra violada.
     *
     * @return string[]
     */
    public static function validar(string $sigla, int $tamanhoMax, array $palpites): array
    {
        $sigla = strtoupper(trim($sigla));
        $regra = self::regra($sigla, $tamanhoMax);
        if ($regra === null) {
            throw new BusinessException('Modalidade não disponível');
        }
        $vistos = [];
        foreach ($palpites as $p) {
            $p = is_scalar($p) ? trim((string) $p) : '';
            $erro = $regra($p);
            if ($erro !== null) {
                throw new BusinessException("{$erro}: {$p}");
            }
            if (isset($vistos[$p])) {
                throw new BusinessException("Palpite repetido: {$p}");
            }
            $vistos[$p] = true;
        }
        // array_keys devolve "1234" como int: volta para texto.
        return array_map('strval', array_keys($vistos));
    }

    /**
     * Duque, terno e passe apurados em mais de um prêmio têm janela fixa: do 1º ao N do sufixo `1/N` da sigla,
     * ou ao 5º sem sufixo. Fora dela a trigger de apuração pode nunca premiar.
     */
    public static function validarJanela(string $sigla, int $qtdColocacaoPremio, int $inicial, int $final): void
    {
        if ($qtdColocacaoPremio <= 1) {
            return;
        }
        $fim = preg_match('#1/(\d+)$#', trim($sigla), $m) ? (int) $m[1] : 5;
        if ($inicial !== 1 || $final !== $fim) {
            throw new BusinessException("Colocação inválida: esta modalidade vale do 1º ao {$fim}º.");
        }
    }

    /**
     * Se um `cfg_palpite_cotado` (`$alvo`, da modalidade `$componente`) vale para o palpite, como a
     * trigger o aplica: na simples, o mesmo texto; em MC/MCD/CD, o fim do palpite; em MI/CI/MCI,
     * um arranjo dos dígitos do palpite.
     */
    public static function casaCotado(string $sigla, string $palpite, string $componente, string $alvo): bool
    {
        $sigla = strtoupper(trim($sigla));
        $componente = strtoupper(trim($componente));
        if ($componente === $sigla) {
            return $alvo === $palpite;
        }
        $tamanho = self::TAMANHO_COMPONENTE[$componente] ?? 0;
        if ($tamanho === 0 || strlen($alvo) !== $tamanho) {
            return false;
        }
        if (isset(self::MIN_INVERTIDA[$sigla])) {
            // Cada dígito do alvo usa um dígito do palpite (ex.: 1123 contém 2113, não 2223).
            $disponiveis = count_chars($palpite, 1);
            foreach (count_chars($alvo, 1) as $byte => $n) {
                if (($disponiveis[$byte] ?? 0) < $n) {
                    return false;
                }
            }
            return true;
        }
        return substr($palpite, -$tamanho) === $alvo;
    }

    /** Função palpite => mensagem de erro (ou null), ou null se a modalidade não tem venda. */
    private static function regra(string $sigla, int $tamanho): ?callable
    {
        if (in_array($sigla, self::NAO_SUPORTADAS, true) || $tamanho <= 0) {
            return null;
        }
        if (isset(self::MIN_INVERTIDA[$sigla])) {
            $min = self::MIN_INVERTIDA[$sigla];
            return fn (string $p) => self::digitos($p) && strlen($p) >= $min && strlen($p) <= $tamanho
                ? null : "O palpite deve ter de {$min} a {$tamanho} dígitos";
        }
        if ($sigla === 'G') {
            return fn (string $p) => self::digitos($p) && strlen($p) === 2 && self::grupo($p)
                ? null : 'O grupo deve ser de 01 a 25';
        }
        // Duque/terno: partes de 2 dígitos separadas por "x" (05x12 = 5 caracteres, 05x12x24 = 8).
        if (($tamanho + 1) % 3 === 0 && $tamanho >= 5) {
            $qtd = intdiv($tamanho + 1, 3);
            $ehGrupo = (bool) preg_match('/^(DG|TG|PS|GCOMB)/', $sigla);
            $nome = $ehGrupo ? 'grupos' : 'dezenas';
            $permiteRepetido = $sigla === 'GCOMB' || preg_match('/^(DD|TD)3L/', $sigla);
            return function (string $p) use ($qtd, $ehGrupo, $nome, $permiteRepetido) {
                $partes = explode('x', $p);
                foreach ($partes as $parte) {
                    if (count($partes) !== $qtd || strlen($parte) !== 2 || !self::digitos($parte)) {
                        return "Informe {$qtd} números de 2 dígitos ({$nome})";
                    }
                    if ($ehGrupo && !self::grupo($parte)) {
                        return 'Cada grupo deve ser de 01 a 25';
                    }
                }
                return !$permiteRepetido && count(array_unique($partes)) !== $qtd
                    ? "O palpite não pode ter {$nome} repetidos" : null;
            };
        }
        if (in_array($sigla, self::FIXAS, true)) {
            return fn (string $p) => self::digitos($p) && strlen($p) === $tamanho
                ? null : "O palpite deve ter {$tamanho} dígitos";
        }
        return null;
    }

    private static function digitos(string $p): bool
    {
        return $p !== '' && ctype_digit($p);
    }

    /** int_grupo.grupo é char(2): o grupo 5 vem como "05". */
    private static function grupo(string $p): bool
    {
        return (int) $p >= 1 && (int) $p <= 25;
    }
}
