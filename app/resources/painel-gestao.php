<?php
$mov = $painel['movimento'];
$historico = $painel['historico'];
$total = $mov['total'];
$esc = static fn($valor) => htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
$moeda = static fn($valor) => Dinheiro::de($valor)->formatar();
$numero = static fn($valor) => number_format((int) $valor, 0, ',', '.');
$metricas = [
    'vendas' => 'Vendas', 'comissoes' => 'Comissões', 'premios' => 'Prêmios apurados',
    'pagos' => 'Prêmios pagos', 'saldo' => 'Saldo operacional',
    'bilhetes' => 'Bilhetes', 'apostas' => 'Apostas',
];
$formatar = static fn($campo, $valor) => in_array($campo, ['apostas', 'bilhetes'], true)
    ? $numero($valor) : $moeda($valor);
$dias = new DatePeriod(new DateTimeImmutable($painel['inicio']), new DateInterval('P1D'),
    new DateTimeImmutable($painel['fim']), DatePeriod::INCLUDE_END_DATE);
$posicoes = [0 => 'Todos'];
for ($i = 1; $i <= 10; $i++) {
    $posicoes[$i] = $i . 'º';
}
$series = array_diff_key($metricas, ['saldo' => true]);
$maximos = [];
$pico = null;
foreach ($dias as $dia) {
    $linha = $mov['dias'][$dia->format('Y-m-d')] ?? [];
    foreach ($series as $campo => $titulo) {
        $valor = $linha[$campo] ?? 0;
        if ($valor > ($maximos[$campo] ?? 0)) {
            $maximos[$campo] = $valor;
            if ($campo === 'apostas') {
                $pico = $dia;
            }
        }
    }
}
$opcoes = static function ($nome, $itens) use ($painel, $esc) {
    foreach ($itens as $id => $texto) {
        $ativo = $painel[$nome] === $id ? ' selected' : '';
        echo '<option value="' . (int) $id . '"' . $ativo . '>' . $esc($texto) . '</option>';
    }
};
?>
<style>
.zbi { display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; min-width:0; --accent:var(--bs-primary,#2468d6) }
.zbi .card { padding:1rem; min-width:0; margin:0 }
.zbi h2 { font-size:1.07rem; font-weight:600; margin:0 0 .5rem }
.zbi .filters, .zbi .cards { display:flex; gap:.75rem; flex-wrap:wrap; align-items:end }
.zbi label { flex:1 1 140px; font-size:.85rem; min-width:0 }
.zbi .cards { align-items:stretch }
.zbi .kpi { font-size:1.2rem; margin-right:.35rem }
.zbi .ranks { align-items:start }
.zbi .cards .card { flex:1 1 155px; gap:.35rem }
.zbi .cards strong { font-size:1.24rem; overflow-wrap:anywhere }
.zbi .cards .balance { background:var(--bs-primary-bg-subtle); color:var(--bs-primary-text-emphasis) }
.zbi .columns { display:grid; gap:1rem; grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr)) }
.zbi table { margin:0; font-size:.88rem; font-variant-numeric:tabular-nums; white-space:nowrap; text-align:right }
.zbi tr > :first-child { text-align:left }
.zbi .scroll { overflow:auto; max-height:340px }
.zbi th { position:sticky; top:0; background:var(--bs-body-bg); z-index:1 }
.zbi .trend { display:flex; gap:3px; overflow:auto; padding:.5rem 0 }
.zbi .day { flex:1 0 31px; text-align:center; font-size:.68rem }
.zbi .bar { height:125px; display:flex; align-items:end; justify-content:center; border-bottom:1px solid var(--bs-border-color) }
.zbi .bar span { width:65%; max-width:54px; background:var(--accent); border-radius:4px 4px 0 0 }
.zbi .day:hover span { background:var(--bs-teal) }
.zbi .share { height:4px; border-radius:3px; background:var(--accent) }
.zbi summary { cursor:pointer; color:var(--bs-link-color); padding:.6rem 0 }
</style>
<section class="zbi">
    <form action="index.php" method="get" class="card">
        <input type="hidden" name="class" value="WelcomeView">
        <h1 class="h4">Visão geral</h1>
        <div class="filters">
            <label>De<input class="form-control" type="date" required name="inicio" value="<?= $painel['inicio'] ?>"></label>
            <label>Até<input class="form-control" type="date" required name="fim" value="<?= $painel['fim'] ?>"></label>
            <label>Modalidade · movimento
                <select class="form-select" name="modalidade"><?php $opcoes('modalidade', [0=>'Todas'] + $painel['modalidades']); ?></select>
            </label>
            <label>Extração · histórico
                <select class="form-select" name="extracao"><?php $opcoes('extracao', [0 => 'Todas', -1 => 'Só regulares'] + $painel['extracoes']); ?></select>
            </label>
            <label>Prêmio · histórico
                <select class="form-select" name="posicao"><?php $opcoes('posicao', $posicoes); ?></select>
            </label>
            <button class="btn btn-primary" type="submit">Aplicar</button>
            <a class="btn btn-outline-secondary" href="index.php?class=WelcomeView">Últimos 14 dias</a>
        </div>
    </form>
    <div class="cards">
        <?php foreach (array_slice($metricas, 0, 5) as $campo => $titulo): ?>
            <div class="card <?= $campo === 'saldo' ? 'balance' : '' ?>">
                <small><?= $titulo ?></small><strong><?= $formatar($campo, $total[$campo]) ?></strong>
            </div>
        <?php endforeach ?>
    </div>
    <div class="columns">
        <article class="card">
            <h2>Movimento diário</h2>
            <div class="mb-2">
                <strong class="kpi"><?= $numero($total['bilhetes']) ?></strong> bilhetes ·
                <strong class="kpi"><?= $numero($total['apostas']) ?></strong> apostas
            </div>
            <?php if (!$mov['dias']): ?>
                <p class="text-muted">Sem vendas ou pagamentos no período.</p>
            <?php else: ?>
                <select class="form-select" aria-label="Indicador do gráfico"
                    onchange="for (const day of this.parentNode.querySelectorAll('.day')) {
                        const [label, height] = JSON.parse(day.dataset.values)[this.value];
                        day.title = label;
                        day.querySelector('span').style.height = height + '%';
                    }">
                    <?php foreach ($series as $campo => $titulo): ?>
                        <option value="<?= $campo ?>"><?= $titulo ?> · Máx. <?= $formatar($campo, $maximos[$campo] ?? 0) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="trend">
                    <?php foreach ($dias as $dia):
                        $linha = $mov['dias'][$dia->format('Y-m-d')] ?? [];
                        $valores = [];
                        foreach ($series as $campo => $titulo) {
                            $valor = $linha[$campo] ?? 0;
                            $valores[$campo] = [
                                $dia->format('d/m/Y') . ' · ' . $formatar($campo, $valor),
                                100 * $valor / ($maximos[$campo] ?? 1),
                            ];
                        } ?>
                        <div class="day" data-values="<?= $esc(json_encode($valores)) ?>" title="<?= $valores['vendas'][0] ?>">
                            <div class="bar"><span style="height:<?= $valores['vendas'][1] ?>%"></span></div>
                            <?= $dia->format('d/m') ?>
                        </div>
                    <?php endforeach ?>
                </div>
                <?php if ($pico): ?>
                    <small>Maior volume em <?= $pico->format('d/m/Y') ?> · <?= $numero($maximos['apostas']) ?> apostas</small>
                <?php endif ?>
            <?php endif ?>
        </article>
        <article class="card">
            <h2>Vendas por modalidade</h2>
            <div class="scroll">
                <table class="table table-sm">
                    <thead><tr><th>Modalidade</th><th>Apostas</th><th>Vendas</th><th>Participação</th></tr></thead>
                    <tbody>
                    <?php foreach ($mov['modalidades'] as $id => $linha):
                        if (!$linha['apostas']) continue;
                        $parte = $total['vendas'] > 0 ? 100 * $linha['vendas'] / $total['vendas'] : 0; ?>
                        <tr><td><?= $esc($painel['modalidades'][$id]) ?></td><td><?= $numero($linha['apostas']) ?></td>
                            <td><?= $moeda($linha['vendas']) ?></td><td><?= number_format($parte, 1, ',', '.') ?>%
                            <div class="share" style="width:<?= $parte ?>%"></div></td></tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
                <?php if (!$total['apostas']): ?><p class="text-muted">Sem vendas no período.</p><?php endif ?>
            </div>
        </article>
    </div>
    <article class="card">
        <small>Movimento de bilhetes JB e derivados. Cada item por sorteio conta como uma aposta.
            Vendas, comissões e prêmios apurados seguem a data de venda dos bilhetes ativos.
            O saldo desconta das vendas as comissões e os prêmios pagos na data do pagamento ou, sem essa data, na da venda.</small>
        <?php if ($mov['dias']): ?>
        <details><summary>Conferir valores por dia</summary>
            <div class="scroll"><table class="table table-sm">
                <thead><tr><th>Dia</th><?php foreach ($metricas as $titulo): ?><th><?= $titulo ?></th><?php endforeach ?></tr></thead>
                <tbody><?php foreach ($dias as $dia): ?>
                    <tr><td><?= $dia->format('d/m/Y') ?></td>
                        <?php foreach ($metricas as $campo => $titulo): ?>
                        <td><?= $formatar($campo, $mov['dias'][$dia->format('Y-m-d')][$campo] ?? 0) ?></td>
                        <?php endforeach ?>
                    </tr>
                <?php endforeach ?></tbody>
            </table></div>
        </details>
        <?php endif ?>
    </article>
    <article class="card">
        <h2>Histórico do Jogo do Bicho</h2>
        <p class="text-muted">Por data do sorteio · <?= $numero($historico['total']['sorteios']) ?> sorteios encerrados
            (<?= $numero($historico['total']['instantaneos']) ?> instantâneos) · <?= $numero($historico['total']['quantidade']) ?> posições analisadas</p>
        <?php if (!$historico['total']['quantidade']): ?>
            Sem resultados para estes filtros.
        <?php else: ?>
        <div class="columns ranks">
            <?php foreach (['dezena'=>'Dezena', 'milhar'=>'Milhar', 'grupo'=>'Grupo'] as $tipo => $titulo): ?>
            <table class="table table-sm">
                <thead><tr><th><?= $titulo ?> · Top 10</th><th>Ocorrências</th></tr></thead>
                <tbody><?php foreach ($historico[$tipo] as $chave => $vezes): ?>
                    <tr><td><?= $esc($chave) ?> <?= $tipo === 'grupo' ? ResultadoSorteio::BICHOS[(int) $chave] : '' ?></td>
                        <td><?= $numero($vezes) ?></td></tr>
                <?php endforeach ?></tbody>
            </table>
            <?php endforeach ?>
        </div>
        <?php endif ?>
    </article>
</section>
