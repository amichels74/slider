<?php
require_once 'api/config.php';

$token = $_GET['token'] ?? '';
if (!$token) {
    die('<p style="font-family:sans-serif;color:red;">Acesso negado. Abra pelo app.</p>');
}
$payload = verifyToken($token);
if (!$payload) {
    die('<p style="font-family:sans-serif;color:red;">Token inválido ou expirado. Faça login novamente.</p>');
}

$db = getDB();

$filtMes  = $_GET['mes']  ?? date('Y-m');
$filtCamp = $_GET['camp'] ?? 'todos';

function fmtMes($m) {
    $meses = ['Janeiro','Fevereiro','Março','Abril','Maio','Junho','Julho','Agosto','Setembro','Outubro','Novembro','Dezembro'];
    [$y, $mo] = explode('-', $m);
    return $meses[(int)$mo - 1] . '/' . $y;
}

function R($n) {
    return 'R$ ' . number_format(round(floatval($n), 2), 2, ',', '.');
}

$camps = $db->query("SELECT id, nome FROM campeonatos WHERE ativo=1 ORDER BY nome")->fetchAll();

$resultado = [];
foreach ($camps as $camp) {
    $cId = $camp['id'];
    if ($filtCamp !== 'todos' && $cId !== $filtCamp) continue;

    // Separa jogos normais e de férias
    $stmtJ = $db->prepare("SELECT id, campeonato_id, data_jogo, custo_jogo, custo_tecnico, valor_avulsa, COALESCE(mes_ferias,0) AS mes_ferias, COALESCE(amistoso,0) AS amistoso FROM jogos WHERE campeonato_id=? AND mes_referencia=? ORDER BY data_jogo");
    $stmtJ->execute([$cId, $filtMes]);
    $todosJogos = $stmtJ->fetchAll();
    if (!$todosJogos) continue;

    // amistosos: cobram só avulsas/exp, não entram no rateio das mensalistas
    $jogos        = array_values(array_filter($todosJogos, fn($j) => !$j['mes_ferias'] && !$j['amistoso']));
    $jogosAmist   = array_values(array_filter($todosJogos, fn($j) => !$j['mes_ferias'] &&  $j['amistoso']));
    $jogosFerias  = array_values(array_filter($todosJogos, fn($j) =>  $j['mes_ferias']));

    // Custo e receita apenas de jogos normais
    $custoTotal = array_sum(array_map(fn($j) => $j['custo_jogo'] + $j['custo_tecnico'], $jogos));

    // Receita de avulsas + experimentais (apenas jogos normais, sem férias nem amistosos)
    $stmtRec = $db->prepare("SELECT COALESCE(SUM(p.valor),0) FROM participacoes p JOIN jogos j ON j.id=p.jogo_id WHERE j.campeonato_id=? AND j.mes_referencia=? AND COALESCE(j.mes_ferias,0)=0 AND COALESCE(j.amistoso,0)=0 AND p.tipo IN ('avulsa','experimental')");
    $stmtRec->execute([$cId, $filtMes]);
    $recAvulsas = floatval($stmtRec->fetchColumn());

    $liquido = $custoTotal - $recAvulsas;

    // Mensalistas (jogos normais)
    $mensalistas = [];
    if ($jogos) {
        $stmtM = $db->prepare("
            SELECT a.id, a.nome, i.status, i.status_desde, i.retorno_desde
            FROM atletas a JOIN inscricoes i ON i.atleta_id=a.id
            WHERE i.campeonato_id=? AND i.tipo='mensalista'
            AND (i.status='ativa' OR (i.status IN ('ausente','inativa') AND i.status_desde IS NOT NULL))
            ORDER BY a.nome
        ");
        $stmtM->execute([$cId]);
        $candidatos = $stmtM->fetchAll();

        $totalJogos = count($jogos);
        $ativos   = [];
        $parciais = [];
        foreach ($candidatos as $a) {
            $desde   = $a['status_desde']  ?? null;
            $retorno = $a['retorno_desde'] ?? null;

            if ($a['status'] === 'ativa' && !$retorno) {
                $ativos[] = $a;
            } elseif ($a['status'] === 'ativa' && $retorno) {
                $jogosForaAusencia = count(array_filter($jogos, function($j) use ($desde, $retorno) {
                    return (!$desde || $j['data_jogo'] < $desde) || $j['data_jogo'] >= $retorno;
                }));
                if ($jogosForaAusencia > 0 && $totalJogos > 0)
                    $parciais[] = ['id' => $a['id'], 'nome' => $a['nome'], 'fracao' => $jogosForaAusencia / $totalJogos, 'tipo_label' => 'Mensalista'];
            } else {
                // Só inclui proporcional se ficou inativa/ausente NESTE mês
                $mesInicio = $filtMes . '-01';
                $mesFim    = date('Y-m-t', strtotime($mesInicio));
                $dentroDoMes = $desde && $desde >= $mesInicio && $desde <= $mesFim;
                $jogosAntes = ($dentroDoMes && $desde) ? count(array_filter($jogos, fn($j) => $j['data_jogo'] < $desde)) : 0;
                if ($jogosAntes > 0) {
                    $fracao = $totalJogos > 0 ? $jogosAntes / $totalJogos : 0;
                    $parciais[] = ['id' => $a['id'], 'nome' => $a['nome'], 'fracao' => $fracao, 'tipo_label' => 'Mensalista'];
                }
            }
        }

        $somFracoes = array_sum(array_column($parciais, 'fracao'));
        $divisor    = count($ativos) + $somFracoes;
        $cotaBase   = $divisor > 0 ? $liquido / $divisor : 0;

        $stmtPag = $db->prepare("SELECT atleta_id, pago, valor FROM fechamentos WHERE campeonato_id=? AND mes_referencia=?");
        $stmtPag->execute([$cId, $filtMes]);
        $pagoMap = [];
        foreach ($stmtPag->fetchAll() as $p) $pagoMap[$p['atleta_id']] = $p;

        foreach ($ativos as $a) {
            $pago = isset($pagoMap[$a['id']]) && $pagoMap[$a['id']]['pago'];
            $mensalistas[] = ['nome' => $a['nome'], 'valor' => round($cotaBase, 3), 'pago' => $pago, 'tipo' => 'Mensalista'];
        }
        foreach ($parciais as $p) {
            $valor = round($cotaBase * $p['fracao'], 3);
            if ($valor > 0) {
                $pago = isset($pagoMap[$p['id']]) && $pagoMap[$p['id']]['pago'];
                $mensalistas[] = ['nome' => $p['nome'], 'valor' => $valor, 'pago' => $pago, 'tipo' => $p['tipo_label']];
            }
        }
    } else {
        $cotaBase = 0;
        $stmtPag = $db->prepare("SELECT atleta_id, pago, valor FROM fechamentos WHERE campeonato_id=? AND mes_referencia=?");
        $stmtPag->execute([$cId, $filtMes]);
        $pagoMap = [];
        foreach ($stmtPag->fetchAll() as $p) $pagoMap[$p['atleta_id']] = $p;
    }

    // Avulsas + Experimentais — valor > 0
    $stmtAv = $db->prepare("
        SELECT a.id, a.nome, SUM(p.valor) as total, p.tipo
        FROM participacoes p JOIN atletas a ON a.id=p.atleta_id JOIN jogos j ON j.id=p.jogo_id
        WHERE j.campeonato_id=? AND j.mes_referencia=? AND p.tipo IN ('avulsa','experimental')
        GROUP BY a.id, a.nome, p.tipo ORDER BY a.nome
    ");
    $stmtAv->execute([$cId, $filtMes]);
    $avulsas = [];
    foreach ($stmtAv->fetchAll() as $a) {
        if (floatval($a['total']) <= 0) continue;
        $pago = isset($pagoMap[$a['id']]) && $pagoMap[$a['id']]['pago'];
        $tipoLabel = $a['tipo'] === 'experimental' ? 'Experimental' : 'Avulsa';
        $avulsas[] = ['nome' => $a['nome'], 'total' => $a['total'], 'pago' => $pago, 'tipo' => $tipoLabel];
    }

    // Cobranças de férias — avulsas pagam valor_avulsa, restante divide entre os demais
    $ferias = [];
    foreach ($jogosFerias as $jf) {
        $dataJogo = date('d/m', strtotime($jf['data_jogo']));
        $stmtPres = $db->prepare("
            SELECT p.atleta_id, a.nome,
                   CASE WHEN EXISTS (
                       SELECT 1 FROM inscricoes i
                       WHERE i.atleta_id = p.atleta_id AND i.campeonato_id = ? AND (i.tipo = 'avulsa' OR i.status = 'ausente')
                   ) THEN 'avulsa' ELSE 'mensalista' END AS tipo_insc
            FROM participacoes p JOIN atletas a ON a.id=p.atleta_id
            WHERE p.jogo_id=? AND p.tipo='ferias'
        ");
        $stmtPres->execute([$jf['campeonato_id'], $jf['id']]);
        $presentes = $stmtPres->fetchAll();
        if (!$presentes) continue;

        $custoTotal  = $jf['custo_jogo'] + $jf['custo_tecnico'];
        $valorAvulsa = floatval($jf['valor_avulsa'] ?? 0);
        $avulsasJogo = array_filter($presentes, fn($p) => $p['tipo_insc'] === 'avulsa');
        $naoAvulsas  = array_filter($presentes, fn($p) => $p['tipo_insc'] !== 'avulsa');
        $recAvulsas  = count($avulsasJogo) * $valorAvulsa;
        $custoResto  = $custoTotal - $recAvulsas;
        $nResto      = count($naoAvulsas);
        $parteResto  = ($nResto > 0 && $custoResto > 0) ? $custoResto / $nResto : 0;

        foreach ($avulsasJogo as $pr) {
            $aid = $pr['atleta_id'];
            if (!isset($ferias[$aid])) $ferias[$aid] = ['nome' => $pr['nome'], 'total' => 0, 'tipo' => 'Férias (avulsa)', 'pago' => isset($pagoMap[$aid]) && $pagoMap[$aid]['pago'], 'jogos' => []];
            $ferias[$aid]['total'] += $valorAvulsa;
            $ferias[$aid]['jogos'][] = $dataJogo;
        }
        foreach ($naoAvulsas as $pr) {
            $aid = $pr['atleta_id'];
            if (!isset($ferias[$aid])) $ferias[$aid] = ['nome' => $pr['nome'], 'total' => 0, 'tipo' => 'Férias (rateio)', 'pago' => isset($pagoMap[$aid]) && $pagoMap[$aid]['pago'], 'jogos' => []];
            $ferias[$aid]['total'] += $parteResto;
            $ferias[$aid]['jogos'][] = $dataJogo;
        }
    }
    $ferias = array_values($ferias);
    usort($ferias, fn($a,$b) => strcmp($a['nome'],$b['nome']));
    foreach ($ferias as &$f) $f['total'] = round($f['total'], 3);
    unset($f);

    // Amistosos: lista de participantes cobrados (avulsa/experimental)
    $amistososInfo = [];
    foreach ($jogosAmist as $ja) {
        $dataJogo = date('d/m', strtotime($ja['data_jogo']));
        $stmtAmi = $db->prepare("SELECT a.nome, p.tipo, p.valor FROM participacoes p JOIN atletas a ON a.id=p.atleta_id WHERE p.jogo_id=? AND p.tipo IN ('avulsa','experimental') ORDER BY a.nome");
        $stmtAmi->execute([$ja['id']]);
        $partAmi = $stmtAmi->fetchAll();
        $amistososInfo[] = ['data' => $dataJogo, 'participantes' => $partAmi];
    }

    $totalPend = array_sum(array_column(array_filter($mensalistas, fn($m) => !$m['pago']), 'valor'))
               + array_sum(array_column(array_filter($avulsas,    fn($a) => !$a['pago']), 'total'))
               + array_sum(array_column(array_filter($ferias,     fn($f) => !$f['pago']), 'total'));
    $totalPago = array_sum(array_column(array_filter($mensalistas, fn($m) => $m['pago']), 'valor'))
               + array_sum(array_column(array_filter($avulsas,    fn($a) => $a['pago']), 'total'))
               + array_sum(array_column(array_filter($ferias,     fn($f) => $f['pago']), 'total'));

    $nParticipantes = count($mensalistas) + count($avulsas) + count($ferias);

    $resultado[] = [
        'nome'            => $camp['nome'],
        'jogos'           => count($jogos),
        'jogos_ferias'    => count($jogosFerias),
        'custo'           => $custoTotal,
        'avulsas_rec'     => $recAvulsas,
        'cota'            => $cotaBase,
        'n_participantes' => $nParticipantes,
        'mensalistas'     => $mensalistas,
        'avulsas'         => $avulsas,
        'ferias'          => $ferias,
        'total_pend'      => $totalPend,
        'total_pago'      => $totalPago,
        'amistosos'       => $amistososInfo,
        'fotos_jogos'     => (function() use ($db, $todosJogos) {
            $fotos = [];
            foreach ($todosJogos as $jg) {
                $sf = $db->prepare("SELECT id, mime, dados FROM fotos_jogos WHERE jogo_id = ? ORDER BY criado_em LIMIT 1");
                $sf->execute([$jg['id']]);
                $f = $sf->fetch(PDO::FETCH_ASSOC);
                if ($f) $fotos[] = [
                    'data_jogo' => $jg['data_jogo'],
                    'amistoso'  => !empty($jg['amistoso']),
                    'img'       => 'data:' . $f['mime'] . ';base64,' . base64_encode($f['dados']),
                ];
            }
            return $fotos;
        })(),
    ];
}

$campNome  = $filtCamp === 'todos' ? 'Todos os campeonatos' : ($camps[array_search($filtCamp, array_column($camps, 'id'))]['nome'] ?? $filtCamp);
$geralPend = array_sum(array_column($resultado, 'total_pend'));
$geralPago = array_sum(array_column($resultado, 'total_pago'));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>Relatório Vôlei — <?= fmtMes($filtMes) ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: Arial, sans-serif; font-size: 13px; color: #1a1a2e; padding: 24px 32px; }
.header { margin-bottom: 20px; border-bottom: 2px solid #378ADD; padding-bottom: 12px; }
.header h1 { font-size: 20px; color: #185FA5; }
.header .sub { font-size: 13px; color: #888; margin-top: 4px; }
.camp { margin-bottom: 28px; }
.camp h2 { font-size: 15px; color: #185FA5; margin-bottom: 6px; }
.resumo { background: #f0f4fa; padding: 8px 12px; border-radius: 6px; font-size: 12px; color: #555; margin-bottom: 10px; }
.resumo-ferias { background: #FFF8E6; padding: 8px 12px; border-radius: 6px; font-size: 12px; color: #854F0B; margin-bottom: 10px; }
table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 8px; }
th { text-align: left; padding: 7px 10px; background: #e8eef8; border-bottom: 2px solid #c0cee8; }
td { padding: 6px 10px; border-bottom: 1px solid #f0f0f0; }
tr:last-child td { border-bottom: none; }
.pago { color: #3B6D11; font-weight: 600; }
.pendente { color: #A32D2D; font-weight: 600; }
.camp-resumo { display: flex; gap: 12px; margin-top: 8px; }
.cr-box { flex: 1; padding: 8px 12px; border-radius: 6px; text-align: center; }
.cr-pend { background: #FCEBEB; }
.cr-pago { background: #EAF3DE; }
.cr-box .lbl { font-size: 11px; color: #888; }
.cr-box .val { font-size: 16px; font-weight: 700; margin-top: 2px; }
.geral { margin-top: 24px; padding: 14px 16px; background: #f8f8fa; border-radius: 8px; border: 1px solid #eee; }
.geral h3 { font-size: 14px; margin-bottom: 10px; }
.geral-vals { display: flex; gap: 16px; }
.gv { flex: 1; text-align: center; }
.gv .lbl { font-size: 11px; color: #888; }
.gv .val { font-size: 20px; font-weight: 700; margin-top: 2px; }
.footer { margin-top: 24px; padding-top: 10px; border-top: 1px solid #eee; font-size: 11px; color: #aaa; display: flex; justify-content: space-between; }
.btn-print { display: inline-block; margin-bottom: 16px; padding: 10px 20px; background: #378ADD; color: white; border: none; border-radius: 8px; font-size: 14px; cursor: pointer; font-weight: 600; }
.th-ferias { background: #FFF0C2; }
@media print {
    .btn-print { display: none; }
    body { padding: 10px 16px; }
}
</style>
</head>
<body>

<button class="btn-print" onclick="window.print()">🖨️ Imprimir / Salvar como PDF</button>
<button class="btn-print" onclick="baixarHTML()" style="background:#1D9E75;margin-left:8px;">⬇️ Baixar como HTML</button>

<div class="header">
    <h1>🏐 Vôlei Master — Relatório de Cobranças</h1>
    <div class="sub"><?= htmlspecialchars($campNome) ?> &nbsp;·&nbsp; <?= fmtMes($filtMes) ?></div>
</div>

<?php if (empty($resultado)): ?>
    <p style="color:#888;padding:20px 0;">Nenhum jogo registrado neste período.</p>
<?php else: ?>

<?php foreach ($resultado as $c): ?>
<div class="camp">
    <h2>🏆 <?= htmlspecialchars($c['nome']) ?></h2>

    <?php if ($c['jogos'] > 0): ?>
    <div class="resumo">
        <?= $c['n_participantes'] ?> participante<?= $c['n_participantes'] != 1 ? 's' : '' ?> &nbsp;·&nbsp;
        <?= $c['jogos'] ?> jogo(s) &nbsp;·&nbsp;
        Custo: <?= R($c['custo']) ?>
        <?php if ($c['avulsas_rec'] > 0): ?> &nbsp;·&nbsp; Avulsas/Exp.: -<?= R($c['avulsas_rec']) ?><?php endif; ?>
        &nbsp;·&nbsp; Cota: <?= R($c['cota']) ?> por participante
    </div>
    <?php endif; ?>

    <?php if ($c['jogos_ferias'] > 0): ?>
    <div class="resumo-ferias">
        🏖️ <?= $c['jogos_ferias'] ?> jogo(s) de férias &nbsp;·&nbsp; Custo rateado entre os presentes
    </div>
    <?php endif; ?>

    <?php if (!empty($c['mensalistas']) || !empty($c['avulsas'])): ?>
    <table>
        <tr><th>Atleta</th><th>Tipo</th><th>Valor</th><th>Status</th></tr>
        <?php foreach ($c['mensalistas'] as $m): ?>
        <tr>
            <td><?= htmlspecialchars($m['nome']) ?></td>
            <td><?= $m['tipo'] ?></td>
            <td><?= R($m['valor']) ?></td>
            <td class="<?= $m['pago'] ? 'pago' : 'pendente' ?>"><?= $m['pago'] ? '✅ Pago' : '❌ Pendente' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php foreach ($c['avulsas'] as $a): ?>
        <tr>
            <td><?= htmlspecialchars($a['nome']) ?></td>
            <td><?= $a['tipo'] ?? 'Avulsa' ?></td>
            <td><?= R($a['total']) ?></td>
            <td class="<?= $a['pago'] ? 'pago' : 'pendente' ?>"><?= $a['pago'] ? '✅ Pago' : '❌ Pendente' ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <?php if (!empty($c['ferias'])): ?>
    <table style="margin-top:<?= (!empty($c['mensalistas']) || !empty($c['avulsas'])) ? '12px' : '0' ?>;">
        <tr><th class="th-ferias" colspan="5">🏖️ Mês de Férias — Rateio por presença</th></tr>
        <tr><th>Atleta</th><th>Jogos</th><th>Tipo</th><th>Valor</th><th>Status</th></tr>
        <?php foreach ($c['ferias'] as $f): ?>
        <tr>
            <td><?= htmlspecialchars($f['nome']) ?></td>
            <td style="color:#555;font-size:11px;"><?= implode(', ', $f['jogos'] ?? []) ?></td>
            <td>Férias</td>
            <td><?= R($f['total']) ?></td>
            <td class="<?= $f['pago'] ? 'pago' : 'pendente' ?>"><?= $f['pago'] ? '✅ Pago' : '❌ Pendente' ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <?php if (!empty($c['amistosos'])): ?>
    <?php foreach ($c['amistosos'] as $am): ?>
    <table style="margin-top:12px;">
        <tr><th colspan="2" style="background:#f0f4fa;color:#1a3f8f;text-align:left;padding:8px 12px;border-radius:8px 8px 0 0;">🤝 Amistoso — <?= $am['data'] ?> (cobrança individual, fora do rateio)</th></tr>
        <?php if (empty($am['participantes'])): ?>
        <tr><td colspan="2" style="color:#aaa;font-size:12px;padding:8px 12px;">Nenhuma cobrança registrada.</td></tr>
        <?php else: ?>
        <tr><th>Atleta</th><th>Valor</th></tr>
        <?php foreach ($am['participantes'] as $p): ?>
        <tr>
            <td><?= htmlspecialchars($p['nome']) ?> <span style="font-size:10px;color:#888;">(<?= $p['tipo'] ?>)</span></td>
            <td><?= R($p['valor']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <?php endforeach; ?>
    <?php endif; ?>

    <div class="camp-resumo">
        <div class="cr-box cr-pend">
            <div class="lbl">Pendente</div>
            <div class="val" style="color:#A32D2D;"><?= R($c['total_pend']) ?></div>
        </div>
        <div class="cr-box cr-pago">
            <div class="lbl">Recebido</div>
            <div class="val" style="color:#3B6D11;"><?= R($c['total_pago']) ?></div>
        </div>
    </div>

    <?php if (!empty($c['fotos_jogos'])): ?>
    <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f0f0f0;">
        <div style="font-size:11px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px;">📸 Fotos dos jogos</div>
        <div style="display:flex;flex-wrap:wrap;gap:12px;">
        <?php foreach ($c['fotos_jogos'] as $fj): ?>
            <div style="text-align:center;cursor:pointer;" onclick="abrirFoto(this.querySelector('img').src)">
                <img src="<?= $fj['img'] ?>" style="width:320px;height:240px;object-fit:cover;border-radius:10px;border:1px solid #e5e7eb;display:block;transition:opacity .15s;" onmouseover="this.style.opacity='.85'" onmouseout="this.style.opacity='1'">
                <div style="font-size:11px;color:#aaa;margin-top:4px;">
                    <?= date('d/m', strtotime($fj['data_jogo'])) ?>
                    <?php if (!empty($fj['amistoso'])): ?><span style="background:#E6F1FB;color:#1a3f8f;padding:1px 6px;border-radius:8px;font-weight:700;margin-left:4px;">Amistoso</span><?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<div class="geral">
    <h3>💰 Resumo Geral</h3>
    <div class="geral-vals">
        <div class="gv"><div class="lbl">Total pendente</div><div class="val" style="color:#A32D2D;"><?= R($geralPend) ?></div></div>
        <div class="gv"><div class="lbl">Total recebido</div><div class="val" style="color:#3B6D11;"><?= R($geralPago) ?></div></div>
        <div class="gv"><div class="lbl">Total geral</div><div class="val"><?= R($geralPend + $geralPago) ?></div></div>
    </div>
</div>

<?php endif; ?>

<div class="footer">
    <span>Vôlei Master</span>
    <span>Gerado em <?= date('d/m/Y H:i') ?></span>
</div>

<div id="lightbox" onclick="this.style.display='none'" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:9999;cursor:pointer;align-items:center;justify-content:center;">
  <img id="lightbox-img" style="max-width:92vw;max-height:92vh;border-radius:12px;box-shadow:0 8px 40px rgba(0,0,0,.6);object-fit:contain;">
</div>
<script>
function abrirFoto(src) {
  var lb = document.getElementById('lightbox');
  document.getElementById('lightbox-img').src = src;
  lb.style.display = 'flex';
}
function baixarHTML() {
  // Clona o documento e remove os botões para o arquivo final
  var clone = document.documentElement.cloneNode(true);
  clone.querySelectorAll('.btn-print').forEach(function(b){ b.remove(); });
  // Remove o lightbox (será recriado pelo script inline)
  var lb = clone.querySelector('#lightbox');
  if (lb) lb.remove();
  var html = '<!DOCTYPE html>\n' + clone.outerHTML;
  var blob = new Blob([html], {type: 'text/html;charset=utf-8'});
  var a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'relatorio-volei-<?= $filtMes ?>.html';
  a.click();
  URL.revokeObjectURL(a.href);
}
</script>
</body>
</html>
