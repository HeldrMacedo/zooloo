<?php

/** Regras da conta do usuário final: validação dos dados e o que cada situação permite. */
class SiteConta
{
    public const FECHADO = 'O Zooloo está fechado no momento. Tente mais tarde.';

    public const IDADE_MINIMA = 18;
    /** Pausas oferecidas, em dias; `null` é por tempo indeterminado. */
    public const PAUSAS = ['1' => 1, '7' => 7, '30' => 30, '90' => 90, '180' => 180, 'indeterminada' => null];
    public const SEM_FIM = '9999-12-31';

    /**
     * @param array<mixed> $dados
     * @return array{login: string, email: string, nome: string, telefone: ?string, nascimento: string, senha: string}
     */
    public static function validarCadastro(array $dados, DateTimeImmutable $agora): array
    {
        if (($dados['aceite'] ?? null) !== true) {
            throw new BusinessException('Aceite os termos de uso e a política de privacidade para continuar.');
        }
        return [
            'nome' => self::nome($dados['nome'] ?? null),
            'email' => self::email($dados['email'] ?? null),
            'telefone' => self::telefone($dados['telefone'] ?? null),
            'login' => self::login($dados['login'] ?? null),
            'nascimento' => self::nascimento($dados['nascimento'] ?? null, $agora),
            'senha' => self::senha($dados['senha'] ?? null),
        ];
    }

    public static function login(mixed $valor): string
    {
        $login = strtolower(self::texto($valor));
        if (!preg_match('/^[a-z0-9._]{3,20}$/D', $login)) {
            throw new BusinessException('O usuário deve ter de 3 a 20 caracteres: letras sem acento, números, ponto ou sublinhado.');
        }
        return $login;
    }

    public static function email(mixed $valor): string
    {
        $email = strtolower(self::texto($valor));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new BusinessException('Informe um e-mail válido.');
        }
        return $email;
    }

    public static function nome(mixed $valor): string
    {
        $nome = (string) preg_replace('/\s+/u', ' ', self::texto($valor));
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 100 || preg_match('/[\p{C}<>]/u', $nome)) {
            throw new BusinessException('Informe seu nome completo.');
        }
        return $nome;
    }

    public static function telefone(mixed $valor): ?string
    {
        $telefone = (string) preg_replace('/\D/', '', self::texto($valor));
        if ($telefone === '') {
            return null;
        }
        if (!preg_match('/^[1-9]{2}(9\d{8}|[2-5]\d{7})$/D', $telefone)) {
            throw new BusinessException('Informe o telefone com DDD.');
        }
        return $telefone;
    }

    /** De 8 a 72 bytes: acima disso o bcrypt ignora o resto, sem avisar. */
    public static function senha(mixed $valor): string
    {
        if (!is_string($valor) || strlen($valor) < 8 || strlen($valor) > 72 || str_contains($valor, "\0")) {
            throw new BusinessException('A senha deve ter de 8 a 72 caracteres.');
        }
        return $valor;
    }

    public static function nascimento(mixed $valor, DateTimeImmutable $agora): string
    {
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', self::texto($valor), new DateTimeZone('America/Sao_Paulo'));
        if (!$data || $data->format('Y-m-d') !== $valor || $data->format('Y') < '1900') {
            throw new BusinessException('Informe uma data de nascimento válida.');
        }
        if (!self::maiorDeIdade($data, $agora)) {
            throw new BusinessException('O Zooloo é só para maiores de 18 anos.');
        }
        return $data->format('Y-m-d');
    }

    /** Quem nasceu em 29 de fevereiro completa a idade em 1º de março nos anos comuns. */
    public static function maiorDeIdade(DateTimeImmutable $nascimento, DateTimeImmutable $agora): bool
    {
        $hoje = $agora->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
        return $nascimento->modify('+' . self::IDADE_MINIMA . ' years')->format('Y-m-d') <= $hoje;
    }

    /**
     * Barreira de depósito e aposta: só com o site aberto e conta confirmada, com identidade aprovada e fora de pausa. Saque e extrato não
     * passam por aqui. Usada pelos planos 05 e 06, na transação da operação: a trava impede uma pausa de entrar no meio.
     */
    public static function exigirLiberada(PDO $c, int $usuarioId): void
    {
        self::exigirAberto($c);
        $u = SiteBanco::linha(
            $c,
            'SELECT verificacao, pausado_ate > now() AS pausada,
                    confirmado_em IS NOT NULL AND bloqueado_em IS NULL AND excluido_em IS NULL AS ativa
               FROM usuario WHERE usuario_id = ? FOR UPDATE',
            [$usuarioId]
        );
        if ($u === null || !$u['ativa']) {
            throw new BusinessException('Esta conta não pode depositar nem apostar.');
        }
        if ($u['pausada']) {
            throw new BusinessException('Sua conta está em pausa. Você pode consultar o extrato e sacar.');
        }
        // Sem verificação de CPF por decisão do responsável (2026-12-30): só a recusada barra.
        if ($u['verificacao'] === 'recusada') {
            throw new BusinessException('Sua verificação de identidade foi recusada. Fale com o suporte.');
        }
    }

    /**
     * Trava a linha da conta até o fim da transação. Tudo que emite, troca ou encerra sessão passa por esta trava.
     *
     * @return array<string, mixed>|null
     */
    public static function travar(PDO $c, int $usuarioId): ?array
    {
        return SiteBanco::linha(
            $c,
            'SELECT usuario_id, email, senha_hash, confirmado_em, bloqueado_em, excluido_em FROM usuario WHERE usuario_id = ? FOR UPDATE',
            [$usuarioId]
        );
    }

    /** Site fechado não recebe cadastro, depósito nem aposta. Quem já tem conta continua entrando para consultar e sacar. */
    public static function exigirAberto(PDO $c): void
    {
        if (SiteBanco::linha($c, "SELECT 1 FROM parametro WHERE chave = 'site_aberto' AND valor = 'S'") === null) {
            throw new BusinessException(self::FECHADO);
        }
    }

    /** Com chave: hash simples de e-mail se descobre por tentativa. */
    public static function hashEmail(string $email): string
    {
        return hash_hmac('sha256', 'pausa:' . strtolower($email), SiteToken::segredo());
    }

    public static function mascararEmail(string $email): string
    {
        [$nome, $dominio] = explode('@', $email, 2);
        return substr($nome, 0, 1) . '***@' . $dominio;
    }

    private static function texto(mixed $valor): string
    {
        return is_string($valor) && mb_check_encoding($valor, 'UTF-8') ? trim($valor) : '';
    }
}
