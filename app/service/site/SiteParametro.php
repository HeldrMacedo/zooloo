<?php

/** Parâmetros do site que o painel muda. O vendedor do site fica de fora: trocá-lo esconde os bilhetes já feitos. */
class SiteParametro
{
    public const SIM_NAO = [
        'site_aberto' => 'Site aberto', 'deposito_aberto' => 'Depósitos abertos',
        'aposta_quininha' => 'Quininha', 'aposta_seninha' => 'Seninha', 'aposta_lotinha' => 'Lotinha',
    ];
    /** Em centavos. */
    public const VALORES = [
        'deposito_minimo' => 'Depósito mínimo', 'deposito_maximo' => 'Depósito máximo', 'deposito_dia' => 'Depósito por dia, por pessoa',
        'saque_minimo' => 'Saque mínimo', 'saque_dia' => 'Saque por dia, por pessoa',
    ];
    public const PRAZO = 'saque_prazo_dias';
    /** Públicos, na tela Suporte do site. Vazio não aparece. */
    public const CONTATOS = ['suporte_email' => 'E-mail do suporte', 'suporte_telefone' => 'Telefone do suporte (celular vale como WhatsApp)'];

    /** Abrir expõe a operação em reais: só o Master. Fechar, qualquer operador. */
    private const SO_MASTER_ABRE = ['site_aberto', 'deposito_aberto'];

    /** @return array<string, string> */
    public static function ler(PDO $c, bool $travar = false): array
    {
        OperadorSite::exigir();
        $chaves = [...array_keys(self::SIM_NAO), ...array_keys(self::VALORES), ...array_keys(self::CONTATOS), self::PRAZO];
        $sql = 'SELECT chave, valor FROM parametro WHERE chave IN (' . implode(', ', array_fill(0, count($chaves), '?')) . ') ORDER BY chave' . ($travar ? ' FOR UPDATE' : '');
        return SiteBanco::rodar($c, $sql, $chaves)->fetchAll(PDO::FETCH_KEY_PAIR);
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
        if (!preg_match('/^\d{1,2}$/D', $novos[self::PRAZO]) || (int) $novos[self::PRAZO] < 1 || (int) $novos[self::PRAZO] > 30) {
            throw new BusinessException('Prazo do saque: informe de 1 a 30 dias úteis.');
        }
        if ((int) $novos['deposito_minimo'] > (int) $novos['deposito_maximo'] || (int) $novos['deposito_maximo'] > (int) $novos['deposito_dia']) {
            throw new BusinessException('Depósito: o mínimo não passa do máximo, nem o máximo do limite do dia.');
        }
        if ((int) $novos['saque_minimo'] > (int) $novos['saque_dia']) {
            throw new BusinessException('Saque: o mínimo não passa do limite do dia.');
        }
    }
}
