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
$picos = [];
foreach ($dias as $dia) {
    $linha = $mov['dias'][$dia->format('Y-m-d')] ?? [];
    foreach ($series as $campo => $titulo) {
        $valor = $linha[$campo] ?? 0;
        if ($valor > ($maximos[$campo] ?? 0)) {
            $maximos[$campo] = $valor;
            $picos[$campo] = $dia;
        }
    }
}
$legenda = static fn($campo) => isset($picos[$campo])
    ? 'Maior dia: ' . $picos[$campo]->format('d/m') . ', ' . $formatar($campo, $maximos[$campo]) . '.'
    : 'Sem ' . mb_strtolower($series[$campo]) . ' no período.';
$diaPico = static fn($campo) => isset($picos[$campo]) ? $picos[$campo]->format('Y-m-d') : '';
$longo = iterator_count($dias) > 31; // o número do dia sozinho se repetiria
$unidade = (string) TSession::getValue('userunitname');
$opcoes = static function ($nome, $itens) use ($painel, $esc) {
    foreach ($itens as $id => $texto) {
        $ativo = $painel[$nome] === $id ? ' selected' : '';
        echo '<option value="' . (int) $id . '"' . $ativo . '>' . $esc($texto) . '</option>';
    }
};
?>
<style>
.zbi { display:grid; grid-template-columns:minmax(0,1fr); gap:20px; min-width:0 }
.zbi h1 { font-size:32px; line-height:1.1; margin:0 }
.zbi h2 { font-size:20px; line-height:1.3; margin:0 }
.zbi p { margin:0 }
.zbi .topo { display:flex; flex-wrap:wrap; gap:16px; align-items:end; justify-content:space-between; padding-top:8px }
.zbi .campos { display:flex; flex-wrap:wrap; gap:12px; align-items:end }
.zbi label { flex:1 1 140px; font-size:14px; font-weight:500; min-width:0 }
.zbi label .form-control, .zbi label .form-select { margin-top:6px }
.zbi .filtros { flex:1 0 100% }
.zbi .filtros label { flex:1 1 180px }
.zbi summary { cursor:pointer; color:var(--bs-link-color); font-weight:500; padding:10px 0; width:fit-content }
.zbi .cards { display:flex; flex-wrap:wrap; gap:12px }
.zbi .cards .card { flex:1 1 170px; box-sizing:border-box; min-width:0; margin:0; padding:20px; gap:8px; border-radius:20px; container-type:inline-size }
.zbi .cards .card > span { font-size:14px; font-weight:500 }
.zbi .cards strong { font-size:clamp(18px,13cqi,24px); font-weight:600; line-height:1.05; white-space:nowrap; font-variant-numeric:tabular-nums }
.zbi .cards .milhao { font-size:clamp(14px,10.5cqi,24px) }
.zbi .cards strong small { font-size:max(14px,.625em); font-weight:600 }
.zbi .cards .saldo { background:var(--zoo-destaque); border-color:var(--zoo-destaque); color:var(--zoo-on-destaque) }
.zbi .colunas { display:grid; gap:16px; grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr)) }
.zbi article.card { min-width:0; margin:0; padding:24px; gap:16px; border-radius:24px }
.zbi .titulo { display:flex; flex-wrap:wrap; gap:8px 16px; align-items:center; justify-content:space-between }
.zbi .titulo select { width:auto }
.zbi .trend { display:flex; gap:clamp(4px,1vw,10px); height:326px; overflow-x:auto }
.zbi .day { flex:1 0 18px; display:flex; flex-direction:column; justify-content:end; align-items:center; gap:8px; font-size:14px; font-variant-numeric:tabular-nums }
.zbi .longo .day { flex-basis:40px }
.zbi .bar { flex:1; width:100%; max-width:54px; display:flex; align-items:end }
.zbi .longo .bar { max-width:27px }
.zbi .bar span { width:100%; background:var(--zoo-grafico); border-radius:var(--zoo-radius-pill) }
.zbi .maior .bar span { background:var(--zoo-destaque) }
.zbi .scroll { overflow:auto; max-height:380px }
.zbi .table { margin:0; font-size:15px; font-variant-numeric:tabular-nums; white-space:nowrap; text-align:right }
.zbi tr > :first-child { text-align:left }
.zoo-shell .zbi .table > thead > tr > th { position:sticky; top:0; z-index:1; padding:0 0 10px 16px; background:var(--zoo-surface); border-bottom-color:var(--zoo-brand-500) }
.zoo-shell .zbi .table > tbody > tr > td { padding:14px 0 14px 16px }
.zoo-shell .zbi .table > * > tr > :first-child { padding-left:0 }
.zoo-shell .zbi .table > tbody > tr > :first-child { font-weight:500 }
@media (max-width:767.98px) {
    .zbi .table { font-size:14px }
    .zoo-shell .zbi .table > thead > tr > th, .zoo-shell .zbi .table > tbody > tr > td { padding-left:10px }
    .zoo-shell .zbi .table > * > tr > :first-child { padding-left:0; white-space:normal }
}
.zbi .ranks { grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr)); gap:24px 32px; align-items:start }
.zbi .totais { display:flex; flex-wrap:wrap; gap:8px 32px }
.zbi .totais strong { font-size:20px; font-weight:600; font-variant-numeric:tabular-nums }
</style>
<section class="zbi">
    <form action="index.php" method="get" class="topo">
        <input type="hidden" name="class" value="WelcomeView">
        <div>
            <h1>Visão geral</h1>
            <?php if ($unidade !== ''): ?><p class="text-muted mt-1"><?= $esc($unidade) ?></p><?php endif ?>
        </div>
        <div class="campos">
            <label>De<input class="form-control" type="date" required name="inicio" value="<?= $painel['inicio'] ?>"></label>
            <label>Até<input class="form-control" type="date" required name="fim" value="<?= $painel['fim'] ?>"></label>
            <button class="btn btn-primary" type="submit">Aplicar</button>
        </div>
        <details class="filtros"<?= $painel['modalidade'] || $painel['extracao'] || $painel['posicao'] ? ' open' : '' ?>>
            <summary>Mais filtros</summary>
            <div class="campos">
                <label>Modalidade do movimento
                    <select class="form-select" name="modalidade"><?php $opcoes('modalidade', [0=>'Todas'] + $painel['modalidades']); ?></select>
                </label>
                <label>Extração do histórico
                    <select class="form-select" name="extracao"><?php $opcoes('extracao', [0 => 'Todas', -1 => 'Só regulares'] + $painel['extracoes']); ?></select>
                </label>
                <label>Prêmio do histórico
                    <select class="form-select" name="posicao"><?php $opcoes('posicao', $posicoes); ?></select>
                </label>
                <a class="btn btn-outline-secondary" href="index.php?class=WelcomeView">Últimos 14 dias</a>
            </div>
        </details>
    </form>
    <div class="cards">
        <?php foreach (array_slice($metricas, 0, 5) as $campo => $titulo):
            $valor = $formatar($campo, $total[$campo]); ?>
            <div class="card <?= $campo === 'saldo' ? 'saldo' : '' ?>">
                <span><?= $titulo ?></span><strong<?= strlen($valor) > 13 ? ' class="milhao"' : '' ?>><?= str_replace('R$', '<small>R$</small>', $valor) ?></strong>
            </div>
        <?php endforeach ?>
    </div>
    <div class="colunas">
        <article class="card">
            <div class="titulo">
                <h2 id="zbi-grafico">Movimento por dia</h2>
                <?php if ($mov['dias']): ?>
                <select class="form-select" aria-label="Indicador do gráfico"
                    onchange="const card = this.closest('article'), opcao = this.selectedOptions[0];
                    for (const day of card.querySelectorAll('.day')) {
                        const [label, height] = JSON.parse(day.dataset.values)[this.value];
                        day.title = label;
                        day.querySelector('.bar span').style.height = height + '%';
                        day.classList.toggle('maior', day.dataset.dia === opcao.dataset.dia);
                    }
                    card.querySelector('#zbi-legenda').textContent = opcao.dataset.legenda;">
                    <?php foreach ($series as $campo => $titulo): ?>
                        <option value="<?= $campo ?>" data-dia="<?= $diaPico($campo) ?>" data-legenda="<?= $esc($legenda($campo)) ?>"><?= $titulo ?></option>
                    <?php endforeach ?>
                </select>
                <?php endif ?>
            </div>
            <?php if (!$mov['dias']): ?>
                <p class="text-muted">Sem vendas ou pagamentos no período.</p>
            <?php else: ?>
                <div class="trend<?= $longo ? ' longo' : '' ?>" role="img" aria-labelledby="zbi-grafico zbi-legenda">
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
                        <div class="day<?= $dia->format('Y-m-d') === $diaPico('vendas') ? ' maior' : '' ?>" data-dia="<?= $dia->format('Y-m-d') ?>" data-values="<?= $esc(json_encode($valores)) ?>" title="<?= $valores['vendas'][0] ?>">
                            <div class="bar"><span style="height:<?= $valores['vendas'][1] ?>%"></span></div>
                            <?= $dia->format($longo ? 'd/m' : 'd') ?>
                        </div>
                    <?php endforeach ?>
                </div>
                <p id="zbi-legenda" aria-live="polite"><?= $esc($legenda('vendas')) ?></p>
            <?php endif ?>
        </article>
        <article class="card">
            <h2>Vendas por modalidade</h2>
            <?php if (!$total['apostas']): ?>
                <p class="text-muted">Sem vendas no período.</p>
            <?php else: ?>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Modalidade</th><th>Apostas</th><th>Vendas, R$</th><th>Parte</th></tr></thead>
                    <tbody>
                    <?php foreach ($mov['modalidades'] as $id => $linha):
                        if (!$linha['apostas']) continue;
                        $parte = $total['vendas'] > 0 ? 100 * $linha['vendas'] / $total['vendas'] : 0; ?>
                        <tr><td><?= $esc($painel['modalidades'][$id]) ?></td><td><?= $numero($linha['apostas']) ?></td>
                            <td><?= str_replace('R$ ', '', $moeda($linha['vendas'])) ?></td><td><?= number_format($parte, 1, ',', '.') ?>%</td></tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php endif ?>
        </article>
    </div>
    <article class="card">
        <h2>Detalhes do período</h2>
        <div class="totais">
            <span><strong><?= $numero($total['bilhetes']) ?></strong> bilhetes</span>
            <span><strong><?= $numero($total['apostas']) ?></strong> apostas</span>
        </div>
        <p class="text-muted">Movimento de bilhetes JB e derivados. Cada item por sorteio conta como uma aposta.
            Vendas, comissões e prêmios apurados seguem a data de venda dos bilhetes ativos.
            O saldo desconta das vendas as comissões e os prêmios pagos na data do pagamento ou, sem essa data, na da venda.</p>
        <?php if ($mov['dias']): ?>
        <details><summary>Conferir valores por dia</summary>
            <div class="scroll"><table class="table">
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
            <p>Sem resultados para estes filtros.</p>
        <?php else: ?>
        <div class="colunas ranks">
            <?php foreach (['dezena'=>'Dezena', 'milhar'=>'Milhar', 'grupo'=>'Grupo'] as $tipo => $titulo): ?>
            <table class="table">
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
