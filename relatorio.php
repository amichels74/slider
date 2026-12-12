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

$filtCamp = $_GET['camp'] ?? 'todos';
// Aceita múltiplos meses via ?meses=2026-11,2026-10 ou legado ?mes=2026-11
$filtMeses = [];
if (!empty($_GET['meses'])) {
    foreach (explode(',', $_GET['meses']) as $m) {
        $m = trim($m);
        if (preg_match('/^\d{4}-\d{2}$/', $m)) $filtMeses[] = $m;
    }
}
if (empty($filtMeses) && !empty($_GET['mes'])) $filtMeses[] = $_GET['mes'];
if (empty($filtMeses)) $filtMeses[] = date('Y-m');
sort($filtMeses); // ordem cronológica
$filtMes = $filtMeses[0]; // legado para compatibilidade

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

    // Acumula dados de todos os meses selecionados para este campeonato
    $todosJogosGlobal = [];
    $pagoMapGlobal    = [];
    $custoPorMes      = []; // ['mes'=>, 'colegio'=>, 'tecnico'=>]

    foreach ($filtMeses as $mes) {
        $stmtJ = $db->prepare("SELECT id, campeonato_id, data_jogo, custo_jogo, custo_tecnico, valor_avulsa, COALESCE(mes_ferias,0) AS mes_ferias, COALESCE(amistoso,0) AS amistoso, mes_referencia FROM jogos WHERE campeonato_id=? AND mes_referencia=? ORDER BY data_jogo");
        $stmtJ->execute([$cId, $mes]);
        $jogosDoMes = $stmtJ->fetchAll();
        if ($jogosDoMes) {
            $todosJogosGlobal = array_merge($todosJogosGlobal, $jogosDoMes);
            $custoPorMes[] = [
                'mes'     => $mes,
                'colegio' => array_sum(array_map(fn($j)=>$j['custo_jogo'], $jogosDoMes)),
                'tecnico' => array_sum(array_map(fn($j)=>$j['custo_tecnico'], $jogosDoMes)),
            ];
        }
        $stmtPag = $db->prepare("SELECT id, atleta_id, pago, valor FROM fechamentos WHERE campeonato_id=? AND mes_referencia=?");
        $stmtPag->execute([$cId, $mes]);
        foreach ($stmtPag->fetchAll() as $p) $pagoMapGlobal[$p['atleta_id']] = $p;
    }

    $todosJogos = $todosJogosGlobal;
    if (!$todosJogos) continue;

    // amistosos: cobram só avulsas/exp, não entram no rateio das mensalistas
    $jogos        = array_values(array_filter($todosJogos, fn($j) => !$j['mes_ferias'] && !$j['amistoso']));
    $jogosAmist   = array_values(array_filter($todosJogos, fn($j) => !$j['mes_ferias'] &&  $j['amistoso']));
    $jogosFerias  = array_values(array_filter($todosJogos, fn($j) =>  $j['mes_ferias']));

    // Custo total acumulado de todos os meses
    $custoColegio = array_sum(array_map(fn($j)=>$j['custo_jogo'],   $todosJogos));
    $custoTecnico = array_sum(array_map(fn($j)=>$j['custo_tecnico'], $todosJogos));
    $custoTotal   = array_sum(array_map(fn($j)=>$j['custo_jogo']+$j['custo_tecnico'], $jogos));

    // Receita de avulsas + experimentais (todos os meses, jogos normais)
    $jogoNormaisIds = array_map(fn($j)=>$j['id'], $jogos);
    $recAvulsas = 0;
    if ($jogoNormaisIds) {
        $in = implode(',', array_fill(0, count($jogoNormaisIds), '?'));
        $stmtRec = $db->prepare("SELECT COALESCE(SUM(p.valor),0) FROM participacoes p WHERE p.jogo_id IN ($in) AND p.tipo IN ('avulsa','experimental')");
        $stmtRec->execute($jogoNormaisIds);
        $recAvulsas = floatval($stmtRec->fetchColumn());
    }

    $liquido = $custoTotal - $recAvulsas;

    $pagoMap = $pagoMapGlobal;

    // ── Mapa unificado por atleta ─────────────────────────
    $map = [];
    $addEntry = function($id, $nome, $data, $label, $valor) use (&$map, $pagoMap) {
        $pago    = isset($pagoMap[$id]) && $pagoMap[$id]['pago'];
        $fechId  = $pagoMap[$id]['id'] ?? null;
        if (!isset($map[$id])) $map[$id] = ['nome'=>$nome, 'atleta_id'=>$id, 'pago'=>$pago, 'fech_id'=>$fechId, 'entries'=>[], 'total'=>0.0];
        $map[$id]['entries'][] = ['data'=>$data, 'label'=>$label, 'valor'=>floatval($valor)];
        $map[$id]['total'] += floatval($valor);
    };

    // 1. Mensalistas nos jogos normais — calcula por mês separadamente
    $cotaBase = 0;
    foreach ($filtMeses as $mes) {
        $jogosDoMes = array_values(array_filter($jogos, fn($j)=>$j['mes_referencia']===$mes));
        if (!$jogosDoMes) continue;

        $stmtM = $db->prepare("
            SELECT a.id, a.nome, i.status, i.status_desde, i.retorno_desde
            FROM atletas a JOIN inscricoes i ON i.atleta_id=a.id
            WHERE i.campeonato_id=? AND i.tipo='mensalista'
            AND (i.status='ativa' OR (i.status IN ('ausente','inativa') AND i.status_desde IS NOT NULL))
            ORDER BY a.nome
        ");
        $stmtM->execute([$cId]);
        $candidatos = $stmtM->fetchAll();

        $totalJogos = count($jogosDoMes);
        $ativos = []; $parciais = [];
        foreach ($candidatos as $a) {
            $desde   = $a['status_desde']  ?? null;
            $retorno = $a['retorno_desde'] ?? null;
            if ($a['status'] === 'ativa' && !$retorno) {
                $ativos[] = $a;
            } elseif ($a['status'] === 'ativa' && $retorno) {
                $fora = count(array_filter($jogosDoMes, fn($j)=>(!$desde||$j['data_jogo']<$desde)||$j['data_jogo']>=$retorno));
                if ($fora > 0) $parciais[] = ['id'=>$a['id'],'nome'=>$a['nome'],'fracao'=>$fora/$totalJogos];
            } else {
                $mesInicio = $mes.'-01'; $mesFim = date('Y-m-t', strtotime($mesInicio));
                $dentroDoMes = $desde && $desde >= $mesInicio && $desde <= $mesFim;
                $antes = ($dentroDoMes && $desde) ? count(array_filter($jogosDoMes, fn($j)=>$j['data_jogo']<$desde)) : 0;
                if ($antes > 0) $parciais[] = ['id'=>$a['id'],'nome'=>$a['nome'],'fracao'=>$antes/$totalJogos];
            }
        }
        $divisor = count($ativos) + array_sum(array_column($parciais, 'fracao'));
        if ($divisor > 0 && !$cotaBase) {
            // cota apenas para exibição — usa o primeiro mês
            $stmtRec2 = $db->prepare("SELECT COALESCE(SUM(p.valor),0) FROM participacoes p JOIN jogos j ON j.id=p.jogo_id WHERE j.campeonato_id=? AND j.mes_referencia=? AND COALESCE(j.mes_ferias,0)=0 AND COALESCE(j.amistoso,0)=0 AND p.tipo IN ('avulsa','experimental')");
            $stmtRec2->execute([$cId, $mes]);
            $recMes = floatval($stmtRec2->fetchColumn());
            $custoMes = array_sum(array_map(fn($j)=>$j['custo_jogo']+$j['custo_tecnico'], $jogosDoMes));
            $cotaBase = ($custoMes - $recMes) / $divisor;
        }

        foreach ($jogosDoMes as $jg) {
            $stmtRJ = $db->prepare("SELECT COALESCE(SUM(p.valor),0) FROM participacoes p WHERE p.jogo_id=? AND p.tipo IN ('avulsa','experimental')");
            $stmtRJ->execute([$jg['id']]);
            $recJogo  = floatval($stmtRJ->fetchColumn());
            $netJogo  = ($jg['custo_jogo'] + $jg['custo_tecnico']) - $recJogo;
            $cotaJogo = $divisor > 0 ? $netJogo / $divisor : 0;
            $dataFmt  = date('d/m', strtotime($jg['data_jogo']));
            foreach ($ativos as $a) $addEntry($a['id'], $a['nome'], $dataFmt, 'mensalista', round($cotaJogo, 2));
            foreach ($parciais as $p) { $val = round($cotaJogo * $p['fracao'], 2); if ($val>0) $addEntry($p['id'], $p['nome'], $dataFmt, 'mensalista', $val); }
        }
    }

    // 2. Avulsas + Experimentais (todos os meses, jogos normais)
    if ($jogoNormaisIds) {
        $in = implode(',', array_fill(0, count($jogoNormaisIds), '?'));
        $stmtAv = $db->prepare("SELECT p.atleta_id, a.nome, p.valor, p.tipo, j.data_jogo FROM participacoes p JOIN atletas a ON a.id=p.atleta_id JOIN jogos j ON j.id=p.jogo_id WHERE p.jogo_id IN ($in) AND p.tipo IN ('avulsa','experimental') ORDER BY j.data_jogo, a.nome");
        $stmtAv->execute($jogoNormaisIds);
        foreach ($stmtAv->fetchAll() as $r) {
            if (floatval($r['valor']) <= 0) continue;
            $lbl = $r['tipo']==='experimental' ? 'experimental' : 'avulsa';
            $addEntry($r['atleta_id'], $r['nome'], date('d/m', strtotime($r['data_jogo'])), $lbl, $r['valor']);
        }
    }

    // 3. Amistosos: rateio igual por jogo
    foreach ($jogosAmist as $ja) {
        $dataFmt = date('d/m', strtotime($ja['data_jogo']));
        $stmtAmi = $db->prepare("SELECT p.atleta_id, a.nome, p.valor FROM participacoes p JOIN atletas a ON a.id=p.atleta_id WHERE p.jogo_id=? AND p.tipo IN ('avulsa','experimental') ORDER BY a.nome");
        $stmtAmi->execute([$ja['id']]);
        foreach ($stmtAmi->fetchAll() as $r) {
            if (floatval($r['valor']) <= 0) continue;
            $addEntry($r['atleta_id'], $r['nome'], $dataFmt, 'amistoso', $r['valor']);
        }
    }

    // 4. Férias
    foreach ($jogosFerias as $jf) {
        $dataFmt = date('d/m', strtotime($jf['data_jogo']));
        $stmtPres = $db->prepare("
            SELECT p.atleta_id, a.nome,
                   CASE WHEN EXISTS (SELECT 1 FROM inscricoes i WHERE i.atleta_id=p.atleta_id AND i.campeonato_id=? AND (i.tipo='avulsa' OR i.status='ausente')) THEN 'avulsa' ELSE 'mensalista' END AS tipo_insc
            FROM participacoes p JOIN atletas a ON a.id=p.atleta_id WHERE p.jogo_id=? AND p.tipo='ferias'
        ");
        $stmtPres->execute([$jf['campeonato_id'], $jf['id']]);
        $presentes = $stmtPres->fetchAll();
        if (!$presentes) continue;
        $valorAvulsa = floatval($jf['valor_avulsa'] ?? 0);
        $avulsasJogo = array_filter($presentes, fn($p)=>$p['tipo_insc']==='avulsa');
        $naoAvulsas  = array_filter($presentes, fn($p)=>$p['tipo_insc']!=='avulsa');
        $recAv  = count($avulsasJogo) * $valorAvulsa;
        $nResto = count($naoAvulsas);
        $parte  = ($nResto>0&&($jf['custo_jogo']+$jf['custo_tecnico']-$recAv)>0) ? ($jf['custo_jogo']+$jf['custo_tecnico']-$recAv)/$nResto : 0;
        foreach ($avulsasJogo as $pr) $addEntry($pr['atleta_id'], $pr['nome'], $dataFmt, 'férias avulsa', $valorAvulsa);
        foreach ($naoAvulsas  as $pr) if ($parte>0) $addEntry($pr['atleta_id'], $pr['nome'], $dataFmt, 'férias rateio', round($parte,2));
    }

    // Ordena mapa por nome, arredonda totais
    uasort($map, fn($a,$b) => strcmp($a['nome'],$b['nome']));
    foreach ($map as &$m) { $m['total'] = round($m['total'], 2); }
    unset($m);

    // Totais legados para compatibilidade
    $mensalistas = []; $avulsas = []; $ferias = []; $amistososInfo = [];
    $totalPend = array_sum(array_map(fn($m) => !$m['pago'] ? $m['total'] : 0, $map));
    $totalPago = array_sum(array_map(fn($m) =>  $m['pago'] ? $m['total'] : 0, $map));
    $nParticipantes = count($map);

    $resultado[] = [
        'nome'            => $camp['nome'],
        'camp_id'         => $cId,
        'jogos'           => count($jogos),
        'jogos_ferias'    => count($jogosFerias),
        'custo_por_mes'   => $custoPorMes,
        'custo'           => $custoTotal,
        'custo_colegio'   => $custoColegio,
        'custo_tecnico'   => $custoTecnico,
        'avulsas_rec'     => $recAvulsas,
        'cota'            => $cotaBase,
        'n_participantes' => $nParticipantes,
        'atletas'         => $map,
        'datas_jogos'     => array_values(array_unique(array_map(fn($j)=>$j['data_jogo'], $todosJogos))),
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
$mesesLabel = implode(', ', array_map('fmtMes', $filtMeses));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>Relatório Vôlei — <?= htmlspecialchars($mesesLabel) ?></title>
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
td { padding: 6px 10px; border-bottom: 1px solid #d0d8e4; }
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
    <div class="sub"><?= htmlspecialchars($campNome) ?> &nbsp;·&nbsp; <?= htmlspecialchars($mesesLabel) ?></div>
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

    <?php if (!empty($c['custo_por_mes'])): ?>
    <div style="margin-bottom:12px;">
        <div style="font-size:11px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:1px;margin-bottom:6px;">💳 Pagamentos por mês</div>
        <table style="width:auto;min-width:0;margin-bottom:4px;">
            <tr>
                <th style="text-align:left;min-width:110px;">Mês</th>
                <th style="text-align:right;min-width:110px;">🏫 Colégio</th>
                <th style="text-align:right;min-width:110px;">🏐 Técnico</th>
                <th style="text-align:right;min-width:100px;">Total</th>
            </tr>
            <?php foreach ($c['custo_por_mes'] as $cm): ?>
            <tr>
                <td><?= fmtMes($cm['mes']) ?></td>
                <td style="text-align:right;color:#854F0B;font-weight:600;"><?= R($cm['colegio']) ?></td>
                <td style="text-align:right;color:#6B21A8;font-weight:600;"><?= R($cm['tecnico']) ?></td>
                <td style="text-align:right;font-weight:700;"><?= R($cm['colegio']+$cm['tecnico']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (count($c['custo_por_mes']) > 1): ?>
            <tr style="border-top:2px solid #c0cee8;">
                <td style="font-weight:700;">Total</td>
                <td style="text-align:right;font-weight:700;color:#854F0B;"><?= R(array_sum(array_column($c['custo_por_mes'],'colegio'))) ?></td>
                <td style="text-align:right;font-weight:700;color:#6B21A8;"><?= R(array_sum(array_column($c['custo_por_mes'],'tecnico'))) ?></td>
                <td style="text-align:right;font-weight:800;"><?= R(array_sum(array_column($c['custo_por_mes'],'colegio'))+array_sum(array_column($c['custo_por_mes'],'tecnico'))) ?></td>
            </tr>
            <?php endif; ?>
        </table>
    </div>
    <?php endif; ?>

    <?php if ($c['jogos_ferias'] > 0): ?>
    <div class="resumo-ferias">
        🏖️ <?= $c['jogos_ferias'] ?> jogo(s) de férias &nbsp;·&nbsp; Custo rateado entre os presentes
    </div>
    <?php endif; ?>

    <?php if (!empty($c['atletas'])): ?>
    <?php
        $datas = $c['datas_jogos'];
        sort($datas);
        // índice entries por data para cada atleta: entries é array of {data:'dd/mm', label, valor}
        // precisamos mapear 'dd/mm' → entrada
    ?>
    <div style="overflow-x:auto;">
    <table style="min-width:max-content;">
        <tr>
            <th style="min-width:140px;">Atleta</th>
            <?php foreach ($datas as $d): ?>
            <th style="text-align:center;min-width:90px;"><?= date('d/m', strtotime($d)) ?></th>
            <?php endforeach; ?>
            <th style="text-align:right;min-width:80px;">Total</th>
            <th style="min-width:90px;">Status</th>
        </tr>
        <?php foreach ($c['atletas'] as $atl): ?>
        <?php
            // monta lookup date_fmt → entry
            $byDate = [];
            foreach ($atl['entries'] as $e) $byDate[$e['data']] = $e;
        ?>
        <tr>
            <td style="font-weight:600;white-space:nowrap;"><?= htmlspecialchars($atl['nome']) ?></td>
            <?php foreach ($datas as $d): ?>
            <?php $e = $byDate[date('d/m', strtotime($d))] ?? null; ?>
            <td style="text-align:center;font-size:11px;vertical-align:middle;">
                <?php if ($e): ?>
                <?php
                    $lbl = $e['label'];
                    $cor = $lbl==='mensalista'?'#1a3f8f':($lbl==='experimental'?'#92400E':($lbl==='amistoso'?'#6B21A8':($lbl==='avulsa'?'#B0254A':'#555')));
                    $bg  = $lbl==='mensalista'?'#E6F1FB':($lbl==='experimental'?'#FEF3C7':($lbl==='amistoso'?'#EDE7F6':($lbl==='avulsa'?'#FFE4EE':'#f5f5f5')));
                ?>
                <span style="display:inline-block;background:<?= $bg ?>;color:<?= $cor ?>;border-radius:6px;padding:2px 6px;font-weight:700;line-height:1.4;"><?= htmlspecialchars($lbl) ?></span><br>
                <span style="color:#333;"><?= R($e['valor']) ?></span>
                <?php else: ?>
                <span style="color:#ddd;">—</span>
                <?php endif; ?>
            </td>
            <?php endforeach; ?>
            <td style="text-align:right;font-weight:700;white-space:nowrap;"><?= R($atl['total']) ?></td>
            <td>
                <?php
                $btnData = htmlspecialchars(json_encode([
                    'fech_id'      => $atl['fech_id'],
                    'atleta_id'    => $atl['atleta_id'],
                    'campeonato_id'=> $c['camp_id'],
                    'mes'          => end($filtMeses),
                    'valor'        => $atl['total'],
                ]));
                ?>
                <button data-fech='<?= $btnData ?>'
                    onclick="togglePago(this)"
                    style="border:none;cursor:pointer;border-radius:8px;padding:4px 10px;font-size:12px;font-weight:700;background:<?= $atl['pago']?'#EAF3DE':'#FCEBEB' ?>;color:<?= $atl['pago']?'#3B6D11':'#A32D2D' ?>;">
                    <?= $atl['pago'] ? '✅ Pago' : '❌ Pendente' ?>
                </button>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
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

async function togglePago(btn) {
  var d = JSON.parse(btn.dataset.fech || '{}');
  var isPago = btn.textContent.trim().startsWith('✅');
  var novoPago = isPago ? 0 : 1;
  btn.disabled = true; btn.style.opacity = '0.5';
  var token = new URLSearchParams(window.location.search).get('token') || '';
  var body, method;
  if (d.fech_id) {
    method = 'PUT';
    body = { id: d.fech_id, pago: novoPago };
  } else {
    method = 'POST';
    body = { action: 'toggle_pago', atleta_id: d.atleta_id, campeonato_id: d.campeonato_id, mes: d.mes, valor: d.valor, pago: novoPago };
  }
  var res = await fetch('api/fechamento.php', {
    method: method,
    headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
    body: JSON.stringify(body)
  }).then(r=>r.json()).catch(e=>{console.error('fetch err',e);return null;});
  console.log('togglePago response', res, 'body', body);
  if (res && res.ok) {
    if (!d.fech_id && res.id) { d.fech_id = res.id; btn.dataset.fech = JSON.stringify(d); }
    btn.textContent = novoPago ? '✅ Pago' : '❌ Pendente';
    btn.style.background = novoPago ? '#EAF3DE' : '#FCEBEB';
    btn.style.color = novoPago ? '#3B6D11' : '#A32D2D';
  } else {
    alert('Erro: ' + (res ? JSON.stringify(res) : 'sem resposta') + '\nMétodo: ' + method + '\nBody: ' + JSON.stringify(body));
  }
  btn.disabled = false; btn.style.opacity = '1';
}
</script>
</body>
</html>
