<?php

/**
 * Avisos da banca ao vendedor (`cad_circular`) e a leitura de cada usuário (`mov_circular_leitura`).
 * Aviso já lido não muda de texto, área ou início, nem é apagado: a leitura vale para o texto que a
 * pessoa viu. Recebe a conexão PDO; quem chama abre a transação.
 */
final class Circular
{
    private const TITULO_MAX   = 100;
    private const MENSAGEM_MAX = 1000;
    private const VERSAO       = "md5(titulo || chr(10) || mensagem)";

    /** Cria ou, com `circular_id`, altera. `inicio` e `fim` em `DD/MM/AAAA HH:MM`, como digitados. Devolve o id. */
    public static function salvar(PDO $conn, array $dados, int $usuario_id): int
    {
        $titulo   = trim((string) ($dados['titulo'] ?? ''));
        $mensagem = trim(str_replace("\r\n", "\n", (string) ($dados['mensagem'] ?? '')));
        $area_id  = self::area($conn, $dados['area_id'] ?? null);
        if ($titulo === '' || mb_strlen($titulo, 'UTF-8') > self::TITULO_MAX) {
            throw new BusinessException('Informe o título, com até ' . self::TITULO_MAX . ' caracteres.');
        }
        if ($mensagem === '' || mb_strlen($mensagem, 'UTF-8') > self::MENSAGEM_MAX) {
            throw new BusinessException('Informe a mensagem, com até ' . self::MENSAGEM_MAX . ' caracteres.');
        }
        $inicio = self::data($dados['inicio'] ?? '', 'Informe a data e a hora de início.');
        $fim    = in_array($dados['fim'] ?? null, [null, ''], true) ? null : self::data($dados['fim'], 'Data ou hora de fim inválida.');
        if ($fim !== null && $fim <= $inicio) throw new BusinessException('O fim deve ser depois do início.');

        $id = (int) ($dados['circular_id'] ?? 0);
        if (!$id) {
            $stmt = $conn->prepare(
                'INSERT INTO cad_circular (titulo, mensagem, area_id, inicio, fim, usuario_id, criado_em)
                 VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING circular_id'
            );
            $stmt->execute([$titulo, $mensagem, $area_id, $inicio, $fim, $usuario_id, self::agora()]);
            return (int) $stmt->fetchColumn();
        }

        $atual = self::travar($conn, $id);
        $mudou = [$titulo, $mensagem, (int) $area_id, $inicio]
            !== [$atual['titulo'], $atual['mensagem'], (int) $atual['area_id'], $atual['inicio']];
        if ($mudou && self::lida($conn, $id)) {
            throw new BusinessException('Este aviso já foi lido: só o fim pode mudar. Para corrigir, desative-o e crie outro.');
        }
        $conn->prepare('UPDATE cad_circular SET titulo = ?, mensagem = ?, area_id = ?, inicio = ?, fim = ? WHERE circular_id = ?')
            ->execute([$titulo, $mensagem, $area_id, $inicio, $fim, $id]);
        return $id;
    }

    /** Ativa ou desativa. Recebe o estado final: duas pessoas desativando juntas não reativam o aviso. */
    public static function ativar(PDO $conn, int $id, bool $ativo): void
    {
        self::travar($conn, $id);
        $conn->prepare('UPDATE cad_circular SET ativo = ? WHERE circular_id = ?')->execute([$ativo ? 'S' : 'N', $id]);
    }

    public static function excluir(PDO $conn, int $id): void
    {
        self::travar($conn, $id);
        if (self::lida($conn, $id)) throw new BusinessException('Este aviso já foi lido e não pode ser excluído. Desative-o.');
        $conn->prepare('DELETE FROM cad_circular WHERE circular_id = ?')->execute([$id]);
    }

    /** Avisos vigentes, globais ou da área do vendedor, que o usuário ainda não leu. Do mais antigo ao mais novo. */
    public static function pendentes(PDO $conn, int $usuario_id, int $area_id): array
    {
        $agora = self::agora();
        $stmt = $conn->prepare(
            'SELECT circular_id, titulo, mensagem, inicio, ' . self::VERSAO . " AS versao
               FROM cad_circular c
              WHERE ativo = 'S' AND inicio <= ? AND (fim IS NULL OR fim > ?) AND (area_id IS NULL OR area_id = ?)
                AND NOT EXISTS (SELECT 1 FROM mov_circular_leitura l WHERE l.circular_id = c.circular_id AND l.usuario_id = ?)
              ORDER BY inicio, circular_id"
        );
        $stmt->execute([$agora, $agora, $area_id, $usuario_id]);
        return array_map(
            fn (array $c) => ['circular_id' => (int) $c['circular_id']] + $c,
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Registra a leitura do texto identificado por `versao`. Repetir não muda a primeira. Aviso que
     * venceu ou foi desativado com a tela aberta ainda aceita a leitura.
     */
    public static function marcarLida(PDO $conn, int $id, $versao, int $usuario_id, int $area_id): void
    {
        $agora = self::agora();
        // FOR SHARE: a edição do texto espera a leitura, e a leitura espera a edição.
        $stmt = $conn->prepare(
            'SELECT ' . self::VERSAO . ' FROM cad_circular
              WHERE circular_id = ? AND inicio <= ? AND (area_id IS NULL OR area_id = ?) FOR SHARE'
        );
        $stmt->execute([$id, $agora, $area_id]);
        $atual = $stmt->fetchColumn();
        if ($atual === false) throw new BusinessException('Aviso não encontrado.');
        if ($versao !== $atual) throw new BusinessException('O aviso mudou. Leia de novo.');
        $conn->prepare('INSERT INTO mov_circular_leitura (circular_id, usuario_id, lido_em) VALUES (?, ?, ?) ON CONFLICT DO NOTHING')
            ->execute([$id, $usuario_id, $agora]);
    }

    /** Vigente, Agendado, Encerrado ou Desativado, no horário de São Paulo. */
    public static function situacao(object $c): string
    {
        $agora = self::agora();
        return match (true) {
            $c->ativo !== 'S'                       => 'Desativado',
            $c->inicio > $agora                     => 'Agendado',
            $c->fim !== null && $c->fim <= $agora   => 'Encerrado',
            default                                 => 'Vigente',
        };
    }

    private static function travar(PDO $conn, int $id): array
    {
        $stmt = $conn->prepare('SELECT * FROM cad_circular WHERE circular_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new BusinessException('Aviso não encontrado.');
    }

    private static function lida(PDO $conn, int $id): bool
    {
        $stmt = $conn->prepare('SELECT 1 FROM mov_circular_leitura WHERE circular_id = ? LIMIT 1');
        $stmt->execute([$id]);
        return (bool) $stmt->fetchColumn();
    }

    /** Só o vazio é "todas as áreas": valor inválido não pode virar aviso para a banca inteira. */
    private static function area(PDO $conn, $valor): ?int
    {
        if ($valor === null || $valor === '') return null;
        $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $stmt = $conn->prepare('SELECT 1 FROM cad_area WHERE area_id = ?');
        $stmt->execute([$id ?: 0]);
        if (!$stmt->fetchColumn()) throw new BusinessException('Área não encontrada.');
        return $id;
    }

    private static function data($valor, string $erro): string
    {
        $data = is_string($valor) ? DateTime::createFromFormat('!d/m/Y H:i', $valor) : false;
        if (!$data || $data->format('d/m/Y H:i') !== $valor) throw new BusinessException($erro);
        return $data->format('Y-m-d H:i:s');
    }

    private static function agora(): string
    {
        return (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    }
}
