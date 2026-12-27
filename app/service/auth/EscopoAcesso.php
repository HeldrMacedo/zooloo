<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Database\TTransaction;
use Adianti\Registry\TSession;

/**
 * Perfil e escopo de dados do usuário logado no painel web.
 *
 * O Adianti libera tela por classe (system_program) e não sabe de quem é cada registro. Esta
 * classe responde "quais áreas este usuário enxerga" e "quais métodos ele pode chamar" para o
 * perfil Gerente, que só vê as áreas dele (`cfg_coletor_area`, uma área tem no máximo um
 * gerente). Master e Administrador não têm restrição, mesmo que também estejam no grupo Gerente.
 *
 * Recalculado a cada requisição (decisão D5): mudar a área de um gerente vale na hora, sem
 * relogin. O cache é só da requisição atual.
 *
 * Doc: docs/design-docs/permissoes.md
 */
class EscopoAcesso
{
    public const MASTER   = 'master';
    public const ADMIN    = 'admin';
    public const GERENTE  = 'gerente';
    public const VENDEDOR = 'vendedor';
    public const OUTRO    = 'outro';

    public const MSG_FORA = 'Registro fora da sua área.';

    /** Métodos que não gravam nada; os únicos liberados nas telas somente leitura do gerente. */
    public const METODOS_LEITURA = [
        '', 'onReload', 'onSearch', 'onClear', 'onClearFilters', 'show', 'onShowCurtainFilters',
        'onChangeLimit', 'onLoad', 'onView', 'onFecharModal',
    ];

    /**
     * Telas que o gerente abre só para consultar (cadastros globais da banca e ações que valem
     * para todas as áreas). Qualquer método fora de METODOS_LEITURA é negado em
     * SystemPermission::checkPermission, e os botões dessas ações somem/ficam desabilitados.
     */
    public const SOMENTE_LEITURA_GERENTE = [
        'GerenteList',
        'ExtracaoList', 'ModalidadeList', 'ResultadoList', 'InstantaneaModalidadeList',
        'LotinhaExtracaoList', 'LotinhaModalidadeList', 'LotinhaResultadoList',
        'QuininhaExtracaoList', 'QuininhaModalidadeList', 'QuininhaResultadoList',
        'SeninhaExtracaoList', 'SeninhaModalidadeList', 'SeninhaResultadoList',
        'VendasPorSorteioList', 'DescarregoList',
    ];

    /** O vendedor usa o app: no painel só abre estas telas, mesmo que o grupo dele receba outras. */
    public const TELAS_VENDEDOR = ['WelcomeView', 'SystemProfileView', 'SystemProfileForm'];

    /** Exclusões genéricas de TStandardList, negadas ao gerente em qualquer tela. */
    public const METODOS_EXCLUSAO_HERDADOS = ['Delete', 'deleteCollection', 'onDeleteCollection'];

    /** @var array<string,array>|null cache da requisição, por userid */
    private static array $cache = [];

    /** Zera o cache (testes e troca de usuário na mesma requisição). */
    public static function limparCache(): void
    {
        self::$cache = [];
    }

    public static function perfil(): string
    {
        return self::dados()['perfil'];
    }

    /** true quando os dados precisam ser filtrados pelas áreas do usuário (gerente). */
    public static function restrito(): bool
    {
        return self::dados()['areas'] !== null;
    }

    /** Áreas visíveis; null = sem restrição. Lista vazia = não vê nada. @return int[]|null */
    public static function areaIds(): ?array
    {
        return self::dados()['areas'];
    }

    /** Vendedores das áreas visíveis; null = sem restrição. @return int[]|null */
    public static function vendedorIds(): ?array
    {
        $d = self::dados();
        if ($d['areas'] === null) {
            return null;
        }
        if (!array_key_exists('vendedores', $d)) {
            $d['vendedores'] = self::comConexao(fn (PDO $c) => self::vendedoresDasAreas($c, $d['areas']));
            self::$cache[self::chave()] = $d;
        }
        return $d['vendedores'];
    }

    /** coletor_id do gerente logado (cad_coletor), se houver. */
    public static function coletorId(): ?int
    {
        return self::dados()['coletor_id'];
    }

    /**
     * Condição SQL "coluna IN (...)" para o WHERE das listagens, ou null sem restrição. Sem área
     * nenhuma devolve "1 = 0". Os valores entram em $params com nomes :escopo_N.
     */
    public static function condicaoArea(string $coluna, array &$params): ?string
    {
        return self::condicaoIn($coluna, self::areaIds(), $params);
    }

    public static function condicaoVendedor(string $coluna, array &$params): ?string
    {
        return self::condicaoIn($coluna, self::vendedorIds(), $params);
    }

    /** Critério para TDBCombo/TRepository de Area (só UX; a consulta também filtra). */
    public static function criteriaArea(string $coluna = 'area_id'): ?TCriteria
    {
        return self::criteriaIn($coluna, self::areaIds());
    }

    /** Critério para Vendedor (cad_vendedor tem area_id). */
    public static function criteriaVendedor(string $coluna = 'area_id'): ?TCriteria
    {
        return self::criteriaIn($coluna, self::areaIds());
    }

    /** Aplica o escopo de área num critério existente (TStandardList::setCriteria etc.). */
    public static function aplicarArea(TCriteria $criteria, string $coluna = 'area_id'): TCriteria
    {
        $areas = self::areaIds();
        if ($areas !== null) {
            $criteria->add(new TFilter($coluna, 'IN', $areas ?: [0]));
        }
        return $criteria;
    }

    public static function podeArea($area_id): bool
    {
        $areas = self::areaIds();
        return $areas === null || in_array((int) $area_id, $areas, true);
    }

    public static function exigirArea($area_id): void
    {
        if (!self::podeArea($area_id)) {
            throw new BusinessException(self::MSG_FORA);
        }
    }

    /** Lança se o vendedor não está numa área visível. */
    public static function exigirVendedor($vendedor_id): void
    {
        if (!self::restrito()) {
            return;
        }
        if (!in_array((int) $vendedor_id, self::vendedorIds(), true)) {
            throw new BusinessException(self::MSG_FORA);
        }
    }

    /** Regra extra de SystemPermission para a classe, com ou sem método. */
    public static function telaLiberada($classe): bool
    {
        return self::perfil() !== self::VENDEDOR || in_array($classe, self::TELAS_VENDEDOR, true);
    }

    /**
     * Regra extra de SystemPermission: nas telas somente leitura do gerente, só métodos de
     * consulta. Os outros perfis não têm restrição aqui.
     */
    public static function metodoLiberado($classe, $metodo): bool
    {
        // Métodos PHP não diferenciam maiúsculas: "ONINLINEEDIT" chama onInlineEdit. Compara
        // sempre em minúsculas para a URL não contornar as listas abaixo.
        $metodo = strtolower((string) $metodo);
        $lower = fn (array $lista) => array_map('strtolower', $lista);

        // onInlineEdit (herdado de TStandardList) grava qualquer campo de qualquer registro pela
        // URL. Nenhuma tela de negócio usa edição inline: só o Master (telas do template).
        if ($metodo === 'oninlineedit' && self::perfil() !== self::MASTER) {
            return false;
        }

        if (self::perfil() !== self::GERENTE) {
            return true;
        }
        // Delete/deleteCollection (herdados) excluem por key sem olhar escopo. Exclusão que o
        // gerente pode fazer é implementada na tela, com EscopoAcesso::exigir*.
        if (in_array($metodo, $lower(self::METODOS_EXCLUSAO_HERDADOS), true)) {
            return false;
        }
        if (in_array($classe, self::SOMENTE_LEITURA_GERENTE, true)) {
            return in_array($metodo, $lower(self::METODOS_LEITURA), true);
        }
        return true;
    }

    /** Lança se o usuário for gerente (ações que só Master/Administrador fazem). */
    public static function exigirSemRestricao(): void
    {
        if (self::restrito()) {
            throw new BusinessException('Ação não permitida para o seu perfil.');
        }
    }

    /**
     * Áreas de um gerente (cfg_coletor_area ativa). Usa a conexão dada (pode ser a transação do
     * chamador). @return int[]
     */
    public static function areasDoColetor(PDO $conn, int $coletor_id): array
    {
        $stmt = $conn->prepare(
            'SELECT area_id FROM cfg_coletor_area WHERE coletor_id = :cid AND ativo ORDER BY area_id'
        );
        $stmt->execute([':cid' => $coletor_id]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Vendedores (ativos ou não) das áreas. @param int[] $areas @return int[] */
    public static function vendedoresDasAreas(PDO $conn, array $areas): array
    {
        if (!$areas) {
            return [];
        }
        $in = implode(',', array_map('intval', $areas));
        return array_map('intval', $conn->query(
            "SELECT vendedor_id FROM cad_vendedor WHERE area_id IN ({$in}) ORDER BY vendedor_id"
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function chave(): string
    {
        return (string) (TSession::getValue('userid') ?? '');
    }

    /** @return array{perfil:string, areas:?array, coletor_id:?int} */
    private static function dados(): array
    {
        $chave = self::chave();
        if (!isset(self::$cache[$chave])) {
            self::$cache[$chave] = $chave === ''
                // Sem usuário logado não há tela aberta (SystemPermission barra antes); CLI/testes.
                ? ['perfil' => self::OUTRO, 'areas' => null, 'coletor_id' => null]
                : self::comConexao(fn (PDO $c) => self::calcular($c, (int) $chave));
        }
        return self::$cache[$chave];
    }

    /** @return array{perfil:string, areas:?array, coletor_id:?int} */
    public static function calcular(PDO $conn, int $userid): array
    {
        $stmt = $conn->prepare('SELECT system_group_id FROM system_user_group WHERE system_user_id = :u');
        $stmt->execute([':u' => $userid]);
        $grupos = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (in_array(SystemGroup::MASTER_GROUP_ID, $grupos, true)) {
            return ['perfil' => self::MASTER, 'areas' => null, 'coletor_id' => null];
        }
        if (in_array(SystemGroup::ADMIN_GROUP_ID, $grupos, true)) {
            return ['perfil' => self::ADMIN, 'areas' => null, 'coletor_id' => null];
        }
        if (in_array(SystemGroup::GERENTE_GROUP_ID, $grupos, true)) {
            $stmt = $conn->prepare(
                "SELECT coletor_id FROM cad_coletor WHERE usuario_id = :u AND ativo = 'S' ORDER BY coletor_id LIMIT 1"
            );
            $stmt->execute([':u' => $userid]);
            $coletor = $stmt->fetchColumn();
            // Gerente sem cadastro ativo vê nada, nunca tudo.
            return [
                'perfil'     => self::GERENTE,
                'areas'      => $coletor ? self::areasDoColetor($conn, (int) $coletor) : [],
                'coletor_id' => $coletor ? (int) $coletor : null,
            ];
        }
        $perfil = in_array(SystemGroup::VENDEDOR_GROUP_ID, $grupos, true) ? self::VENDEDOR : self::OUTRO;
        return ['perfil' => $perfil, 'areas' => null, 'coletor_id' => null];
    }

    /** Conexão própria (transação aninhada), para não depender de transação aberta pelo chamador. */
    private static function comConexao(callable $fn)
    {
        $conn = TTransaction::open('permission');
        try {
            $resultado = $fn($conn);
            TTransaction::close();
            return $resultado;
        } catch (Throwable $e) {
            TTransaction::rollback();
            throw $e;
        }
    }

    private static function condicaoIn(string $coluna, ?array $ids, array &$params): ?string
    {
        if ($ids === null) {
            return null;
        }
        if (!$ids) {
            return '1 = 0';
        }
        $nomes = [];
        foreach ($ids as $id) {
            $nome = ':escopo_' . count($params);
            while (array_key_exists($nome, $params)) {
                $nome .= '_';
            }
            $params[$nome] = (int) $id;
            $nomes[] = $nome;
        }
        return $coluna . ' IN (' . implode(', ', $nomes) . ')';
    }

    private static function criteriaIn(string $coluna, ?array $ids): ?TCriteria
    {
        if ($ids === null) {
            return null;
        }
        $criteria = new TCriteria;
        $criteria->add(new TFilter($coluna, 'IN', $ids ?: [0]));
        return $criteria;
    }
}
