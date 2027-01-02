<?php

/** Conta do usuário final. Contrato em docs/references/api-contract-site.md. */
class SiteContaRestService
{
    private const QUARTO_DE_HORA = 900;
    private const HORA = 3600;
    private const DIA = 86400;

    public static function cadastrar($param): array
    {
        SiteLimite::consumir('cadastrar', SiteLimite::endereco(), 10, self::HORA);
        $dados = SiteConta::validarCadastro($param, new DateTimeImmutable());
        $hash = password_hash($dados['senha'], PASSWORD_BCRYPT);

        [$id, $codigo] = SiteBanco::transacao(function (PDO $c) use ($dados, $hash): array {
            SiteConta::exigirAberto($c);
            if (SiteBanco::linha($c, 'SELECT 1 FROM pausa_excluida WHERE email_hash = ? AND pausado_ate > now()', [SiteConta::hashEmail($dados['email'])]) !== null) {
                // Sem dizer o motivo: quem digita pode não ser a dona do e-mail.
                throw new BusinessException('Não é possível criar uma conta com este e-mail agora. Fale com o suporte.');
            }
            SiteBanco::rodar($c, 'SELECT site.liberar_cadastro_abandonado(?, ?)', [$dados['login'], $dados['email']]);
            $novo = SiteBanco::linha(
                $c,
                'INSERT INTO usuario (login, email, nome, telefone, nascimento, senha_hash, aceite_em) VALUES (?, ?, ?, ?, ?, ?, now())
                 ON CONFLICT DO NOTHING RETURNING usuario_id',
                [$dados['login'], $dados['email'], $dados['nome'], $dados['telefone'], $dados['nascimento'], $hash]
            );
            if ($novo === null) {
                $loginEmUso = SiteBanco::linha($c, 'SELECT 1 FROM usuario WHERE lower(login) = ?', [$dados['login']]) !== null;
                throw new BusinessException($loginEmUso ? 'Este usuário já existe. Escolha outro.' : 'Este e-mail já tem conta. Entre ou recupere a senha.');
            }
            $id = (int) $novo['usuario_id'];
            SiteAuditoria::registrar($c, $id, 'cadastrou');
            return [$id, (string) SiteCodigo::criar($c, $id, SiteCodigo::CONFIRMAR)];
        });
        SiteEmail::enviarCodigo($id, $dados['email'], SiteCodigo::CONFIRMAR, $codigo);
        return ['login' => $dados['login'], 'email' => SiteConta::mascararEmail($dados['email'])];
    }

    public static function confirmarEmail($param): array
    {
        SiteCookie::exigirMesmaOrigem();
        SiteToken::segredo(); // sem ele, a falha tem de ser a mesma com e sem conta
        $login = self::login($param);
        SiteLimite::consumir('codigo', SiteLimite::endereco(), 30, self::QUARTO_DE_HORA);
        self::limitarCodigo(SiteCodigo::CONFIRMAR, $login);
        $sessao = SiteBanco::transacao(function (PDO $c) use ($param, $login): ?array {
            $u = SiteBanco::linha($c, 'SELECT usuario_id FROM usuario WHERE lower(login) = ? AND confirmado_em IS NULL AND bloqueado_em IS NULL FOR UPDATE', [$login]);
            if ($u === null || !SiteCodigo::usar($c, $u['usuario_id'], SiteCodigo::CONFIRMAR, self::codigo($param))) {
                return null;
            }
            SiteBanco::rodar($c, 'UPDATE usuario SET confirmado_em = now() WHERE usuario_id = ?', [$u['usuario_id']]);
            SiteAuditoria::registrar($c, $u['usuario_id'], 'confirmou_email');
            return self::abrir($c, $u['usuario_id']);
        });
        return self::trocarDeSessao($sessao ?? throw self::codigoRecusado());
    }

    /** Resposta sempre igual: não conta se o usuário existe, já foi confirmado ou pediu há menos de 60 segundos. */
    public static function reenviarCodigo($param): array
    {
        $login = self::login($param);
        SiteLimite::consumir('reenviar', SiteLimite::endereco(), 10, self::HORA);
        SiteEmail::igualarTempo();
        self::enviarCodigo('lower(login) = ? AND confirmado_em IS NULL', $login, SiteCodigo::CONFIRMAR);
        return ['enviado' => true];
    }

    public static function entrar($param): array
    {
        SiteCookie::exigirMesmaOrigem();
        $login = strtolower(trim(self::texto($param, 'login')));
        $senha = self::texto($param, 'senha');
        $endereco = SiteLimite::endereco();
        SiteLimite::consumir('entrar-endereco', $endereco, 50, self::QUARTO_DE_HORA);
        SiteLimite::consumir('entrar', "{$login}|{$endereco}", 5, self::QUARTO_DE_HORA);
        SiteLimite::consumir('entrar-conta', $login, 30, self::QUARTO_DE_HORA);

        $u = SiteBanco::transacao(fn (PDO $c) => SiteBanco::linha(
            $c,
            'SELECT usuario_id, senha_hash FROM usuario WHERE lower(login) = ? AND excluido_em IS NULL',
            [$login]
        ));
        // Usuário inexistente gasta o mesmo tempo de uma senha errada.
        $confere = password_verify($senha, $u['senha_hash'] ?? '$2y$10$NsmQ.ZLiGvgVRldkmTscHOnQxK1jUfx6DeFt1XmPkXHhpgt4Ogsai');
        $resposta = $u === null || !$confere ? null : SiteBanco::transacao(function (PDO $c) use ($u, $login, $endereco): ?array {
            $conta = SiteConta::travar($c, $u['usuario_id']);
            // Senha trocada ou conta excluída enquanto esta entrada conferia a anterior.
            if ($conta === null || $conta['senha_hash'] !== $u['senha_hash'] || $conta['excluido_em'] !== null) {
                return null;
            }
            if ($conta['bloqueado_em'] !== null) {
                throw new BusinessException('Conta bloqueada. Fale com o suporte.');
            }
            if ($conta['confirmado_em'] === null) {
                return ['confirmar' => true, 'login' => $login, 'email' => SiteConta::mascararEmail($conta['email'])];
            }
            SiteLimite::zerar($c, 'entrar', "{$login}|{$endereco}");
            SiteLimite::zerar($c, 'entrar-conta', $login);
            SiteAuditoria::registrar($c, $u['usuario_id'], 'entrou');
            return self::abrir($c, $u['usuario_id']);
        });
        if ($resposta === null) {
            SiteBanco::transacao(fn (PDO $c) => SiteAuditoria::registrar($c, $u['usuario_id'] ?? null, 'entrada_recusada'));
            throw new BusinessException('Usuário ou senha incorretos.');
        }
        return isset($resposta['confirmar']) ? $resposta : self::trocarDeSessao($resposta);
    }

    public static function renovar($param): array
    {
        SiteCookie::exigirMesmaOrigem();
        $refresh = SiteCookie::ler();
        $sessao = $refresh === '' ? null : SiteToken::renovar($refresh);
        if ($sessao === null) {
            if ($refresh !== '') {
                SiteCookie::apagar();
            }
            throw new BusinessException('Entre na sua conta para continuar', 401);
        }
        return self::entregar($sessao);
    }

    public static function sair($param): array
    {
        SiteCookie::exigirMesmaOrigem();
        if (SiteCookie::ler() !== '') {
            SiteToken::encerrar(SiteCookie::ler());
        }
        SiteCookie::apagar();
        return ['saiu' => true];
    }

    public static function sairDeTodos($param): array
    {
        SiteBanco::transacao(function (PDO $c) use ($param): void {
            SiteToken::travarSessao($c, $param['_site']);
            SiteToken::revogarTodos($c, self::usuario($param));
            SiteAuditoria::registrar($c, self::usuario($param), 'saiu_de_todos');
        });
        SiteCookie::apagar();
        return ['saiu' => true];
    }

    /** Mesma resposta, no mesmo tempo, para e-mail com e sem conta. */
    public static function recuperarSenha($param): array
    {
        $email = SiteConta::email($param['email'] ?? null);
        SiteLimite::consumir('recuperar', SiteLimite::endereco(), 10, self::HORA);
        SiteEmail::igualarTempo();
        self::enviarCodigo('lower(email) = ? AND confirmado_em IS NOT NULL', $email, SiteCodigo::SENHA);
        return ['enviado' => true];
    }

    public static function redefinirSenha($param): array
    {
        $email = SiteConta::email($param['email'] ?? null);
        $senha = SiteConta::senha($param['senha'] ?? null);
        SiteToken::segredo();
        SiteLimite::consumir('codigo', SiteLimite::endereco(), 30, self::QUARTO_DE_HORA);
        self::limitarCodigo(SiteCodigo::SENHA, $email);
        $hash = password_hash($senha, PASSWORD_BCRYPT);
        $trocou = SiteBanco::transacao(function (PDO $c) use ($param, $email, $hash): bool {
            $u = SiteBanco::linha($c, 'SELECT usuario_id FROM usuario WHERE lower(email) = ? AND confirmado_em IS NOT NULL AND excluido_em IS NULL FOR UPDATE', [$email]);
            if ($u === null || !SiteCodigo::usar($c, $u['usuario_id'], SiteCodigo::SENHA, self::codigo($param))) {
                return false;
            }
            self::gravarSenha($c, $u['usuario_id'], $hash, null);
            return true;
        });
        return $trocou ? ['trocada' => true] : throw self::codigoRecusado();
    }

    /**
     * Por conta, de qualquer endereço: o reenvio zera as tentativas do código, não estas. Conta antes de procurar a
     * pessoa, para a recusa ser igual com e sem conta. Quem abusa prende a recuperação por até um dia, não a entrada.
     */
    private static function limitarCodigo(string $finalidade, string $conta): void
    {
        SiteLimite::consumir("codigo-{$finalidade}", strtolower($conta), 20, self::DIA);
    }

    public static function me($param): array
    {
        return SiteBanco::transacao(fn (PDO $c) => self::perfil($c, self::usuario($param)));
    }

    public static function atualizar($param): array
    {
        $nome = SiteConta::nome($param['nome'] ?? null);
        $telefone = SiteConta::telefone($param['telefone'] ?? null);
        return SiteBanco::transacao(function (PDO $c) use ($param, $nome, $telefone): array {
            SiteToken::travarSessao($c, $param['_site']);
            SiteBanco::rodar($c, 'UPDATE usuario SET nome = ?, telefone = ? WHERE usuario_id = ?', [$nome, $telefone, self::usuario($param)]);
            SiteAuditoria::registrar($c, self::usuario($param), 'atualizou_perfil');
            return self::perfil($c, self::usuario($param));
        });
    }

    /** Encerra as outras sessões; a atual continua. */
    public static function trocarSenha($param): array
    {
        $nova = SiteConta::senha($param['nova'] ?? null);
        $hash = password_hash($nova, PASSWORD_BCRYPT);
        self::comSenha($param, fn (PDO $c) => self::gravarSenha($c, self::usuario($param), $hash, $param['_site']['familia']));
        return ['trocada' => true];
    }

    /** Pausa não encurta: pedir uma menor durante outra maior não muda nada. */
    public static function pausar($param): array
    {
        $periodo = $param['periodo'] ?? null;
        if (!is_string($periodo) || !array_key_exists($periodo, SiteConta::PAUSAS)) {
            throw new BusinessException('Escolha um dos períodos de pausa.');
        }
        return SiteBanco::transacao(function (PDO $c) use ($param, $periodo): array {
            SiteToken::travarSessao($c, $param['_site']);
            SiteBanco::rodar(
                $c,
                'UPDATE usuario SET pausado_ate = GREATEST(pausado_ate, COALESCE(now() + make_interval(days => ?::int), ?::timestamptz)) WHERE usuario_id = ?',
                [SiteConta::PAUSAS[$periodo], SiteConta::SEM_FIM, self::usuario($param)]
            );
            SiteAuditoria::registrar($c, self::usuario($param), 'pausou', $periodo);
            return self::perfil($c, self::usuario($param));
        });
    }

    /** Tudo o que o site guarda da pessoa. Tabela nova com dado dela entra aqui, com teste. */
    public static function exportar($param): array
    {
        $id = self::usuario($param);
        SiteLimite::consumir('exportar', (string) $id, 5, self::HORA);
        return SiteBanco::transacao(function (PDO $c) use ($param, $id): array {
            SiteToken::travarSessao($c, $param['_site']);
            $todas = fn (string $sql) => SiteBanco::rodar($c, $sql, [$id])->fetchAll(PDO::FETCH_ASSOC);
            SiteAuditoria::registrar($c, $id, 'exportou');
            return [
                'conta' => $todas(
                    'SELECT login, email, nome, telefone, nascimento, aceite_em, criado_em, confirmado_em, pausado_ate, cpf, verificacao, verificado_em
                       FROM usuario WHERE usuario_id = ?'
                )[0],
                'sessoes' => $todas('SELECT aparelho, criado_em, expira_em, trocado_em, revogado_em FROM token WHERE usuario_id = ? ORDER BY token_id'),
                'avisos_ligados' => $todas('SELECT endpoint, resultado, brinde, seguranca, suporte, criado_em FROM push_inscricao WHERE usuario_id = ? ORDER BY inscricao_id'),
                'avisos' => $todas('SELECT tipo, titulo, texto, criado_em, lida_em FROM notificacao WHERE usuario_id = ? ORDER BY notificacao_id'),
                'carteira' => $todas('SELECT disponivel_centavos, reservado_centavos FROM carteira WHERE usuario_id = ?')[0] ?? null,
                'lancamentos' => $todas('SELECT lancamento_id, tipo, valor_centavos, chave, estorna_id, criado_em FROM carteira_lancamento WHERE usuario_id = ? ORDER BY lancamento_id'),
                'depositos' => $todas(
                    'SELECT d.deposito_id, d.valor_centavos, d.criado_em, d.pago_em, p.situacao, p.metodo, p.pago_centavos, p.transaction_nsu, p.motivo, p.estornado_em
                       FROM deposito d LEFT JOIN deposito_pagamento p ON p.deposito_id = d.deposito_id WHERE d.usuario_id = ? ORDER BY d.deposito_id, p.pagamento_id'
                ),
                'saques' => $todas('SELECT saque_id, valor_centavos, tipo_chave, chave_pix, situacao, criado_em, decidido_em, comprovante, motivo FROM saque WHERE usuario_id = ? ORDER BY saque_id'),
                'apostas' => $todas(
                    'SELECT a.jb_id AS aposta_id, a.criado_em, j.cancelado, j.total_bilhete, s.data_sorteio, s.extracao_id, js.modalidade_id, js.palpites, js.colocao_inicial,
                            js.colocao_final, js.total_sorteio, COALESCE(p.premio_centavos, 0) > 0 AS sorteado, p.premio_centavos, p.falta_centavos
                       FROM aposta_usuario a JOIN mov_jb j USING (jb_id) JOIN mov_jb_sorteio js USING (jb_id) JOIN mov_sorteio s USING (sorteio_id)
                       LEFT JOIN aposta_premio p USING (jb_sorteio_id) WHERE a.usuario_id = ? ORDER BY js.jb_sorteio_id'
                ),
                // Sem o sorteio das abertas: exportar os dados não pode mostrar onde estão as bombas.
                'rodadas' => $todas(
                    'SELECT rodada_id, jogo, versao, entrada, passos, CASE WHEN encerrado_em IS NOT NULL THEN segredo END AS resultado, aposta_centavos, unidades, multiplicador, premio_centavos, criado_em, encerrado_em
                       FROM rodada WHERE usuario_id = ? ORDER BY rodada_id'
                ),
                'palpiteiro' => $todas('SELECT nome, criado_em, bloqueado_em FROM palpiteiro WHERE usuario_id = ?')[0] ?? null,
                'palpites' => $todas(
                    'SELECT p.palpite_id, p.sorteio_id, p.assinatura AS milhares, p.endereco, p.criado_em, p.excluido_em, p.oculto_em, p.pontos FROM palpite p WHERE p.usuario_id = ? ORDER BY p.palpite_id'
                ),
                'curtidas' => $todas('SELECT palpite_id, criado_em FROM curtida WHERE usuario_id = ? ORDER BY criado_em'),
                'seguindo' => $todas('SELECT q.nome, s.criado_em FROM seguidor s JOIN palpiteiro q ON q.usuario_id = s.seguido_id WHERE s.usuario_id = ? ORDER BY s.criado_em'),
                'denuncias' => $todas('SELECT q.nome AS perfil, d.motivo, d.criado_em, d.resolvida_em FROM denuncia d JOIN palpiteiro q ON q.usuario_id = d.alvo_id WHERE d.usuario_id = ? ORDER BY d.denuncia_id'),
                'ranking' => $todas('SELECT semana, posicao, pontos, milhares, centenas, premio_tipo, premio_centavos, situacao FROM ranking_semana WHERE usuario_id = ? ORDER BY semana'),
                'brindes' => $todas('SELECT brinde_id, tipo, valor_centavos, criado_em, vence_em, jb_id AS aposta_id FROM brinde WHERE usuario_id = ? ORDER BY brinde_id'),
                'chamados' => $todas(
                    'SELECT c.chamado_id, c.assunto, c.situacao, c.criado_em, m.texto, m.operador_id IS NOT NULL AS da_equipe, m.criado_em AS mensagem_em
                       FROM chamado c JOIN chamado_mensagem m USING (chamado_id) WHERE c.usuario_id = ? ORDER BY m.mensagem_id'
                ),
                'historico' => $todas('SELECT evento, detalhe, endereco, criado_em FROM auditoria WHERE usuario_id = ? ORDER BY auditoria_id'),
            ];
        });
    }

    /**
     * Apaga os dados pessoais e mantém só o número da conta, que liga registros de guarda obrigatória. Pausa em curso
     * continua valendo para o e-mail, guardado como hash. Com dinheiro na conta, inclusive reservado, dívida ou aposta
     * esperando resultado, recusa. Lançamentos e apostas ficam, sem nome; a chave Pix sai.
     */
    public static function excluir($param): array
    {
        $id = self::usuario($param);
        self::comSenha($param, function (PDO $c) use ($id): void {
            if (array_sum(Carteira::travar($c, $id)) > 0) {
                throw new BusinessException('Sua conta tem saldo ou saque em andamento. Saque tudo e espere a conclusão antes de excluir.');
            }
            $divida = Carteira::divida($c, $id);
            if ($divida > 0) {
                throw new BusinessException('Sua conta tem uma dívida de ' . Carteira::reais($divida) . ', de prêmio corrigido ou depósito estornado. Quite com um depósito antes de excluir.');
            }
            // Sem resultado creditado, ou com o resultado corrigido e a diferença ainda por lançar.
            $aberta = SiteBanco::linha(
                $c,
                "SELECT 1 FROM aposta_usuario a JOIN mov_jb j USING (jb_id) JOIN mov_jb_sorteio js USING (jb_id) JOIN sorteio_apurado s USING (sorteio_id)
                   JOIN mov_sorteio ms USING (sorteio_id)
                  WHERE a.usuario_id = ? AND j.cancelado = 'N' AND s.numeros IS DISTINCT FROM COALESCE(ms.numeros_sorteados, '') LIMIT 1",
                [$id]
            );
            if ($aberta !== null) {
                throw new BusinessException('Você tem aposta esperando resultado. Exclua a conta depois do sorteio ou cancele a aposta.');
            }
            if (SiteBanco::linha($c, 'SELECT 1 FROM rodada WHERE usuario_id = ? AND encerrado_em IS NULL LIMIT 1', [$id]) !== null) {
                throw new BusinessException('Você tem uma rodada em andamento. Termine o jogo antes de excluir a conta.');
            }
            SiteBanco::rodar($c, 'UPDATE saque SET chave_pix = NULL WHERE usuario_id = ?', [$id]);
            $email = (string) SiteBanco::rodar($c, 'SELECT email FROM usuario WHERE usuario_id = ?', [$id])->fetchColumn();
            SiteBanco::rodar(
                $c,
                'INSERT INTO pausa_excluida (email_hash, pausado_ate) SELECT ?, pausado_ate FROM usuario WHERE usuario_id = ? AND pausado_ate > now()
                 ON CONFLICT DO NOTHING',
                [SiteConta::hashEmail($email), $id]
            );
            SiteBanco::rodar(
                $c,
                "UPDATE usuario SET login = ?, email = ?, nome = 'Conta excluída', telefone = NULL, nascimento = NULL, senha_hash = '', excluido_em = now()
                  WHERE usuario_id = ?",
                ["-{$id}", "excluida-{$id}@invalid", $id] // o hífen não é aceito em login: não colide
            );
            Palpite::sinalizarIguais($c, $id);
            // Com o perfil saem os palpites. A posição em semana fechada fica, sem nome.
            foreach (['push_inscricao', 'notificacao', 'token', 'codigo_email', 'chamado', 'curtida', 'seguidor', 'denuncia', 'palpiteiro'] as $tabela) {
                SiteBanco::rodar($c, "DELETE FROM {$tabela} WHERE usuario_id = ?", [$id]);
            }
            SiteAuditoria::registrar($c, $id, 'excluiu_conta');
        });
        SiteCookie::apagar();
        return ['excluida' => true];
    }

    /** @return array{acesso: string, refresh: string, usuario: array<string, mixed>} */
    private static function abrir(PDO $c, int $id): array
    {
        return SiteToken::emitir($c, $id) + ['usuario' => self::perfil($c, $id)];
    }

    /**
     * Entrada nova no mesmo navegador: a sessão do cookie anterior acaba, porque sem ele ninguém mais a encerraria.
     *
     * @param array<string, mixed> $sessao
     * @return array<string, mixed>
     */
    private static function trocarDeSessao(array $sessao): array
    {
        if (SiteCookie::ler() !== '') {
            SiteToken::encerrar(SiteCookie::ler());
        }
        return self::entregar($sessao);
    }

    /**
     * Refresh no cookie; no corpo, só o acesso.
     *
     * @param array<string, mixed> $sessao
     * @return array<string, mixed>
     */
    private static function entregar(array $sessao): array
    {
        SiteCookie::gravar($sessao['refresh']);
        unset($sessao['refresh']);
        return $sessao + ['expira_em_segundos' => SiteToken::ACESSO_SEGUNDOS];
    }

    /** @return array<string, mixed> */
    private static function perfil(PDO $c, int $id): array
    {
        return (array) SiteBanco::linha(
            $c,
            "SELECT login, email, nome, telefone, nascimento, verificacao, pausado_ate > now() AS pausada,
                    CASE WHEN pausado_ate > now() AND pausado_ate < ?::timestamptz
                         THEN to_char(pausado_ate AT TIME ZONE 'America/Sao_Paulo', 'YYYY-MM-DD\"T\"HH24:MI:SS\"-03:00\"') END AS pausada_ate
               FROM usuario WHERE usuario_id = ?",
            [SiteConta::SEM_FIM, $id]
        );
    }

    private static function enviarCodigo(string $condicao, string $valor, string $finalidade): void
    {
        SiteToken::segredo(); // sem ele, a falha tem de ser a mesma com e sem conta
        $envio = SiteBanco::transacao(function (PDO $c) use ($condicao, $valor, $finalidade): ?array {
            $u = SiteBanco::linha($c, "SELECT usuario_id, email FROM usuario WHERE {$condicao} AND bloqueado_em IS NULL AND excluido_em IS NULL FOR UPDATE", [$valor]);
            $codigo = $u === null ? null : SiteCodigo::criar($c, $u['usuario_id'], $finalidade);
            return $codigo === null ? null : [$u['usuario_id'], $u['email'], $finalidade, $codigo];
        });
        if ($envio !== null) {
            SiteEmail::enviarCodigo(...$envio);
        }
    }

    private static function gravarSenha(PDO $c, int $id, string $hash, ?string $familiaAtual): void
    {
        SiteBanco::rodar($c, 'UPDATE usuario SET senha_hash = ? WHERE usuario_id = ?', [$hash, $id]);
        SiteToken::revogarTodos($c, $id, $familiaAtual);
        SiteCodigo::invalidar($c, $id, SiteCodigo::SENHA);
        SiteAuditoria::registrar($c, $id, 'trocou_senha');
    }

    /**
     * Roda $fn com a conta travada, a sessão conferida e a senha atual certa, tudo na mesma transação.
     *
     * @template T
     * @param array<mixed> $param
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function comSenha(array $param, callable $fn)
    {
        $id = self::usuario($param);
        SiteLimite::consumir('senha', (string) $id, 5, self::QUARTO_DE_HORA);
        $certa = false;
        try {
            return SiteBanco::transacao(function (PDO $c) use ($param, $fn, &$certa) {
                $conta = SiteToken::travarSessao($c, $param['_site']);
                if (!password_verify(self::texto($param, 'senha'), $conta['senha_hash'])) {
                    throw new BusinessException('Senha incorreta.');
                }
                $certa = true;
                return $fn($c);
            });
        } finally {
            // Fora da transação: senha certa zera a contagem mesmo quando a operação é recusada por outro motivo.
            if ($certa) {
                SiteBanco::transacao(fn (PDO $c) => SiteLimite::zerar($c, 'senha', (string) $id));
            }
        }
    }

    /** @param array<mixed> $param */
    private static function usuario(array $param): int
    {
        return (int) $param['_site']['usuario_id'];
    }

    /** @param array<mixed> $param */
    private static function texto(array $param, string $campo): string
    {
        $valor = $param[$campo] ?? '';
        return is_string($valor) && mb_check_encoding($valor, 'UTF-8') && !str_contains($valor, "\0") ? $valor : '';
    }

    /** @param array<mixed> $param */
    private static function login(array $param): string
    {
        return strtolower(trim(self::texto($param, 'login')));
    }

    /** @param array<mixed> $param */
    private static function codigo(array $param): string
    {
        return (string) preg_replace('/\D/', '', self::texto($param, 'codigo'));
    }

    private static function codigoRecusado(): BusinessException
    {
        return new BusinessException('Código incorreto ou vencido. Confira ou peça outro.');
    }
}
