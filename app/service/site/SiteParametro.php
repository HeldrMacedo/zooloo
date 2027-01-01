<?php

/** Parâmetros do site que o painel muda. O vendedor do site fica de fora: trocá-lo esconde os bilhetes já feitos. */
class SiteParametro
{
    public const SIM_NAO = [
        'site_aberto' => 'Site aberto', 'deposito_aberto' => 'Depósitos abertos',
        'aposta_quininha' => 'Quininha', 'aposta_seninha' => 'Seninha', 'aposta_lotinha' => 'Lotinha',
        'comunidade_ativa' => 'Comunidade aberta',
    ];
    /** Em centavos. */
    public const VALORES = [
        'deposito_minimo' => 'Depósito mínimo', 'deposito_maximo' => 'Depósito máximo', 'deposito_dia' => 'Depósito por dia, por pessoa',
        'saque_minimo' => 'Saque mínimo', 'saque_dia' => 'Saque por dia, por pessoa',
    ];
    public const PRAZO = 'saque_prazo_dias';
    /** Inteiros: rótulo, mínimo e máximo. */
    public const INTEIROS = [
        self::PRAZO => ['Prazo do saque, em dias úteis', 1, 30],
        'palpite_antecedencia_min' => ['Publicar palpite até quantos minutos antes', 1, 720],
        'palpite_apagar_min' => ['Apagar palpite em até quantos minutos', 0, 60],
        'palpite_apagar_dia' => ['Palpites que a pessoa apaga por dia', 0, 50],
        'brinde_validade_dias' => ['Validade do brinde, em dias', 1, 60],
    ];
    public const POSICOES = [1, 2, 3];
    public const PREMIOS = ['nenhum' => 'Sem prêmio', 'credito' => 'Créditos no saldo', 'milhar' => 'Milhar brinde', 'centena' => 'Centena brinde', 'dezena' => 'Dezena brinde'];
    /** Públicos, na tela Suporte do site. Vazio não aparece. */
    public const CONTATOS = ['suporte_email' => 'E-mail do suporte', 'suporte_telefone' => 'Telefone do suporte (celular vale como WhatsApp)'];

    /** Abrir expõe a operação em reais: só o Master. Fechar, qualquer operador. */
    private const SO_MASTER_ABRE = ['site_aberto', 'deposito_aberto'];

    /** @return array<string, string> */
    public static function ler(PDO $c, bool $travar = false): array
    {
        OperadorSite::exigir();
        $chaves = [...array_keys(self::SIM_NAO), ...array_keys(self::VALORES), ...array_keys(self::CONTATOS), ...array_keys(self::INTEIROS), ...self::chavesDePremio()];
        $sql = 'SELECT chave, valor FROM parametro WHERE chave IN (' . implode(', ', array_fill(0, count($chaves), '?')) . ') ORDER BY chave' . ($travar ? ' FOR UPDATE' : '');
        return SiteBanco::rodar($c, $sql, $chaves)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return list<string> */
    public static function chavesDePremio(): array
    {
        return array_merge(...array_map(fn (int $p) => ["premio_{$p}_tipo", "premio_{$p}_valor"], self::POSICOES));
    }

    /** Muda quando qualquer parâmetro muda: a tela aberta antes não desfaz o que outro operador gravou. @param array<string, string> $valores */
    public static function versao(array $valores): string
    {
        ksort($valores);
        return hash('sha256', (string) json_encode($valores));
    }

    /** @param array<string, string> $novos todos os parâmetros, no formato do banco */
    public static function salvar(array $novos, string $versao): void
    {
        OperadorSite::exigir();
        SiteBanco::painel(function (PDO $c) use ($novos, $versao): void {
            $atuais = self::ler($c, true);
            if (!hash_equals(self::versao($atuais), $versao)) {
                throw new BusinessException('Os parâmetros mudaram enquanto a tela estava aberta. Recarregue e confira.');
            }
            self::validar($novos, $atuais);
            self::validarPremios($c, $novos, $atuais);
            foreach ($novos as $chave => $novo) {
                if ($novo === $atuais[$chave]) {
                    continue;
                }
                if ($novo === 'S' && in_array($chave, self::SO_MASTER_ABRE, true) && EscopoAcesso::perfil() !== EscopoAcesso::MASTER) {
                    throw new BusinessException('Só o Master abre o site ou os depósitos.');
                }
                SiteBanco::rodar($c, 'UPDATE parametro SET valor = ?, atualizado_em = now() WHERE chave = ?', [$novo, $chave]);
                OperadorSite::registrar($c, 'parametro', null, $chave, $atuais[$chave], $novo);
            }
        });
    }

    /**
     * @param array<string, string> $novos
     * @param array<string, string> $atuais
     */
    private static function validar(array $novos, array $atuais): void
    {
        if (array_diff_key($novos, $atuais) !== [] || array_diff_key($atuais, $novos) !== []) {
            throw new BusinessException('Parâmetro inválido.');
        }
        foreach (array_intersect_key(self::SIM_NAO, $novos) as $chave => $rotulo) {
            if (!in_array($novos[$chave], ['S', 'N'], true)) {
                throw new BusinessException("{$rotulo}: escolha Sim ou Não.");
            }
        }
        foreach (array_intersect_key(self::VALORES, $novos) as $chave => $rotulo) {
            if (!preg_match('/^\d{1,9}$/D', $novos[$chave]) || (int) $novos[$chave] < 100) {
                throw new BusinessException("{$rotulo}: informe de R$ 1,00 a R$ 9.999.999,99.");
            }
        }
        if ($novos['suporte_email'] !== '' && (strlen($novos['suporte_email']) > 120 || filter_var($novos['suporte_email'], FILTER_VALIDATE_EMAIL) === false)) {
            throw new BusinessException('E-mail do suporte: informe um e-mail válido ou deixe em branco.');
        }
        if (!preg_match('/^(|0800\d{6,7}|[1-9]{2}(9\d{8}|[2-5]\d{7}))$/D', $novos['suporte_telefone'])) {
            throw new BusinessException('Telefone do suporte: informe com DDD, um 0800 ou deixe em branco.');
        }
        foreach (self::INTEIROS as $chave => [$rotulo, $minimo, $maximo]) {
            if (!preg_match('/^\d{1,3}$/D', $novos[$chave]) || (int) $novos[$chave] < $minimo || (int) $novos[$chave] > $maximo) {
                throw new BusinessException("{$rotulo}: informe de {$minimo} a {$maximo}.");
            }
        }
        if ((int) $novos['deposito_minimo'] > (int) $novos['deposito_maximo'] || (int) $novos['deposito_maximo'] > (int) $novos['deposito_dia']) {
            throw new BusinessException('Depósito: o mínimo não passa do máximo, nem o máximo do limite do dia.');
        }
        if ((int) $novos['saque_minimo'] > (int) $novos['saque_dia']) {
            throw new BusinessException('Saque: o mínimo não passa do limite do dia.');
        }
    }

    /**
     * Prêmio do ranking. Só confere o que mudou: limite da modalidade que baixou depois não pode travar a tela inteira. Crédito é dinheiro
     * sem o segundo operador do ajuste de saldo, então só o Master o define.
     *
     * @param array<string, string> $novos
     * @param array<string, string> $atuais
     */
    private static function validarPremios(PDO $c, array $novos, array $atuais): void
    {
        foreach (self::POSICOES as $p) {
            [$tipo, $valor] = [$novos["premio_{$p}_tipo"], $novos["premio_{$p}_valor"]];
            if ([$tipo, $valor] === [$atuais["premio_{$p}_tipo"], $atuais["premio_{$p}_valor"]]) {
                continue;
            }
            if (!isset(self::PREMIOS[$tipo]) || !preg_match('/^\d{1,9}$/D', $valor)) {
                throw new BusinessException("Prêmio do {$p}º lugar: valor inválido.");
            }
            if (($tipo === 'nenhum') !== ((int) $valor === 0)) {
                throw new BusinessException("Prêmio do {$p}º lugar: informe o valor, ou zero quando não há prêmio.");
            }
            if ($tipo === 'credito' && EscopoAcesso::perfil() !== EscopoAcesso::MASTER) {
                throw new BusinessException('Só o Master define prêmio em créditos.');
            }
            if (isset(Brinde::TIPOS[$tipo])) {
                Brinde::validarValor($c, $tipo, (int) $valor);
            }
        }
    }
}
