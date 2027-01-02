<?php

use Adianti\Registry\TSession;

/** Quem opera o site pelo painel: só Master e Administrador. Toda ação passa por aqui, para a permissão e para a auditoria. */
class OperadorSite
{
    /** O que cada evento da auditoria quer dizer na tela. */
    public const EVENTOS = [
        'parametro' => 'Mudou parâmetro', 'jogo' => 'Mudou jogo gráfico', 'bloqueou' => 'Bloqueou a conta', 'desbloqueou' => 'Desbloqueou a conta',
        'encerrou_sessoes' => 'Encerrou as sessões', 'reenviou_codigo' => 'Reenviou o código',
        'ajuste_pedido' => 'Pediu ajuste de saldo', 'ajuste_aprovado' => 'Aprovou ajuste de saldo', 'ajuste_recusado' => 'Recusou ajuste de saldo',
        'saque_assumido' => 'Assumiu o saque', 'saque_solto' => 'Devolveu o saque à fila', 'saque_pago' => 'Registrou o Pix do saque',
        'saque_recusado' => 'Recusou o saque', 'saque_devolvido' => 'Registrou Pix devolvido', 'estorno' => 'Mudou o estorno do depósito',
        'respondeu_chamado' => 'Respondeu o chamado', 'encerrou_chamado' => 'Encerrou o chamado',
        'palpite_oculto' => 'Ocultou palpite', 'palpite_visivel' => 'Voltou a mostrar palpite', 'palpiteiro_nome' => 'Trocou o nome de palpiteiro',
        'palpiteiro_bloqueado' => 'Bloqueou o perfil de palpiteiro', 'palpiteiro_desbloqueado' => 'Desbloqueou o perfil de palpiteiro',
        'denuncias_encerradas' => 'Encerrou denúncias', 'premio_liberado' => 'Liberou prêmio do ranking', 'premio_negado' => 'Negou prêmio do ranking',
        'semana_fechada' => 'Fechou a semana sem esperar sorteio',
    ];

    /** @return int código do usuário do painel */
    public static function exigir(): int
    {
        if (!in_array(EscopoAcesso::perfil(), [EscopoAcesso::MASTER, EscopoAcesso::ADMIN], true)) {
            throw new BusinessException('Só Master e Administrador operam o site.');
        }
        return (int) TSession::getValue('userid');
    }

    /** Pede a conexão do painel (`SiteBanco::painel`). Nunca recebe senha, código, token nem chave Pix. */
    public static function registrar(PDO $c, string $evento, ?int $usuarioId, ?string $alvo = null, ?string $antes = null, ?string $depois = null, ?string $motivo = null): void
    {
        SiteBanco::rodar(
            $c,
            'INSERT INTO auditoria_operador (operador_id, evento, usuario_id, alvo, antes, depois, motivo) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [self::exigir(), $evento, $usuarioId, $alvo, $antes, $depois, $motivo]
        );
    }

    public static function texto(string $valor, int $maximo, string $falta): string
    {
        $limpo = trim((string) preg_replace('/\s+/u', ' ', $valor));
        return $limpo === '' ? throw new BusinessException($falta) : mb_substr($limpo, 0, $maximo);
    }

    /** Token por sessão: link ou formulário de outro site não o conhece. */
    public static function token(): string
    {
        if (!TSession::getValue(__CLASS__ . '_token')) {
            TSession::setValue(__CLASS__ . '_token', bin2hex(random_bytes(16)));
        }
        return TSession::getValue(__CLASS__ . '_token');
    }

    /** @param array<mixed> $param */
    public static function exigirFormulario(array $param): void
    {
        $token = $param['token'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || !hash_equals(self::token(), $token)) {
            throw new BusinessException('Confirme a ação pela tela do painel.');
        }
    }
}
