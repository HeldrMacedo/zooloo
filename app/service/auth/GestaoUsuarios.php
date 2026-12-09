<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;

/**
 * Regras da tela Configurações › Usuários (UsuarioList/UsuarioForm), usada pelo Administrador.
 *
 * - O Administrador não vê nem edita usuários do grupo Master.
 * - Só atribui os grupos Administrador, Gerente e Vendedor (o Master também atribui Master).
 * - A tela mexe só nesses grupos: os outros grupos, unidades, programas e roles do usuário ficam
 *   como estão (quem mexe neles é o Master, em Administração › Usuários).
 *
 * Gerente e vendedor completos (cad_coletor/cad_vendedor) continuam nascendo em GerenteForm e
 * VendedorForm; aqui é o acesso (login, senha, ativo, grupos).
 */
class GestaoUsuarios
{
    public const GRUPOS_ADMIN = [
        SystemGroup::ADMIN_GROUP_ID,
        SystemGroup::GERENTE_GROUP_ID,
        SystemGroup::VENDEDOR_GROUP_ID,
    ];

    /** Tamanho da senha nos cadastros de gerente e vendedor (legado: minlength 3, maxlength 16). */
    public const SENHA_MIN = 3;
    public const SENHA_MAX = 16;

    /**
     * Login como o legado (UserService): sem espaços nas pontas e em minúsculas. O login é único
     * sem diferenciar maiúsculas (índice uq_system_users_login).
     */
    public static function normalizarLogin($login): string
    {
        return mb_strtolower(trim((string) $login));
    }

    /** Lança se outro usuário já usa o login, em qualquer caixa. Exige transação. */
    public static function exigirLoginLivre(string $login, ?int $user_id): void
    {
        $outro = SystemUser::newFromLogin($login);
        if ($outro && (int) $outro->id !== (int) $user_id) {
            throw new BusinessException('Já existe um usuário com este login.');
        }
    }

    public static function exigirTamanhoSenha(string $senha): void
    {
        $tamanho = mb_strlen($senha);
        if ($tamanho < self::SENHA_MIN || $tamanho > self::SENHA_MAX) {
            throw new BusinessException('A senha deve ter de ' . self::SENHA_MIN . ' a ' . self::SENHA_MAX . ' caracteres.');
        }
    }

    /** Grupos que o usuário logado pode atribuir. @return int[] */
    public static function gruposAtribuiveis(): array
    {
        if (EscopoAcesso::perfil() === EscopoAcesso::MASTER) {
            return array_merge([SystemGroup::MASTER_GROUP_ID], self::GRUPOS_ADMIN);
        }
        return self::GRUPOS_ADMIN;
    }

    /** @return array<int,string> id => nome, na ordem de gruposAtribuiveis. Exige transação. */
    public static function opcoesGrupos(): array
    {
        $opcoes = [];
        foreach (self::gruposAtribuiveis() as $id) {
            $grupo = SystemGroup::find($id);
            if ($grupo) {
                $opcoes[$id] = $grupo->name;
            }
        }
        return $opcoes;
    }

    /** Usuário do grupo Master? Exige transação. */
    public static function ehMaster(int $user_id): bool
    {
        return SystemUserGroup::where('system_user_id', '=', $user_id)
            ->where('system_group_id', '=', SystemGroup::MASTER_GROUP_ID)
            ->count() > 0;
    }

    /** Administrador tentando abrir/alterar um Master: responde como se não existisse. */
    public static function exigirVisivel(int $user_id): void
    {
        if (EscopoAcesso::perfil() !== EscopoAcesso::MASTER && self::ehMaster($user_id)) {
            throw new BusinessException('Usuário não encontrado.');
        }
    }

    /** Critério da listagem: sem os usuários Master, salvo para o próprio Master. */
    public static function criteriaLista(): TCriteria
    {
        $criteria = new TCriteria;
        if (EscopoAcesso::perfil() !== EscopoAcesso::MASTER) {
            $criteria->add(new TFilter('id', 'NOT IN',
                '(SELECT system_user_id FROM system_user_group WHERE system_group_id = ' . SystemGroup::MASTER_GROUP_ID . ')'));
        }
        return $criteria;
    }

    /** Grupos atribuíveis que o usuário tem hoje. Exige transação. @return int[] */
    public static function gruposDoUsuario(int $user_id): array
    {
        $ids = [];
        foreach (SystemUserGroup::where('system_user_id', '=', $user_id)->load() as $ug) {
            if (in_array((int) $ug->system_group_id, self::gruposAtribuiveis(), true)) {
                $ids[] = (int) $ug->system_group_id;
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Troca os grupos atribuíveis do usuário pelos escolhidos; os outros grupos ficam. Grupo fora
     * de gruposAtribuiveis() é recusado (POST forjado). Exige transação.
     *
     * @param int[] $grupos
     */
    public static function gravarGrupos(int $user_id, array $grupos, ?int $logado = null): void
    {
        $grupos = array_values(array_unique(array_map('intval', array_filter($grupos))));
        $permitidos = self::gruposAtribuiveis();

        if (!$grupos) {
            throw new BusinessException('Escolha ao menos um perfil.');
        }
        foreach ($grupos as $g) {
            if (!in_array($g, $permitidos, true)) {
                throw new BusinessException('Perfil não permitido.');
            }
        }
        if ($logado !== null && $logado === $user_id
            && in_array(SystemGroup::MASTER_GROUP_ID, self::gruposDoUsuario($user_id), true)
            && !in_array(SystemGroup::MASTER_GROUP_ID, $grupos, true)) {
            throw new BusinessException('O Master não pode tirar o próprio perfil Master.');
        }

        $conn = TTransaction::get();
        $in = implode(',', $permitidos);
        $conn->prepare("DELETE FROM system_user_group WHERE system_user_id = :u AND system_group_id IN ({$in})")
             ->execute([':u' => $user_id]);

        $user = new SystemUser($user_id);
        foreach ($grupos as $g) {
            $user->addSystemUserGroup(new SystemGroup($g));
        }
    }
}
