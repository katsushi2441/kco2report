<?php
/**
 * 論理の試験（画面を開かずに関数を呼ぶ）。  php tests/logic_cli.php
 * データは outputs/test_logic/（毎回作り直す）。今日を 2026-12-21 に固定して、告示第66号の式と表・算定省令の係数・荷待ち時間の数え方・
 * 荷主ごとの集計・運転日報の CSV の取り込み・MCP（読むだけと下書き）を、手で計算した答え（tests の中のコメント）と突き合わせる。
 * 「php tests/logic_cli.php demo」は、デモの見本が思ったとおりに出るかを、本当の今日で確かめる。
 */
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(function (int $no, string $msg, string $file, int $line) { if (str_starts_with($msg, 'Cannot modify header') || str_contains($msg, 'headers already sent')) return true; throw new ErrorException($msg . ' (' . basename($file) . ':' . $line . ')', 0, $no, $file, $line); });
$root = dirname(__DIR__);
$demo = ($argv[1] ?? '') === 'demo';
$dir = $root . '/outputs/test_logic' . ($demo ? '_demo' : '');
if (is_dir($dir)) exec('rm -rf ' . escapeshellarg($dir));
mkdir($dir, 0700, true);
define('KC_DATA_DIR', $dir);
define('KC_PASS', 'x');
define('KC_ORG_NAME', '試験運輸');
if (!$demo) define('KC_TODAY', '2026-12-21');
require $root . '/public/kco2report.php';

$n = 0; $bad = array();
function ok(string $what, $got, $want): void
{
    global $n, $bad; $n++;
    $g = $got === $want;
    echo ($g ? '  OK  ' : '  NG  ') . $what . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ($g ? '' : '（答え ' . json_encode($want, JSON_UNESCAPED_UNICODE) . '）') . "\n";
    if (!$g) $bad[] = $what;
}
function fin(): void { global $n, $bad; echo "\n確かめた数: {$n}  違い: " . ($bad ? implode('・', $bad) : 'なし') . "\n"; exit($bad ? 1 : 0); }

if ($demo) {
    echo "■ デモの見本（今日 " . kc_today() . "）\n";
    require $root . '/demo/demo_seed/seed.php';
    kc_demo_seed_run(kc_db());
    ok('車両', count(kc_all('SELECT id FROM vehicles')), 5);
    ok('荷主', count(kc_all('SELECT id FROM shippers')), 4);
    $nt = count(kc_all('SELECT id FROM trips')); ok('運行は100件以上', $nt >= 100, true);
    $w = kc_warnings();
    ok('最大積載量が未記入の車両が1台', array_column(array_column($w['vehicle'], 'v'), 'plate'), array('見本 100 か 11-05'));
    ok('算定できない運行に増トンと回送がある', count($w['trip']) >= 2, true);
    ok('積載率が100%を超える運行が1件', count($w['over']), 1);
    $ym = substr(kc_today(), 0, 7); $prev = kc_add_months($ym, -1); $r = kc_report($prev, $prev);
    ok('先月は4社とも集計に出る', count($r['shippers']), 4);
    $s2 = (int)kc_one("SELECT id FROM shippers WHERE name LIKE '見本製紙%'")['id'];
    ok('見本製紙は燃料法（4t の満タン法）', array_keys($r['methods'][$s2]), array('fuel'));
    $s3 = (int)kc_one("SELECT id FROM shippers WHERE name LIKE '海月精機%'")['id'];
    ok('海月精機は燃費法（大型・燃料の記録なし）', array_keys($r['methods'][$s3]), array('nenpi'));
    ok('先月の CO2 は 0 より大きい', $r['acc'][$s2]['total']['co2_kg'] > 0, true);
    fin();
}

echo "■ 係数（算定省令 別表第一：軽油 38.0GJ/kL×0.0188tC/GJ×44/12＝2.619467・揮発油 33.4×0.0187×44/12＝2.290127）\n";
ok('軽油の CO2（kg/L）', round(kc_co2_default('keiyu'), 6), 2.619467);
ok('揮発油の CO2（kg/L）', round(kc_co2_default('kihatsu'), 6), 2.290127);
ok('告示 別表第1 の軽油の発熱量', kc_fuels()['keiyu']['heat_kokuji'], 37.7);

echo "■ 改良トンキロ法の式（告示 4(1)⑦ 軽油・その他：15.0/(0.4^0.812)/(4999^0.654)＝0.120268）\n";
ok('軽油・その他・積載率40%・4999kg', round(kc_tonkiro_x('keiyu', 'other', 40, 4999), 6), 0.120268);
ok('揮発油に (6)(7) の式は無い', kc_tonkiro_coef('kihatsu', 'k67'), null);
ok('式の番号', kc_tonkiro_coef('keiyu', 'k5')[3], '⑤');

echo "■ 別表第2・第3\n";
ok('事業用・軽油・3750kg・(6)(7) の燃費', kc_table_value('nenpi', 'jigyo', 'keiyu', 3750, 'k67'), 6.33);
ok('事業用・軽油・13500kg・その他の燃費', kc_table_value('nenpi', 'jigyo', 'keiyu', 13500, 'other'), 2.66);
ok('自家用・揮発油・1500kg・(5) の燃費', kc_table_value('nenpi', 'jika', 'kihatsu', 1500, 'k5'), 9.01);
ok('軽油・4000kg・(5) は表に無い', kc_table_value('nenpi', 'jigyo', 'keiyu', 4000, 'k5'), null);
ok('事業用・軽油・3750kg・その他の別表第3', kc_table_value('tonkiro', 'jigyo', 'keiyu', 3750, 'other'), 0.192);
ok('境目：軽油 2000kg は 2,000kg 以上 4,000kg 未満', kc_ranges('keiyu')[kc_range_ix('keiyu', 2000)][2], '2,000kg 以上 4,000kg 未満');
ok('境目：揮発油 499kg は 500kg 未満', kc_range_ix('kihatsu', 499), 0);

echo "■ 入力の読み方\n";
ok('令和の日付', kc_date('令和8年4月1日'), '2026-04-01');
ok('時刻（9時5分）', kc_time('9時5分'), '09:05');
ok('時刻（0930）', kc_time('0930'), '09:30');
ok('日をまたぐ分', kc_mins('23:50', '00:20'), 30);

echo "■ 荷待ち時間（国交省令 第5条）\n";
$L = fn(array $x) => $x + array('arrive' => '', 'appt' => '', 'uketsuke' => '', 'start' => '', 'end' => '', 'not_ninushi' => 0);
ok('予約より早く着いた：予約 8:30 から 9:05 まで', kc_wait($L(array('arrive' => '08:10', 'appt' => '08:30', 'start' => '09:05')))['mins'], 35);
ok('予約より遅く着いた：到着 8:40 から 9:00 まで', kc_wait($L(array('arrive' => '08:40', 'appt' => '08:30', 'start' => '09:00')))['mins'], 20);
ok('着いてすぐ受付：受付 10:22 から 10:50 まで', kc_wait($L(array('arrive' => '10:20', 'uketsuke' => '10:22', 'start' => '10:50')))['mins'], 28);
ok('荷主都合でない待ちは数えない', kc_wait($L(array('arrive' => '10:20', 'start' => '10:50', 'not_ninushi' => 1))), array('mins' => 0, 'excluded' => 30, 'from' => '10:20'));
ok('予約より前に荷役を始めた：待ちなし', kc_wait($L(array('arrive' => '08:00', 'appt' => '09:00', 'start' => '08:40')))['mins'], 0);
ok('時刻が無ければ null', kc_wait($L(array()))['mins'], null);

echo "■ 1つの運行の算定\n";
$vA = kc_insert('vehicles', array('plate' => '試験 4t', 'name' => '', 'use' => 'jigyo', 'fuel' => 'keiyu', 'maxload' => '3750', 'nenpi_actual' => '', 'grade' => 'k67', 'active' => 1, 'note' => ''));
$vB = kc_insert('vehicles', array('plate' => '試験 4t その他', 'name' => '', 'use' => 'jigyo', 'fuel' => 'keiyu', 'maxload' => '3750', 'nenpi_actual' => '', 'grade' => 'other', 'active' => 1, 'note' => ''));
$vC = kc_insert('vehicles', array('plate' => '試験 最大積載量なし', 'name' => '', 'use' => 'jigyo', 'fuel' => 'keiyu', 'maxload' => '', 'nenpi_actual' => '', 'grade' => 'other', 'active' => 1, 'note' => ''));
$sA = kc_insert('shippers', array('name' => '試験荷主A', 'contact' => '', 'address' => '', 'tel' => '', 'email' => '', 'report_note' => '', 'note' => ''));
$sB = kc_insert('shippers', array('name' => '試験荷主B', 'contact' => '', 'address' => '', 'tel' => '', 'email' => '', 'report_note' => '', 'note' => ''));
$mk = function (int $v, string $day, string $dist, string $fuel, array $loads, int $ru = 0): int { $t = kc_insert('trips', array('run_on' => $day, 'vehicle_id' => $v, 'driver_id' => null, 'from_place' => '', 'to_place' => '', 'trip_no' => '', 'distance_km' => $dist, 'fuel_l' => $fuel, 'rate_unknown' => $ru, 'note' => '', 'source' => '')); foreach ($loads as $l) kc_insert('loads', $l + array('trip_id' => $t, 'item' => '', 'arrive' => '', 'appt' => '', 'uketsuke' => '', 'start' => '', 'end' => '', 'not_ninushi' => 0)); return $t; };
// 荷主A 1000kg×50km（50トンキロ）＋荷主B 2000kg×100km（200トンキロ）→ 積載率 3000/3750＝80%
$two = array(array('shipper_id' => $sA, 'weight_kg' => '1000', 'dist_km' => '50', 'arrive' => '08:10', 'appt' => '08:30', 'start' => '09:05', 'end' => '09:40'), array('shipper_id' => $sB, 'weight_kg' => '2000', 'dist_km' => '100'));
$t1 = $mk($vA, '2026-11-10', '100', '50', $two);
$c = kc_calc_trip(kc_get('trips', $t1), kc_loads_of($t1), kc_get('vehicles', $vA), 'auto');
$ids = array_column(kc_loads_of($t1), 'id');
ok('自動は燃料があるので燃料法', $c['method'], 'fuel');
ok('積載率 80%', round($c['load_rate'], 6), 80.0);
ok('燃料法：荷主A はトンキロの割合 50/250＝20%', round($c['loads'][$ids[0]]['share'], 6), 0.2);
ok('燃料法：運行の CO2＝50L×2.619467', round($c['co2_kg'], 3), round(50 * 2.619467, 3));
ok('燃料法：荷主B の燃料 40L', round($c['loads'][$ids[1]]['fuel_l'], 6), 40.0);
ok('エネルギー＝50L÷1000×37.7GJ', round($c['gj'], 6), 1.885);
ok('荷主A の荷待ち 35分・荷役等 35分', array($c['loads'][$ids[0]]['wait'], $c['loads'][$ids[0]]['handling']), array(35, 35));
$c = kc_calc_trip(kc_get('trips', $t1), kc_loads_of($t1), kc_get('vehicles', $vA), 'nenpi');
ok('燃費法：100km÷6.33km/L＝15.797788L', round($c['fuel_l'], 6), 15.797788);
$t2 = $mk($vB, '2026-11-11', '100', '', $two);
$c = kc_calc_trip(kc_get('trips', $t2), kc_loads_of($t2), kc_get('vehicles', $vB), 'tonkiro');
$ids2 = array_column(kc_loads_of($t2), 'id');
ok('改良トンキロ法：x＝15.0/0.8^0.812/3750^0.654 → 荷主A 50トンキロ×x＝4.133669L', round($c['loads'][$ids2[0]]['fuel_l'], 6), 4.133669);
ok('改良トンキロ法：荷主B 200トンキロ×x＝16.534678L', round($c['loads'][$ids2[1]]['fuel_l'], 6), 16.534678);
$t3 = $mk($vB, '2026-11-12', '100', '', $two, 1);
$c = kc_calc_trip(kc_get('trips', $t3), kc_loads_of($t3), kc_get('vehicles', $vB), 'tonkiro');
ok('積載率が分からない：別表第3 0.192×250トンキロ＝48L', array($c['method'], round($c['fuel_l'], 6)), array('tonkiro_t', 48.0));
$t4 = $mk($vC, '2026-11-13', '100', '', $two);
$c = kc_calc_trip(kc_get('trips', $t4), kc_loads_of($t4), kc_get('vehicles', $vC), 'auto');
ok('最大積載量なし・燃料なしは算定できない', array($c['method'], $c['why']), array('', '車両の最大積載量が未記入'));
$c = kc_calc_trip(kc_get('trips', $t4), kc_loads_of($t4), kc_get('vehicles', $vC), 'fuel');
ok('燃料法を選んで燃料が無ければ理由を出す', $c['why'], '燃料使用量が未記入');
kc_update('vehicles', $vC, array('nenpi_actual' => '5'));
$c = kc_calc_trip(kc_get('trips', $t4), kc_loads_of($t4), kc_get('vehicles', $vC), 'nenpi');
ok('実測の燃費があれば最大積載量なしでも燃費法：100÷5＝20L', round($c['fuel_l'], 6), 20.0);

echo "■ 荷主ごとの集計（2026年11月・自動）\n";
$r = kc_report('2026-11', '2026-11', 'auto', $sA);
$a = $r['acc'][$sA]['2026-11'];
ok('荷主A の運行は4件', $a['trips'], 4);
ok('荷主A の重量 4t・トンキロ 200', array(round($a['weight_kg'], 3), round($a['tkm'], 3)), array(4000.0, 200.0));
ok('荷主A の荷待ち 140分（35×4）', $a['wait'], 140);
ok('荷主A の合計と月が同じ', round($r['acc'][$sA]['total']['co2_kg'], 6), round($a['co2_kg'], 6));
ok('自動の内訳：燃料ありは燃料法、無ければ燃費法（実測の燃費の車両も）', $r['methods'][$sA], array('fuel' => 1, 'nenpi' => 3));
$r2 = kc_report('2026-11', '2026-11', 'tonkiro', $sA);
ok('改良トンキロ法を選ぶと：式2件・別表第3 1件・最大積載量なし1件は算定できない', array($r2['methods'][$sA], $r2['acc'][$sA]['total']['ng']), array(array('tonkiro' => 2, 'tonkiro_t' => 1), 1));
ok('年度の当社分の重量（荷主A）', round(kc_fy_volume($sA, 2026)['weight_t'], 3), 4.0);
// 平均積載率は運行ごとに1回：荷主A の積荷2件（1000＋500kg → 40%）の運行と、3000kg（80%）の運行 → (40＋80)÷2＝60%
$mk($vA, '2026-10-05', '100', '30', array(array('shipper_id' => $sA, 'weight_kg' => '1000', 'dist_km' => '50'), array('shipper_id' => $sA, 'weight_kg' => '500', 'dist_km' => '30')));
$mk($vA, '2026-10-06', '100', '30', array(array('shipper_id' => $sA, 'weight_kg' => '3000', 'dist_km' => '50')));
ok('平均積載率は運行ごとに1回数える（60%）', round(kc_report('2026-10', '2026-10', 'auto', $sA)['acc'][$sA]['2026-10']['rate'], 6), 60.0);
ok('積合せの判定：荷主A と B の運行は積合せ・A だけの運行は違う', array(kc_trip_shared(kc_loads_of($t1), $sA), kc_trip_shared(array(array('shipper_id' => $sA)), $sA)), array(true, false));

echo "■ 運転日報の CSV\n";
$csv = "日付,運行番号,車両,運転者,出発地,到着地,走行距離（km）,燃料使用量（L）,荷主,品名,重量（kg）,輸送距離（km）,到着時刻,予約時刻,受付時刻,荷役開始,荷役終了,荷主都合でない\n"
     . "2026/12/1,1,試験 4t,試験 太郎,本社,団地,186,42.5,試験荷主A,食品,2800,82,8:10,8:30,,9:05,9:40,\n"
     . "2026/12/1,1,試験 4t,試験 太郎,,,,,新しい荷主C,紙,900,95,10:20,,10:22,10:50,11:10,1\n"
     . "2026/12/2,,新しい車両,,本社,港,50,,試験荷主B,部品,500,50,,,,,,\n"
     . ",,試験 4t,,,,,,,,,,,,,,,\n";
$res = kc_import_csv(mb_convert_encoding($csv, 'SJIS-win', 'UTF-8'));
ok('Shift_JIS を読んで運行2件・積荷3件・飛ばした1行', array($res['trips_added'], $res['loads'], $res['skipped']), array(2, 3, 1));
ok('足した台帳の名前', $res['added'], array('運転者「試験 太郎」', '荷主「新しい荷主C」', '車両「新しい車両」'));
$tr = kc_one("SELECT * FROM trips WHERE run_on = '2026-12-01'"); $ls = kc_loads_of((int)$tr['id']);
ok('同じ運行番号の2行は積合せの1運行', count($ls), 2);
ok('走行距離と燃料は最初の行から', array($tr['distance_km'], $tr['fuel_l']), array('186', '42.5'));
ok('荷主都合でない印', (int)$ls[1]['not_ninushi'], 1);
$res = kc_import_csv($csv);
ok('同じ CSV（UTF-8）をもう一度：番号のある運行は入れ直し', array($res['trips_added'], $res['trips_updated']), array(1, 1));
ok('入れ直しても積荷は2件のまま', count(kc_loads_of((int)$tr['id'])), 2);
ok('見出しが無い CSV は止める', isset(kc_import_csv("a,b\n1,2\n")['error']), true);

echo "■ MCP\n";
$s = kc_mcp_cmd('summary', array());
ok('summary の荷主の数', $s['shippers'], 3);
$rep = kc_mcp_cmd('report', array('from' => '2026-11', 'to' => '2026-11', 'shipper_id' => $sA, 'method' => 'fuel'));
ok('report：燃料法だけだと算定できない積荷がある', $rep['shippers'][0]['total']['loads_not_calculable'] > 0, true);
ok('report：係数', $rep['co2_factor_kg_per_l']['keiyu'], 2.6195);
$dr = kc_mcp_cmd('draft_trip', array('run_on' => '2026-12-20', 'vehicle_id' => $vA, 'distance_km' => '120', 'loads' => array(array('shipper_id' => $sA, 'weight_kg' => '1500', 'arrive' => '9:00', 'start' => '9:20')), 'memo' => '日報の写真から'));
ok('draft_trip は下書きに入り、運行は増えない', array((int)kc_one('SELECT COUNT(*) n FROM drafts')['n'], (int)kc_one("SELECT COUNT(*) n FROM trips WHERE run_on = '2026-12-20'")['n']), array(1, 0));
ok('draft_trip：台帳に無い荷主は断る', kc_mcp_cmd('draft_trip', array('run_on' => '2026-12-20', 'vehicle_id' => $vA, 'loads' => array(array('shipper_id' => 999))))['_code'], 400);
ok('知らない命令', kc_mcp_cmd('delete', array())['_code'], 400);
ok('rules の閾値（9万トン・3000万トンキロ）', array(kc_mcp_cmd('rules', array())['thresholds']['butsuryu_tokutei_ninushi_t'], kc_mcp_cmd('rules', array())['thresholds']['shoene_tokutei_ninushi_ton_km']), array(90000, 30000000));
fin();
