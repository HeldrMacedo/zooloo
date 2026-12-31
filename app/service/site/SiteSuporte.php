<?php

/** Chamados do site, dos dois lados: a pessoa abre e responde; a equipe responde e encerra pelo painel. Só texto. */
class SiteSuporte
{
    public const ASSUNTOS = ['conta' => 'Conta e acesso', 'deposito' => 'Depósito', 'saque' => 'Saque', 'aposta' => 'Aposta ou resultado', 'outro' => 'Outro'];
    public const SITUACOES = ['aberto' => 'Esperando a equipe', 'respondido' => 'Respondido', 'encerrado' => 'Encerrado'];
    public const MAXIMO_ABERTOS = 3;
    public const MAXIMO_TEXTO = 2000;
    private const OUTROS_DADOS = 'Esta mensagem já foi enviada com outros dados.';

    /** Na transação de quem chamou, com a conta travada. A mesma chave devolve o chamado que já existe. */
    public static function abrir(PDO $c, int $usuarioId, mixed $assunto, string $texto, string $chave): int
    {
        if (!is_string($assunto) || !isset(self::ASSUNTOS[$assunto])) {
            throw new BusinessException('Escolha o assunto.');
        }
        $enviado = self::enviado($c, $usuarioId, $chave);
        if ($enviado !== null) {
            return [$enviado['texto'], $enviado['assunto'], $enviado['abriu']] === [$texto, $assunto, true]
                ? (int) $enviado['chamado_id'] : throw new BusinessException(self::OUTROS_DADOS);
        }
        $abertos = (int) SiteBanco::rodar($c, "SELECT count(*) FROM chamado WHERE usuario_id = ? AND situacao <> 'encerrado'", [$usuarioId])->fetchColumn();
        if ($abertos >= self::MAXIMO_ABERTOS) {
            throw new BusinessException('Você já tem ' . self::MAXIMO_ABERTOS . ' chamados abertos. Continue em um deles.');
        }
        $id = (int) SiteBanco::rodar($c, 'INSERT INTO chamado (usuario_id, assunto) VALUES (?, ?) RETURNING chamado_id', [$usuarioId, $assunto])->fetchColumn();
        self::escrever($c, $id, $texto, $chave);
        return $id;
    }

    /** Resposta da pessoa, com a conta travada. A mesma chave não grava de novo, mesmo que a equipe já tenha respondido ou encerrado. */
    public static function responder(PDO $c, int $usuarioId, int $chamadoId, string $texto, string $chave): void
    {
        $chamado = self::travar($c, $chamadoId, $usuarioId);
        $enviado = self::enviado($c, $usuarioId, $chave);
        if ($enviado !== null) {
            if ([$enviado['texto'], (int) $enviado['chamado_id'], $enviado['abriu']] !== [$texto, $chamadoId, false]) {
                throw new BusinessException(self::OUTROS_DADOS);
            }
            return;
        }
        self::exigirAberto($chamado);
        self::escrever($c, $chamadoId, $texto, $chave);
        self::marcar($c, $chamadoId, 'aberto');
    }

    /** Resposta da equipe. O aviso não traz o texto: aparece na tela bloqueada. */
    public static function atender(int $chamadoId, string $texto): void
    {
        $operador = OperadorSite::exigir();
        $texto = self::texto($texto);
        $dono = SiteBanco::painel(function (PDO $c) use ($chamadoId, $texto, $operador): int {
            $chamado = self::travar($c, $chamadoId);
            self::exigirAberto($chamado);
            SiteBanco::rodar($c, 'INSERT INTO chamado_mensagem (chamado_id, operador_id, texto) VALUES (?, ?, ?)', [$chamadoId, $operador, $texto]);
            self::marcar($c, $chamadoId, 'respondido');
            OperadorSite::registrar($c, 'respondeu_chamado', (int) $chamado['usuario_id'], "chamado {$chamadoId}", $chamado['situacao'], 'respondido');
            return (int) $chamado['usuario_id'];
        });
        self::avisar($dono, $chamadoId, 'O suporte respondeu', "Há uma resposta no chamado {$chamadoId}.");
    }

    public static function encerrar(int $chamadoId, string $motivo): void
    {
        OperadorSite::exigir();
        $motivo = OperadorSite::texto($motivo, 300, 'Informe o motivo.');
        $dono = SiteBanco::painel(function (PDO $c) use ($chamadoId, $motivo): int {
            $chamado = self::travar($c, $chamadoId);
            self::exigirAberto($chamado);
            self::marcar($c, $chamadoId, 'encerrado');
            OperadorSite::registrar($c, 'encerrou_chamado', (int) $chamado['usuario_id'], "chamado {$chamadoId}", $chamado['situacao'], 'encerrado', $motivo);
            return (int) $chamado['usuario_id'];
        });
        self::avisar($dono, $chamadoId, 'Chamado encerrado', "O chamado {$chamadoId} foi encerrado.");
    }

    /** Texto da mensagem, com as quebras de linha. */
    public static function texto(mixed $valor): string
    {
        $texto = is_string($valor) && mb_check_encoding($valor, 'UTF-8') ? trim(str_replace(["\r\n", "\0"], ["\n", ''], $valor)) : '';
        if ($texto === '' || mb_strlen($texto) > self::MAXIMO_TEXTO) {
            throw new BusinessException('Escreva a mensagem, com até 2.000 caracteres.');
        }
        return $texto;
    }

    /** A mensagem que a pessoa já enviou com esta chave. `abriu`: é a primeira do chamado. @return array<string, mixed>|null */
    private static function enviado(PDO $c, int $usuarioId, string $chave): ?array
    {
        return SiteBanco::linha(
            $c,
            'SELECT m.chamado_id, m.texto, c.assunto, NOT EXISTS (SELECT 1 FROM chamado_mensagem a WHERE a.chamado_id = m.chamado_id AND a.mensagem_id < m.mensagem_id) AS abriu
               FROM chamado_mensagem m JOIN chamado c USING (chamado_id) WHERE c.usuario_id = ? AND m.chave = ?',
            [$usuarioId, $chave]
        );
    }

    private static function escrever(PDO $c, int $chamadoId, string $texto, string $chave): void
    {
        SiteBanco::rodar($c, 'INSERT INTO chamado_mensagem (chamado_id, texto, chave) VALUES (?, ?, ?)', [$chamadoId, $texto, $chave]);
    }

    private static function marcar(PDO $c, int $chamadoId, string $situacao): void
    {
        SiteBanco::rodar($c, 'UPDATE chamado SET situacao = ?, atualizado_em = now() WHERE chamado_id = ?', [$situacao, $chamadoId]);
    }

    /** Já gravado: falha no aviso não pode parecer falha na resposta. */
    private static function avisar(int $usuarioId, int $chamadoId, string $titulo, string $texto): void
    {
        try {
            EnvioPush::enviar($usuarioId, 'suporte', $titulo, $texto, "/suporte/{$chamadoId}");
        } catch (Throwable $e) {
            error_log('SiteSuporte: ' . SiteAuditoria::resumir($e));
        }
    }

    /** De outra pessoa, é como se não existisse. @return array<string, mixed> */
    private static function travar(PDO $c, int $chamadoId, ?int $usuarioId = null): array
    {
        $chamado = SiteBanco::linha($c, 'SELECT chamado_id, usuario_id, situacao FROM chamado WHERE chamado_id = ? FOR UPDATE', [$chamadoId]);
        return $chamado === null || ($usuarioId !== null && (int) $chamado['usuario_id'] !== $usuarioId) ? throw new BusinessException('Chamado não encontrado.') : $chamado;
    }

    /** @param array<string, mixed> $chamado */
    private static function exigirAberto(array $chamado): void
    {
        if ($chamado['situacao'] === 'encerrado') {
            throw new BusinessException('Este chamado foi encerrado.');
        }
    }
}
