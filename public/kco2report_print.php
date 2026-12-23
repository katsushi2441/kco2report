<?php
/**
 * Kurage 輸送CO2レポート — 印刷（独自の書式）。荷主への報告書は、荷主が自社の資料・届出に写すための一覧で、国の様式そのものではない。
 * MIT License / (c) 株式会社エクスブリッジ
 */
function kc_print_head(string $title, string $size): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    if (!KC_DEMO) header('X-Robots-Tag: noindex');
    $land = str_contains($size, 'landscape');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . (!KC_DEMO ? '<meta name="robots" content="noindex">' : '') . '<title>' . h($title) . '</title><style>'
       . '@page{size:' . $size . ';margin:10mm}*{box-sizing:border-box}body{margin:0;font-family:"Hiragino Mincho ProN","Yu Mincho","Noto Serif JP","Noto Sans JP",serif;color:#000;font-size:9.5pt;line-height:1.45;background:#e8edf2}'
       . '.sheet{background:#fff;max-width:' . ($land ? '277mm' : '190mm') . ';margin:12px auto;padding:9mm;box-shadow:0 1px 4px rgba(0,0,0,.15)}h1{font-size:14pt;text-align:center;margin:0 0 3mm;letter-spacing:.08em}h2{font-size:11pt;margin:4mm 0 2mm}'
       . 'table{border-collapse:collapse;width:100%;margin:0 0 3mm}th,td{border:1px solid #000;padding:1.2mm 1.6mm;vertical-align:top;text-align:left;word-break:break-word}th{background:#f0f0f0;font-weight:700;font-size:8.5pt}td.n,th.n{text-align:right;white-space:nowrap}td.d{white-space:nowrap}'
       . '.meta{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:9pt;margin:0 0 2mm}.to{font-size:11pt;margin:0 0 2mm}.foot{font-size:8pt;color:#333;margin-top:3mm}.bar{max-width:' . ($land ? '277mm' : '190mm') . ';margin:10px auto 0;display:flex;gap:8px;font-family:sans-serif}.bar button,.bar a{font-size:14px;padding:7px 14px;border-radius:8px;border:1px solid #1f5f99;background:#fff;color:#164a78;text-decoration:none;cursor:pointer}'
       . '.sign{display:flex;gap:4mm;justify-content:flex-end;margin-top:3mm}.sign div{border:1px solid #000;width:24mm;height:18mm;font-size:8pt;text-align:center;padding-top:1mm}tr.tot td{font-weight:700;background:#f6f6f6}'
       . '@media print{body{background:#fff}.sheet{box-shadow:none;margin:0;padding:0;max-width:none}.bar{display:none}.pb{page-break-before:always}th,tr.tot td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
       . '@media(max-width:760px){.sheet{padding:4mm;margin:6px}.scroll{overflow-x:auto}.scroll table{min-width:640px}}'
       . '</style></head><body><div class="bar"><button onclick="print()">印刷する</button><a href="' . h(kc_u()) . '">台帳に戻る</a></div>';
}
function kc_print_cells(?array $x): string
{
    if (!$x) return str_repeat('<td class="n">—</td>', 8);
    return '<td class="n">' . $x['trips'] . '</td><td class="n">' . kc_fmt($x['weight_kg'] / 1000, 2) . '</td><td class="n">' . kc_fmt($x['tkm'], 1) . '</td><td class="n">' . kc_fmt($x['fuel_l'], 1) . '</td><td class="n">' . kc_fmt($x['co2_kg'], 1) . '</td><td class="n">' . ($x['rate'] !== null ? kc_fmt($x['rate'], 1) . '%' : '—') . '</td><td class="n">' . kc_hm($x['wait']) . '</td><td class="n">' . kc_hm($x['handling']) . '</td>';
}
function kc_print_cols(string $first): string { return '<tr><th>' . h($first) . '</th><th class="n">運行</th><th class="n">重量（t）</th><th class="n">トンキロ</th><th class="n">燃料（L）</th><th class="n">CO2（kg）</th><th class="n">平均積載率</th><th class="n">荷待ち</th><th class="n">荷役等</th></tr>'; }
function kc_page_print(): void
{
    $f = (string)($_GET['f'] ?? '');
    if ($f === 'report') { kc_print_report(); return; }
    if ($f === 'summary') { kc_print_summary(); return; }
    if ($f === 'trips') { kc_print_trips(); return; }
    kc_404();
}
function kc_period(array $a): string { return kc_ym_label($a['from']) . ($a['to'] !== $a['from'] ? '〜' . kc_ym_label($a['to']) : ''); }
/** 荷主への報告書（A4 縦）：月ごとの集計・算定の方法と係数・運行の明細。 */
function kc_print_report(): void
{
    $a = kc_report_args(); $s = kc_get('shippers', $a['shipper']); if (!$s) { kc_404('荷主を選んでください'); return; }
    $r = kc_report($a['from'], $a['to'], $a['m'], $a['shipper']); $acc = $r['acc'][$a['shipper']] ?? array();
    kc_print_head('輸送CO2排出量と運行の報告書｜' . $s['name'], 'A4 portrait');
    echo '<div class="sheet"><h1>輸送に伴う CO2 排出量と運行の報告書</h1><div class="to">' . h($s['name']) . ' ' . h($s['contact'] ?: '御中') . '</div>'
       . '<div class="meta"><span>対象の期間：' . h(kc_period($a)) . '</span><span>作成した日：' . h(kc_today()) . '</span></div><div class="meta"><span>' . h(KC_ORG_NAME) . (KC_ORG_INFO !== '' ? '　' . h(KC_ORG_INFO) : '') . '</span></div>';
    echo '<h2>月ごとの集計（貴社の貨物の分）</h2><div class="scroll"><table>' . kc_print_cols('月');
    foreach ($r['months'] as $m) echo '<tr><td class="d">' . h(kc_ym_label($m)) . '</td>' . kc_print_cells($acc[$m] ?? null) . '</tr>';
    echo '<tr class="tot"><td>合計</td>' . kc_print_cells($acc['total'] ?? null) . '</tr></table></div>';
    $tot = $acc['total'] ?? null;
    echo '<p>期間の CO2 排出量の合計：<b>' . ($tot ? kc_fmt($tot['co2_kg'] / 1000, 3) : '0') . ' t-CO2</b>（エネルギー使用量 ' . ($tot ? kc_fmt($tot['gj'], 2) : '0') . ' GJ）</p>';
    $ms = $r['methods'][$a['shipper']] ?? array();
    echo '<h2>算定の方法と係数</h2><table><tr><th style="width:28%">算定方法</th><td>' . h(kc_methods()[$a['m']]) . ($ms ? '<br>使った方法：' . h(implode('・', array_map(fn($k, $n) => kc_method_short($k) . ' ' . $n . '件', array_keys($ms), $ms))) : '') . '</td></tr>'
       . '<tr><th>式と表</th><td>貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法（平成18年経済産業省告示第66号・令和4年改正）の燃料法・燃費法・トンキロ法（改良トンキロ法の式と別表第2・第3）</td></tr>'
       . '<tr><th>CO2 の係数</th><td>' . h(implode('、', array_map(fn($k) => kc_fuels()[$k]['name'] . ' ' . round(kc_co2_factor($k), 4) . ' kg-CO2/L', array_keys(kc_fuels())))) . (array_filter(array_keys(kc_fuels()), fn($k) => kc_set('co2_' . $k) !== '') ? '（当社が設定した値）' : '（特定排出者の事業活動に伴う温室効果ガスの排出量の算定に関する省令 別表第一の単位発熱量 × 排出係数 × 44/12）') . '</td></tr>'
       . '<tr><th>積合せの運行</th><td>燃料法・燃費法では、運行の燃料を積荷のトンキロの割合で分けています。改良トンキロ法の積載率は、運行の積荷の合計 ÷ 最大積載量です</td></tr>'
       . '<tr><th>荷待ち・荷役等</th><td>荷待ち時間は到着（予約より早く着いたときは予約の時刻、着いてすぐ受付をしたときは受付の時刻）から荷役開始まで、荷主等の都合で待った時間だけ。荷役等時間は荷役開始から終了まで（国土交通省関係物資の流通の効率化に関する法律施行規則 第5条・第6条）' . (($tot['wait_excluded'] ?? 0) ? '。荷主都合でないとして数えなかった待ち ' . h(kc_hm($tot['wait_excluded'])) : '') . '</td></tr>'
       . ($s['report_note'] !== '' ? '<tr><th>取り決め</th><td>' . nl2br(h($s['report_note'])) . '</td></tr>' : '') . '</table>';
    if ($bad = array_filter($r['bad'], fn($b) => $b['shipper'] === $a['shipper'])) echo '<p><b>記録が足りず算定できなかった運行が ' . count($bad) . ' 件あり、合計に入っていません。</b></p>';
    echo '<h2 class="pb">運行の明細</h2><p style="margin:0 0 2mm">日付は月-日。重量と輸送距離は貴社の貨物の分、積載率は運行の積荷の合計 ÷ 最大積載量です。</p><div class="scroll"><table><tr><th>日付</th><th>車両</th><th>行き先・品名</th><th class="n">重量（kg）</th><th class="n">輸送距離</th><th class="n">トンキロ</th><th class="n">積載率</th><th>方法</th><th class="n">CO2（kg）</th><th class="n">荷待ち</th><th class="n">荷役等</th></tr>';
    foreach (kc_calc_range($a['from'] . '-01', kc_month_end($a['to']), $a['m'], $a['shipper']) as $x) foreach ($x['loads'] as $l) {
        if ((int)$l['shipper_id'] !== $a['shipper']) continue; $c = $x['c']; $rr = $c['loads'][(int)$l['id']];
        echo '<tr><td class="d">' . h(substr((string)$x['t']['run_on'], 5)) . '</td><td>' . h(kc_name('vehicles', (int)$x['t']['vehicle_id'])) . '</td><td>' . h(trim((kc_trip_shared($x['loads'], (int)$l['shipper_id']) ? '積合せ・' : $x['t']['to_place'] . ' ') . $l['item'])) . '</td><td class="n">' . kc_fmt($rr['weight_kg'], 0) . '</td><td class="n">' . kc_fmt($rr['dist_km'], 1) . '</td><td class="n">' . kc_fmt($rr['tkm'], 2) . '</td><td class="n">' . ($c['load_rate'] !== null ? kc_fmt($c['load_rate'], 0) . '%' : '—') . '</td><td class="d">' . h($c['method'] ? kc_method_short($c['method']) : '算定できない') . '</td><td class="n">' . ($c['method'] ? kc_fmt($rr['co2_kg'], 2) : '—') . '</td><td class="n">' . ($rr['wait'] !== null ? $rr['wait'] . '分' : '—') . '</td><td class="n">' . ($rr['handling'] !== null ? $rr['handling'] . '分' : '—') . '</td></tr>';
    }
    echo '</table></div><div class="sign"><div>作成</div><div>確認</div></div>'
       . '<p class="foot">この報告書は、当社の運行の記録と上の式・係数から出した目安です。貴社が国に出す届出・報告（省エネ法・物流効率化法など）に使う値と方法は、貴社でお確かめください。重量とトンキロは当社が運んだ分だけです。</p></div></body></html>';
}
/** 荷主ごとの集計（A4 横）。 */
function kc_print_summary(): void
{
    $a = kc_report_args(); $r = kc_report($a['from'], $a['to'], $a['m']);
    kc_print_head('荷主ごとの集計｜' . KC_NAME, 'A4 landscape');
    echo '<div class="sheet"><h1>荷主ごとの輸送 CO2 排出量と運行の集計</h1><div class="meta"><span>' . h(KC_ORG_NAME) . '</span><span>' . h(kc_period($a)) . '・' . h(kc_method_short($a['m'])) . '</span><span>印刷した日 ' . h(kc_today()) . '</span></div><div class="scroll"><table>' . kc_print_cols('荷主');
    foreach ($r['shippers'] as $sid => $nm) echo '<tr><td>' . h($nm) . '</td>' . kc_print_cells($r['acc'][$sid]['total']) . '</tr>';
    echo '</table></div><p class="foot">入れた記録と告示第66号の式、算定省令の係数から出した目安です。</p></div></body></html>';
}
/** 運行の一覧（A4 横・運行の画面と同じ絞り込み）。 */
function kc_print_trips(): void
{
    [$xs, $f] = kc_trip_filter();
    kc_print_head('運行の一覧｜' . KC_NAME, 'A4 landscape');
    echo '<div class="sheet"><h1>運行の一覧</h1><div class="meta"><span>' . h(KC_ORG_NAME) . '</span><span>' . h(kc_ym_label($f['ym'])) . '・' . count($xs) . '件</span><span>印刷した日 ' . h(kc_today()) . '</span></div><div class="scroll"><table><tr><th>日付</th><th>車両</th><th>運転者</th><th>行き先</th><th>積荷</th><th class="n">走行距離</th><th class="n">燃料（記録）</th><th class="n">積載率</th><th>方法</th><th class="n">CO2（kg）</th></tr>';
    foreach ($xs as $x) { $t = $x['t']; $c = $x['c']; $ld = array(); foreach ($x['loads'] as $l) $ld[] = h(kc_name('shippers', (int)$l['shipper_id']) . ' ' . $l['item'] . ' ' . ($l['weight_kg'] !== '' ? $l['weight_kg'] . 'kg' : ''));
        echo '<tr><td class="d">' . h($t['run_on']) . '</td><td>' . h(kc_name('vehicles', (int)$t['vehicle_id'])) . '</td><td>' . h(kc_name('drivers', (int)$t['driver_id'])) . '</td><td>' . h(trim($t['from_place'] . ' → ' . $t['to_place'], ' →')) . '</td><td>' . implode('<br>', $ld) . '</td><td class="n">' . h($t['distance_km']) . '</td><td class="n">' . h($t['fuel_l']) . '</td><td class="n">' . ($c['load_rate'] !== null ? kc_fmt($c['load_rate'], 0) . '%' : '—') . '</td><td>' . h($c['method'] ? kc_method_short($c['method']) : $c['why']) . '</td><td class="n">' . ($c['method'] ? kc_fmt($c['co2_kg'], 1) : '—') . '</td></tr>'; }
    echo '</table></div></div></body></html>';
}
