<?php
/**
 * Kurage 輸送CO2レポート（kco2report）
 *
 * 運送会社が、車両・運転者・荷主・運行（日付・走行距離・燃料・積荷の重さと輸送距離・荷待ちと荷役の時刻）を記録し、
 * 荷主ごと・月ごとの CO2 排出量（燃料法・燃費法・改良トンキロ法）と、荷待ち時間・荷役等時間・積載率をまとめて、荷主に渡す報告書（印刷・CSV）にする。
 * 式と表は「貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法」（平成18年経済産業省告示第66号）、
 * CO2 への換算は算定省令 別表第一、荷待ち時間・荷役等時間の数え方は国土交通省関係物資の流通の効率化に関する法律施行規則 第5条・第6条で確かめた。
 * 数字は入れた記録から出した目安で、荷主の届出・報告の中身を決めるのは荷主。
 *
 *   ?p=            ホーム          ?p=trips     運行の一覧     ?p=trip_edit&id=  運行（積荷・荷待ち）
 *   ?p=report      荷主への報告     ?p=summary   荷主ごとの集計  ?p=import  運転日報の CSV
 *   ?p=vehicles    車両            ?p=drivers   運転者          ?p=shippers 荷主     ?p=drafts AI の下書き   ?p=rules 決まりと出どころ
 *
 * 置くもの: kco2report.php / kco2report_seido.php / kco2report_print.php / kco2report-mascot.png / kco2report_config.php
 * データ : kco2report_data/（SQLite。初回に .htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kco2report_seido.php';
require __DIR__ . '/kco2report_print.php';
define('KC_HOME', PHP_SAPI === 'cli' && !getenv('KC_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(KC_HOME . '/kco2report_config.php')) require KC_HOME . '/kco2report_config.php';
function kc_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kc_def('KC_ORG_NAME', '株式会社サンプル運輸');   // 画面と報告書に出す運送会社の名前
kc_def('KC_ORG_INFO', '');                       // 報告書に添える住所・電話など（1行）
kc_def('KC_PASS', '');                           // 入る合言葉（空のままでは入れない。デモを除く）
kc_def('KC_DATA_DIR', KC_HOME . '/kco2report_data');
kc_def('KC_DEMO', false);                        // デモ（訪問者ごとに別のデータを作り、2日で消す）
kc_def('KC_API_TOKEN', '');                      // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kc_def('KC_BRAND_COLOR', '#1f5f99');
const KC_NAME = 'Kurage 輸送CO2レポート';

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kc_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kco2report.php'), '?'); }
function kc_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kc_self() . ($q ? '?' . http_build_query($q) : ''); }
function kc_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kc_now(): string { return date('Y-m-d H:i:s'); }
function kc_today(): string { return defined('KC_TODAY') ? KC_TODAY : date('Y-m-d'); }
/** 日付の入力を Y-m-d にする（2026-04-01・2026/4/1・2026年4月1日・令和8年4月1日・20260401）。読めなければ ''。 */
function kc_date(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    if ($s === '') return '';
    $era = array('令和' => 2018, 'R' => 2018, '平成' => 1988, 'H' => 1988);
    if (preg_match('/^(令和|平成|R|H)\s*(\d{1,2}|元)\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})/u', $s, $m)) { $y = ($m[2] === '元' ? 1 : (int)$m[2]) + $era[$m[1]]; $mo = (int)$m[3]; $d = (int)$m[4]; }
    elseif (preg_match('/^(\d{4})\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})/u', $s, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    elseif (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    else return '';
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
}
/** 時刻を HH:MM にする（9:05・0905・9時5分）。読めなければ ''。 */
function kc_time(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    if ($s === '') return '';
    if (preg_match('/^(\d{1,2})\s*[:：時]\s*(\d{1,2})/u', $s, $m) || preg_match('/^(\d{1,2})(\d{2})$/', $s, $m)) { $hh = (int)$m[1]; $mm = (int)$m[2]; return ($hh < 24 && $mm < 60) ? sprintf('%02d:%02d', $hh, $mm) : ''; }
    return '';
}
/** HH:MM から HH:MM までの分。終わりが始めより前なら日をまたいだとみる。どちらか空なら null。 */
function kc_mins(string $from, string $to): ?int
{
    if ($from === '' || $to === '') return null;
    $a = (int)substr($from, 0, 2) * 60 + (int)substr($from, 3, 2); $b = (int)substr($to, 0, 2) * 60 + (int)substr($to, 3, 2);
    return $b >= $a ? $b - $a : $b + 1440 - $a;
}
function kc_hm(?int $m): string { if ($m === null) return '—'; return intdiv($m, 60) . '時間' . sprintf('%02d', $m % 60) . '分'; }
function kc_num(string $s): ?float { $s = str_replace(array(',', ' ', 'km', 'kg', 'L', 'ℓ'), '', mb_convert_kana(trim($s), 'as', 'UTF-8')); return is_numeric($s) ? (float)$s : null; }
function kc_fmt(float $n, int $dec = 1): string { return number_format($n, $dec, '.', ','); }
function kc_add_months(string $ym, int $n): string { $t = (int)substr($ym, 0, 4) * 12 + (int)substr($ym, 5, 2) - 1 + $n; return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1); }
function kc_ym(string $s, string $def): string { return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $s) ? $s : $def; }
function kc_month_end(string $ym): string { return $ym . '-' . date('t', strtotime($ym . '-01 12:00')); }
function kc_fy(string $ymd): int { return (int)substr($ymd, 0, 4) - ((int)substr($ymd, 5, 2) < 4 ? 1 : 0); }
function kc_ym_label(string $ym): string { return (int)substr($ym, 0, 4) . '年' . (int)substr($ym, 5, 2) . '月'; }

/* ================= 入力欄の決まり ================= */
/** k=列 l=見出し t=text|date|time|select|check|textarea|vehicle|driver|shipper o=選ぶ欄 ph=例 w=幅（1=全幅・2=半分・3=3分の1） req=必須 help=説明 num=数 */
function kc_spec(string $t): array
{
    $fuels = array('' => '（選ぶ）'); foreach (kc_fuels() as $k => $f) $fuels[$k] = $f['name'];
    $grades = array('other' => 'その他のもの（燃費を把握できない・下の基準を下回る）', 'k234' => '燃費判断基準等 1 1-1(2)(3)(4) の基準を上回る（揮発油は (2)）', 'k5' => '燃費判断基準等 1 1-1(5) の基準を上回る', 'k67' => '燃費判断基準等 1 1-1(6)又は(7) の基準を上回る（軽油だけ）');
    $S = array(
        'vehicle' => array(
            array('k' => 'plate', 'l' => '登録番号', 'req' => 1, 'ph' => '例：名古屋 100 か 12-34', 'w' => 3), array('k' => 'name', 'l' => '車名・車種', 'ph' => '例：4t 平ボディ', 'w' => 3), array('k' => 'use', 'l' => '事業用・自家用', 't' => 'select', 'o' => kc_uses(), 'req' => 1, 'w' => 3),
            array('k' => 'fuel', 'l' => '燃料', 't' => 'select', 'o' => $fuels, 'req' => 1, 'w' => 3), array('k' => 'maxload', 'l' => '最大積載量（kg）', 'req' => 1, 'num' => 1, 'ph' => '例：3750', 'w' => 3, 'help' => '車検証の「最大積載量」。改良トンキロ法の式と、燃費法の表の区分に使います'),
            array('k' => 'nenpi_actual', 'l' => '実測の燃費（km/L・分かれば）', 'num' => 1, 'ph' => '例：6.2', 'w' => 3, 'help' => '入れると燃費法はこの値を使います（告示 3(2)）。空なら告示 別表第2 の値'),
            array('k' => 'grade', 'l' => '燃費の基準の区分', 't' => 'select', 'o' => $grades, 'w' => 1, 'help' => '分からなければ「その他のもの」。告示の表と式は、燃費判断基準等（平成27年経済産業省・国土交通省告示第1号）のどの基準を上回るかで分かれます。燃料が揮発油のときは (6)(7) は選べません'),
            array('k' => 'active', 'l' => '使っている（外すと一覧と入力の候補から外れる）', 't' => 'check', 'w' => 2), array('k' => 'note', 'l' => 'メモ', 'w' => 2),
        ),
        'driver' => array(
            array('k' => 'name', 'l' => '運転者の名前', 'req' => 1, 'w' => 3), array('k' => 'office', 'l' => '営業所', 'w' => 3), array('k' => 'active', 'l' => '在籍している', 't' => 'check', 'w' => 3), array('k' => 'note', 'l' => 'メモ', 'w' => 1),
        ),
        'shipper' => array(
            array('k' => 'name', 'l' => '荷主の名前', 'req' => 1, 'ph' => '例：株式会社〇〇食品', 'w' => 2), array('k' => 'contact', 'l' => '担当者（報告書の宛名）', 'ph' => '例：物流部 〇〇様', 'w' => 2),
            array('k' => 'address', 'l' => '住所', 'w' => 2), array('k' => 'tel', 'l' => '電話番号', 'w' => 3), array('k' => 'email', 'l' => 'メール', 'w' => 3),
            array('k' => 'report_note', 'l' => '報告書に添える言葉', 't' => 'textarea', 'w' => 1, 'help' => '例：「積合せの便は、トンキロの割合で燃料を按分しています」など、この荷主との取り決め'), array('k' => 'note', 'l' => 'メモ（社内用・報告書に出ない）', 'w' => 1),
        ),
        'trip' => array(
            array('k' => 'run_on', 'l' => '運行の日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'vehicle_id', 'l' => '車両', 't' => 'vehicle', 'req' => 1, 'w' => 3), array('k' => 'driver_id', 'l' => '運転者', 't' => 'driver', 'w' => 3),
            array('k' => 'from_place', 'l' => '出発地', 'w' => 3), array('k' => 'to_place', 'l' => '到着地（主な行き先）', 'w' => 3), array('k' => 'trip_no', 'l' => '運行番号（日報の番号）', 'w' => 3),
            array('k' => 'distance_km', 'l' => '走行距離（km・空車の帰りも含む）', 'num' => 1, 'ph' => '例：186', 'w' => 3, 'help' => '燃費法で使います'), array('k' => 'fuel_l', 'l' => '燃料使用量（L・分かれば）', 'num' => 1, 'ph' => '例：42.5', 'w' => 3, 'help' => '満タン法の給油量など。入れると燃料法で数えられます'),
            array('k' => 'rate_unknown', 'l' => '積載率が分からない（他の荷物の重さを把握していない）', 't' => 'check', 'w' => 3, 'help' => '印を付けると、改良トンキロ法の式でなく告示 別表第3 の値を使います'),
            array('k' => 'note', 'l' => 'メモ', 'w' => 1),
        ),
    );
    return $S[$t];
}
/** 運行の積荷の欄（1つの運行に何件でも）。 */
function kc_load_cols(): array
{
    return array('shipper_id' => '荷主', 'item' => '品名', 'weight_kg' => '重量（kg）', 'dist_km' => '輸送距離（km）', 'arrive' => '到着', 'appt' => '予約・指定', 'uketsuke' => '受付', 'start' => '荷役開始', 'end' => '荷役終了', 'not_ninushi' => '荷主都合でない待ち');
}

/* ================= データの置き場 ================= */
function kc_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KC_DEMO) return $id;
    $c = (string)($_COOKIE['kc_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KC_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('kc_d', $id, array('expires' => time() + 86400 * 2, 'path' => rtrim(str_replace('\\', '/', dirname(kc_self())), '/') . '/', 'secure' => kc_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kc_dir(): string
{
    $d = KC_DATA_DIR . (KC_DEMO ? '/demo/' . kc_sandbox() : '');
    if (!is_dir($d)) { mkdir($d, 0700, true); if (KC_DEMO) kc_demo_sweep(); }
    if (!is_file(KC_DATA_DIR . '/.htaccess')) @file_put_contents(KC_DATA_DIR . '/.htaccess', "Require all denied\n");
    return $d;
}
function kc_rmtree(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? kc_rmtree($f) : @unlink($f); @rmdir($d); }
function kc_demo_sweep(): void { foreach (glob(KC_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) kc_rmtree($d); }
function kc_ensure_table(PDO $db, string $table, array $cols, string $extra): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT' . ($extra !== '' ? ', ' . $extra : '') . ')');
    $have = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
    foreach ($cols as $k => $type) if (!in_array($k, $have, true)) $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $k . ' ' . $type);
}
function kc_spec_cols(array $spec): array { $o = array(); foreach ($spec as $f) $o[$f['k']] = in_array($f['t'] ?? 'text', array('check', 'vehicle', 'driver', 'shipper'), true) ? 'INTEGER' : "TEXT NOT NULL DEFAULT ''"; return $o; }
function kc_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kc_dir() . '/kco2report.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KC_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)');
    kc_ensure_table($db, 'vehicles', kc_spec_cols(kc_spec('vehicle')), '');
    kc_ensure_table($db, 'drivers', kc_spec_cols(kc_spec('driver')), '');
    kc_ensure_table($db, 'shippers', kc_spec_cols(kc_spec('shipper')), '');
    kc_ensure_table($db, 'trips', kc_spec_cols(kc_spec('trip')) + array('source' => "TEXT NOT NULL DEFAULT ''"), '');
    $lc = array(); foreach (array_keys(kc_load_cols()) as $k) $lc[$k] = in_array($k, array('shipper_id', 'not_ninushi'), true) ? 'INTEGER' : "TEXT NOT NULL DEFAULT ''";
    kc_ensure_table($db, 'loads', $lc, 'trip_id INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE');
    kc_ensure_table($db, 'drafts', array('data' => "TEXT NOT NULL DEFAULT '{}'", 'note' => "TEXT NOT NULL DEFAULT ''"), '');
    $db->exec('CREATE INDEX IF NOT EXISTS t_d ON trips(run_on); CREATE INDEX IF NOT EXISTS t_v ON trips(vehicle_id); CREATE INDEX IF NOT EXISTS l_t ON loads(trip_id); CREATE INDEX IF NOT EXISTS l_s ON loads(shipper_id)');
    if ($new && KC_DEMO) kc_demo_seed($db);
    if (KC_DEMO) @touch(kc_dir());
    return $db;
}
function kc_one(string $sql, array $a = array()): ?array { $s = kc_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function kc_all(string $sql, array $a = array()): array { $s = kc_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function kc_exec(string $sql, array $a = array()): void { kc_db()->prepare($sql)->execute($a); }
function kc_set(string $k, ?string $v = null): string
{
    if ($v !== null) { kc_exec('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', array($k, $v)); return $v; }
    return (string)(kc_one('SELECT v FROM settings WHERE k = ?', array($k))['v'] ?? '');
}
function kc_insert(string $table, array $v): int
{
    $v += array('created_at' => kc_now(), 'updated_at' => kc_now());
    kc_exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')', array_values($v));
    return (int)kc_db()->lastInsertId();
}
function kc_update(string $table, int $id, array $v): void
{
    $v['updated_at'] = kc_now();
    kc_exec('UPDATE ' . $table . ' SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($v))) . ' WHERE id = ?', array_merge(array_values($v), array($id)));
}
function kc_get(string $table, int $id): ?array { return $id ? kc_one('SELECT * FROM ' . $table . ' WHERE id = ?', array($id)) : null; }
function kc_name(string $table, ?int $id): string { static $c = array(); if (!$id) return ''; $k = $table . $id; if (!isset($c[$k])) { $r = kc_get($table, $id); $c[$k] = (string)($r[$table === 'vehicles' ? 'plate' : 'name'] ?? ''); } return $c[$k]; }

/* ================= 算定（告示 第66号の式と表・算定省令の係数） ================= */
/** CO2 の係数（kg-CO2/L）。設定で変えていなければ算定省令の値。 */
function kc_co2_factor(string $fuel): float { $v = kc_num(kc_set('co2_' . $fuel)); return ($v !== null && $v > 0) ? $v : kc_co2_default($fuel); }
function kc_default_method(): string { $m = kc_set('method'); return isset(kc_methods()[$m]) ? $m : 'auto'; }
/** 車両の記録で表と式が使えるか。使えないときは理由の言葉。 */
function kc_vehicle_problem(?array $v): string
{
    if (!$v) return '車両が選ばれていない';
    if (!isset(kc_fuels()[$v['fuel']])) return '車両の燃料が未記入';
    $ml = kc_num((string)$v['maxload']);
    if ($ml === null || $ml <= 0) return '車両の最大積載量が未記入';
    $g = $v['grade'] ?: 'other';
    if (!isset(kc_grades($v['fuel'])[$g])) return '燃費の基準の区分がこの燃料に無い';
    if (kc_table_value('nenpi', $v['use'] ?: 'jigyo', $v['fuel'], $ml, $g) === null) return '告示の表に、この最大積載量と燃費の基準の区分の値が無い';
    return '';
}
/** 燃費（km/L）。実測があれば実測（告示 3(2)）、無ければ別表第2（告示 3(1)）。 */
function kc_nenpi(array $v): array
{
    $a = kc_num((string)$v['nenpi_actual']);
    if ($a !== null && $a > 0) return array($a, '実測の燃費');
    $t = kc_table_value('nenpi', $v['use'] ?: 'jigyo', $v['fuel'], (float)kc_num((string)$v['maxload']), $v['grade'] ?: 'other');
    return array($t, '告示 別表第2');
}
/** 改良トンキロ法の燃料使用原単位（L/トンキロ）。y: 積載率（%）・z: 最大積載量（kg）。 */
function kc_tonkiro_x(string $fuel, string $grade, float $y, float $z): ?float
{
    $c = kc_tonkiro_coef($fuel, $grade);
    if (!$c || $y <= 0 || $z <= 0) return null;
    return $c[0] / pow($y / 100, $c[1]) / pow($z, $c[2]);
}
/**
 * 1つの運行の算定。積荷ごとに トンキロ・燃料（L）・エネルギー（GJ）・CO2（kg）を出す。
 * 燃料法・燃費法は運行の燃料を積荷のトンキロの割合で分ける（トンキロが無ければ積荷の数で等分）。改良トンキロ法は積荷ごとに式で出す。
 * 戻り値: ['method' => 使った方法, 'why' => 算定できない理由, 'fuel_l', 'load_rate' => 積載率（%）, 'tkm', 'weight_kg', 'loads' => [load_id => [...]], 'note' => 使った値の説明]
 */
function kc_calc_trip(array $t, array $loads, ?array $v, string $method = ''): array
{
    $method = $method ?: kc_default_method();
    $dist = (float)(kc_num((string)$t['distance_km']) ?? 0); $fuelIn = (float)(kc_num((string)$t['fuel_l']) ?? 0);
    $rows = array(); $wsum = 0.0; $tsum = 0.0;
    foreach ($loads as $l) {
        $w = (float)(kc_num((string)$l['weight_kg']) ?? 0); $d = kc_num((string)$l['dist_km']); $d = ($d === null || $d <= 0) ? $dist : $d;
        $tk = $w / 1000 * $d; $wsum += $w; $tsum += $tk;
        $wait = kc_wait($l);
        $rows[(int)$l['id']] = array('weight_kg' => $w, 'dist_km' => $d, 'tkm' => $tk, 'fuel_l' => 0.0, 'gj' => 0.0, 'co2_kg' => 0.0, 'wait' => $wait['mins'], 'wait_excluded' => $wait['excluded'], 'handling' => kc_mins((string)$l['start'], (string)$l['end']));
    }
    $out = array('method' => '', 'why' => '', 'fuel_l' => 0.0, 'gj' => 0.0, 'co2_kg' => 0.0, 'load_rate' => null, 'tkm' => $tsum, 'weight_kg' => $wsum, 'loads' => $rows, 'note' => '');
    $prob = kc_vehicle_problem($v);
    $ml = $v ? (float)(kc_num((string)$v['maxload']) ?? 0) : 0.0;
    if ($ml > 0 && $wsum > 0 && !(int)$t['rate_unknown']) $out['load_rate'] = $wsum / $ml * 100;
    $actual = $v && isset(kc_fuels()[$v['fuel'] ?? '']) && (kc_num((string)$v['nenpi_actual']) ?? 0) > 0;
    if ($method === 'auto') $method = $fuelIn > 0 ? 'fuel' : ($dist > 0 && ($prob === '' || $actual) ? 'nenpi' : 'tonkiro');
    $fuel = $v['fuel'] ?? '';
    if ($method === 'fuel') {
        if ($fuelIn <= 0) { $out['why'] = '燃料使用量が未記入'; return $out; }
        if (!isset(kc_fuels()[$fuel])) { $out['why'] = '車両の燃料が未記入'; return $out; }
        $total = $fuelIn; $out['note'] = '燃料使用量 ' . kc_fmt($fuelIn, 1) . 'L';
    } elseif ($method === 'nenpi') {
        if ($prob !== '' && !$actual) { $out['why'] = $prob; return $out; }
        if ($dist <= 0) { $out['why'] = '走行距離が未記入'; return $out; }
        [$np, $src] = kc_nenpi($v);
        if (!$np) { $out['why'] = '燃費の値が無い'; return $out; }
        $total = $dist / $np; $out['note'] = '走行距離 ' . kc_fmt($dist, 1) . 'km ÷ 燃費 ' . $np . 'km/L（' . $src . '）';
    } elseif ($method === 'tonkiro') {
        if ($prob !== '') { $out['why'] = $prob; return $out; }
        if ($tsum <= 0) { $out['why'] = '積荷の重量か輸送距離が未記入'; return $out; }
        $g = $v['grade'] ?: 'other';
        if ((int)$t['rate_unknown']) {
            $x = kc_table_value('tonkiro', $v['use'] ?: 'jigyo', $fuel, $ml, $g); $method = 'tonkiro_t';
            $out['note'] = '告示 別表第3 ' . $x . 'L/トンキロ';
        } else {
            $x = kc_tonkiro_x($fuel, $g, $out['load_rate'] ?? 0, $ml);
            $c = kc_tonkiro_coef($fuel, $g);
            $out['note'] = '告示 4(1)' . $c[3] . ' 積載率 ' . kc_fmt((float)$out['load_rate'], 1) . '%・最大積載量 ' . kc_fmt($ml, 0) . 'kg → ' . round((float)$x, 4) . 'L/トンキロ';
        }
        if (!$x) { $out['why'] = '燃料使用原単位が出せない'; return $out; }
        $total = $tsum * $x;
    } else { $out['why'] = '算定方法が分からない'; return $out; }
    $out['method'] = $method; $out['fuel_l'] = $total;
    $heat = kc_fuels()[$fuel]['heat_kokuji']; $cf = kc_co2_factor($fuel); $n = count($rows);
    foreach ($rows as $id => $r) {
        $share = $tsum > 0 ? $r['tkm'] / $tsum : ($n ? 1 / $n : 0);
        $f = $total * $share;
        $rows[$id]['fuel_l'] = $f; $rows[$id]['gj'] = $f / 1000 * $heat; $rows[$id]['co2_kg'] = $f * $cf; $rows[$id]['share'] = $share;
    }
    $out['loads'] = $rows; $out['gj'] = $total / 1000 * $heat; $out['co2_kg'] = $total * $cf;
    return $out;
}
/**
 * 荷待ち時間（分）。国交省令 第5条第2項：到着した時刻から荷役等を開始した時刻まで（荷主等の都合で待機した時間に限る）。
 * 決められた受渡しの時刻より前に着いたときはその時刻から、到着後すぐに受付をしたときは受付の時刻から数える（同項第1号・第2号）。
 * 「荷主都合でない待ち」に印があれば数えない（excluded に入れる）。
 */
function kc_wait(array $l): array
{
    $arr = (string)$l['arrive']; $st = (string)$l['start']; if ($arr === '' || $st === '') return array('mins' => null, 'excluded' => 0, 'from' => '');
    $from = $arr; $ap = (string)$l['appt']; $uk = (string)$l['uketsuke'];
    if ($ap !== '' && $ap > $arr) $from = $ap;            // 第1号：決められた時刻より前に着いた
    elseif ($uk !== '' && $uk >= $arr) $from = $uk;       // 第2号：到着後に受付をした
    $m = kc_mins($from, $st);
    if ($m !== null && $m > 720) $m = 0;   // 開始が数え始めより前（予約より早く始めた等）は待ちなし（12時間を超える差は前とみる）
    if ((int)$l['not_ninushi']) return array('mins' => 0, 'excluded' => (int)$m, 'from' => $from);
    return array('mins' => $m, 'excluded' => 0, 'from' => $from);
}
/** 運行にほかの荷主の積荷があるか（荷主に渡す明細で、ほかの荷主の行き先を出さないため）。 */
function kc_trip_shared(array $loads, int $sid): bool { foreach ($loads as $l) if ((int)$l['shipper_id'] && (int)$l['shipper_id'] !== $sid) return true; return false; }
function kc_loads_of(int $trip_id): array { return kc_all('SELECT * FROM loads WHERE trip_id = ? ORDER BY id', array($trip_id)); }
/** 期間の運行を算定する（積荷ごとの行に、運行と荷主の名前を添える）。 */
function kc_calc_range(string $from, string $to, string $method = '', int $shipper = 0, int $vehicle = 0): array
{
    $trips = kc_all('SELECT * FROM trips WHERE run_on >= ? AND run_on <= ?' . ($vehicle ? ' AND vehicle_id = ' . $vehicle : '') . ' ORDER BY run_on, id', array($from, $to));
    $out = array();
    foreach ($trips as $t) {
        $loads = kc_loads_of((int)$t['id']); $v = kc_get('vehicles', (int)$t['vehicle_id']);
        if ($shipper && !array_filter($loads, fn($l) => (int)$l['shipper_id'] === $shipper)) continue;
        $out[] = array('t' => $t, 'v' => $v, 'loads' => $loads, 'c' => kc_calc_trip($t, $loads, $v, $method));
    }
    return $out;
}
/** 荷主ごと・月ごとの集計。$shipper=0 なら全部の荷主。 */
function kc_report(string $fromYm, string $toYm, string $method = '', int $shipper = 0): array
{
    $from = $fromYm . '-01'; $to = kc_month_end($toYm);
    $acc = array(); $tot = array(); $bad = array(); $methods = array();
    $blank = fn() => array('trips' => array(), 'loads' => 0, 'weight_kg' => 0.0, 'tkm' => 0.0, 'fuel_l' => 0.0, 'gj' => 0.0, 'co2_kg' => 0.0, 'wait' => 0, 'wait_n' => 0, 'wait_excluded' => 0, 'handling' => 0, 'handling_n' => 0, 'rates' => array(), 'ng' => 0);
    foreach (kc_calc_range($from, $to, $method, $shipper) as $x) {
        $ym = substr((string)$x['t']['run_on'], 0, 7);
        foreach ($x['loads'] as $l) {
            $sid = (int)$l['shipper_id']; if (!$sid || ($shipper && $sid !== $shipper)) continue;
            $r = $x['c']['loads'][(int)$l['id']];
            foreach (array(array($sid, $ym), array($sid, 'total')) as [$s, $k]) {
                if (!isset($acc[$s][$k])) $acc[$s][$k] = $blank();
                $a = &$acc[$s][$k];
                $a['trips'][(int)$x['t']['id']] = 1; $a['loads']++; $a['weight_kg'] += $r['weight_kg']; $a['tkm'] += $r['tkm'];
                if ($x['c']['method'] !== '') { $a['fuel_l'] += $r['fuel_l']; $a['gj'] += $r['gj']; $a['co2_kg'] += $r['co2_kg']; } else $a['ng']++;
                if ($r['wait'] !== null) { $a['wait'] += $r['wait']; $a['wait_n']++; } $a['wait_excluded'] += $r['wait_excluded'];
                if ($r['handling'] !== null) { $a['handling'] += $r['handling']; $a['handling_n']++; }
                if ($x['c']['load_rate'] !== null) $a['rates'][(int)$x['t']['id']] = (float)$x['c']['load_rate'];   // 同じ運行に同じ荷主の積荷が2件あっても1回だけ数える
                unset($a);
            }
            if ($x['c']['method'] === '') $bad[] = array('t' => $x['t'], 'shipper' => $sid, 'why' => $x['c']['why']);
            else $methods[$sid][$x['c']['method']] = ($methods[$sid][$x['c']['method']] ?? 0) + 1;
        }
    }
    foreach ($acc as $s => $ms) foreach ($ms as $k => $a) { $acc[$s][$k]['trips'] = count($a['trips']); $acc[$s][$k]['rate'] = $a['rates'] ? array_sum($a['rates']) / count($a['rates']) : null; }
    $names = array(); foreach (array_keys($acc) as $s) $names[$s] = kc_name('shippers', $s);
    asort($names);
    $months = array(); for ($m = $fromYm; $m <= $toYm; $m = kc_add_months($m, 1)) $months[] = $m;
    return array('from' => $fromYm, 'to' => $toYm, 'months' => $months, 'method' => $method ?: kc_default_method(), 'shippers' => $names, 'acc' => $acc, 'bad' => $bad, 'methods' => $methods);
}
/** 年度の当社分の重量とトンキロ（荷主の届出の目安を確かめる材料。荷主が他の会社に頼んだ分は入らない）。 */
function kc_fy_volume(int $shipper, int $fy): array
{
    $w = 0.0; $tk = 0.0;
    foreach (kc_calc_range($fy . '-04-01', ($fy + 1) . '-03-31', 'auto', $shipper) as $x) foreach ($x['loads'] as $l) if ((int)$l['shipper_id'] === $shipper) { $r = $x['c']['loads'][(int)$l['id']]; $w += $r['weight_kg']; $tk += $r['tkm']; }
    return array('weight_t' => $w / 1000, 'tkm' => $tk);
}
/** 入力の不足（ホームと MCP）。 */
function kc_warnings(): array
{
    $out = array('vehicle' => array(), 'trip' => array(), 'over' => array());
    foreach (kc_all('SELECT * FROM vehicles WHERE active = 1 ORDER BY plate') as $v) { $p = kc_vehicle_problem($v); if ($p !== '') $out['vehicle'][] = array('v' => $v, 'why' => $p); }
    $from = kc_add_months(substr(kc_today(), 0, 7), -2) . '-01';
    foreach (kc_calc_range($from, kc_today(), 'auto') as $x) {
        if (!$x['loads']) $out['trip'][] = array('t' => $x['t'], 'why' => '積荷（荷主）が無い');
        elseif ($x['c']['method'] === '') $out['trip'][] = array('t' => $x['t'], 'why' => $x['c']['why']);
        if ($x['c']['load_rate'] !== null && $x['c']['load_rate'] > 100) $out['over'][] = array('t' => $x['t'], 'rate' => $x['c']['load_rate']);
    }
    return $out;
}

/* ================= 画面の共通部品 ================= */
function kc_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
    $robots = !KC_DEMO;   // 社内に置く前提なので、デモ以外は検索に出さない
    if ($robots) header('X-Robots-Tag: noindex');
    $c = h(KC_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . ($robots ? '<meta name="robots" content="noindex">' : '') . '<meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#164a78;--ink:#16202a;--mut:#5a6672;--line:#d9e3ec;--paper:#f4f8fb;--soft:#e4eef7}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1180px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:16.5px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #c8d3dd}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.ng{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.q{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok{background:#e4f0fa;color:#164a78;border:1px solid #a9c8e4}.lv.gray{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}'
       . 'input[type=text],input[type=password],input[type=search],input[type=file],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:80px;line-height:1.7}'
       . 'label.f{display:block;font-size:13px;font-weight:800;margin:10px 0 4px}label.c{display:inline-flex;gap:6px;align-items:flex-start;margin:10px 12px 2px 0;font-size:14.5px;font-weight:700}label.c input{margin-top:6px}.req{color:#b42318}'
       . '.fg{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:0 12px}.fg>*{min-width:0}.w1{grid-column:span 6}.w2{grid-column:span 3}.w3{grid-column:span 2}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#eaf1f7;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}td.d{white-space:nowrap}'
       . 'table.ld td{padding:4px}table.ld input[type=text],table.ld select{font-size:14px;padding:5px 7px;min-width:70px}table.ld td.w{min-width:170px}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px;min-width:0;display:block}.stat b{display:block;font-size:24px;line-height:1.2}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}.stat b.ng{color:#a11d1d}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.info{background:#eaf3fb;border:1px solid #b5d0e8;color:#123a5e;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e4f0fa;border:1px solid #a9c8e4;color:#164a78;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.bar select,.bar input[type=text]{width:auto;max-width:100%}li{overflow-wrap:anywhere}'
       . 'details.box{background:#f4f8fb;border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:8px 0}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:760px){.grid2{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}.w2,.w3{grid-column:span 6}nav.tabs{margin-left:0;width:100%}.scroll-x>table{min-width:680px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff;font-size:10.5pt}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}.scroll-x{overflow:visible}}'
       . '</style></head><body>';
}
function kc_top(string $on = ''): void
{
    $tabs = array('' => 'ホーム', 'trips' => '運行', 'report' => '荷主への報告', 'summary' => '荷主ごとの集計', 'import' => '運転日報の CSV', 'vehicles' => '車両', 'shippers' => '荷主');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kc_u()) . '"><img src="kco2report-mascot.png" width="32" height="36" alt="Kurage"><span>' . KC_NAME . '<small>' . h(KC_ORG_NAME) . '</small></span></a>';
    if ($on !== 'login') { echo '<nav class="tabs">'; foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kc_u($p)) . '">' . h($t) . '</a>'; echo '</nav>'; }
    echo '</div></header><div class="wrap">';
    if (KC_DEMO) echo '<div class="demo">これはデモです。入っているのは架空の運送会社の見本のデータで、あなた専用です（ほかの人には見えません）。2日たつと消えます。運行を足したり、荷主への報告書を印刷したりして試せます。</div>';
}
function kc_foot(): void
{
    echo '<p class="mut noprint" style="margin-top:16px">CO2 排出量・エネルギー使用量・荷待ち時間・荷役等時間は、入れた記録と、告示・省令で確かめた式と係数から出した<b>目安</b>です。荷主が国に出す届出・報告の中身を決めるのは荷主です。式と係数の出どころは <a href="' . h(kc_u('rules')) . '">決まりと出どころ</a> に載せています。</p>';
    echo '</div><footer>' . KC_NAME . '　<a href="' . h(kc_u('drivers')) . '">運転者</a>　<a href="' . h(kc_u('drafts')) . '">AI の下書き</a>　<a href="' . h(kc_u('rules')) . '">決まりと出どころ</a>　<a href="' . h(kc_u('settings')) . '">設定</a>';
    if (!KC_DEMO && kc_in()) echo '　<a href="' . h(kc_u('logout')) . '">ログアウト</a>';
    if (KC_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kco2report-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kc_csrf(): string { if (empty($_SESSION['kc_csrf'])) $_SESSION['kc_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kc_csrf']) . '">'; }
function kc_csrf_ok(): bool { return isset($_SESSION['kc_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kc_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kc_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KC_PASS); }
function kc_in(): bool { return KC_DEMO || (isset($_SESSION['kc_in']) && hash_equals(kc_fp(), (string)$_SESSION['kc_in'])); }
function kc_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function kc_go(string $url): void { header('Location: ' . $url); }
function kc_404(string $why = '見つかりません'): void { http_response_code(404); kc_head($why . '｜' . KC_NAME); kc_top(''); echo '<div class="card"><h1>' . h($why) . '</h1><a class="btn" href="' . h(kc_u()) . '">はじめの画面へ</a></div>'; kc_foot(); }
function kc_msgs(string $msg, string $err): string { return ($msg !== '' ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err !== '' ? '<div class="err">' . h($err) . '</div>' : ''); }
function kc_tag(string $cls, string $text): string { return '<span class="lv ' . h($cls) . '">' . h($text) . '</span>'; }
function kc_opts(string $table, bool $activeOnly = false): array
{
    $o = array('' => '（選ぶ）');
    $col = $table === 'vehicles' ? 'plate' : 'name';
    foreach (kc_all('SELECT id, ' . $col . ' n' . ($table !== 'shippers' ? ', active' : '') . ' FROM ' . $table . ' ORDER BY ' . $col) as $x) if (!$activeOnly || $table === 'shippers' || (int)$x['active']) $o[(string)$x['id']] = $x['n'];
    return $o;
}

/* ----- 欄を描く・読む ----- */
function kc_fields(array $spec, array $v): string
{
    $o = '<div class="fg">';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text'; $val = (string)($v[$k] ?? ''); $w = 'w' . ($f['w'] ?? 2);
        $lab = h($f['l']) . (!empty($f['req']) ? ' <span class="req">*</span>' : '');
        if ($t === 'check') { $o .= '<div class="' . $w . '"><label class="c"><input type="checkbox" id="f_' . h($k) . '" name="' . h($k) . '" value="1"' . ((int)$val ? ' checked' : '') . '> <span>' . $lab . '</span></label>' . (!empty($f['help']) ? '<p class="mut" style="margin:0 0 0 24px">' . h($f['help']) . '</p>' : '') . '</div>'; continue; }
        $o .= '<div class="' . $w . '"><label class="f" for="f_' . h($k) . '">' . $lab . '</label>';
        if (in_array($t, array('select', 'vehicle', 'driver', 'shipper'), true)) {
            $opts = $t === 'select' ? $f['o'] : kc_opts($t . 's', true);
            if ($t !== 'select' && $val !== '' && !isset($opts[$val])) $opts[$val] = kc_name($t . 's', (int)$val);
            $o .= '<select id="f_' . h($k) . '" name="' . h($k) . '">'; foreach ($opts as $ok => $ot) $o .= '<option value="' . h($ok) . '"' . ((string)$ok === $val ? ' selected' : '') . '>' . h($ot) . '</option>'; $o .= '</select>';
        } elseif ($t === 'textarea') $o .= '<textarea id="f_' . h($k) . '" name="' . h($k) . '">' . h($val) . '</textarea>';
        else $o .= '<input type="text" id="f_' . h($k) . '" name="' . h($k) . '" value="' . h($val) . '"' . (!empty($f['ph']) ? ' placeholder="' . h($f['ph']) . '"' : ($t === 'date' ? ' placeholder="2026-04-01"' : '')) . (!empty($f['num']) ? ' inputmode="decimal"' : '') . ($t === 'date' ? ' autocomplete="off"' : '') . '>';
        if (!empty($f['help'])) $o .= '<p class="mut" style="margin:2px 0 0">' . h($f['help']) . '</p>';
        $o .= '</div>';
    }
    return $o . '</div>';
}
/** 送られた値を欄の決まりで読む。日付は Y-m-d、数は半角の数に揃える。戻り値は [値, エラー]。 */
function kc_read(array $spec, array $src): array
{
    $v = array(); $err = '';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text';
        if ($t === 'check') { $v[$k] = !empty($src[$k]) ? 1 : 0; continue; }
        $raw = trim((string)($src[$k] ?? ''));
        if (in_array($t, array('vehicle', 'driver', 'shipper'), true)) { $v[$k] = (int)$raw ?: null; if (!empty($f['req']) && !$v[$k] && !$err) $err = $f['l'] . 'を選んでください。'; continue; }
        if ($t === 'date' && $raw !== '') { $d = kc_date($raw); if ($d === '' && !$err) $err = $f['l'] . 'は 2026-04-01 のように入れてください。'; $raw = $d ?: $raw; }
        if (!empty($f['num']) && $raw !== '') { $n = kc_num($raw); if (($n === null || $n < 0) && !$err) $err = $f['l'] . 'は数で入れてください。'; $raw = $n === null ? $raw : rtrim(rtrim(sprintf('%.3f', $n), '0'), '.'); }
        if ($t === 'select' && !array_key_exists($raw, $f['o'])) $raw = '';
        if (!empty($f['req']) && $raw === '' && !$err) $err = $f['l'] . ($t === 'select' ? 'を選んでください。' : 'を入れてください。');
        $v[$k] = mb_substr($raw, 0, $t === 'textarea' ? 4000 : 300);
    }
    return array($v, $err);
}
/** 積荷の行（画面の表）を読む。荷主も重量も空の行は飛ばす。 */
function kc_read_loads(array $src): array
{
    $out = array(); $err = '';
    $rows = is_array($src['ld'] ?? null) ? $src['ld'] : array();
    foreach ($rows as $i => $r) {
        if (!is_array($r)) continue;
        $sid = (int)($r['shipper_id'] ?? 0); $w = trim((string)($r['weight_kg'] ?? '')); $item = trim((string)($r['item'] ?? ''));
        if (!$sid && $w === '' && $item === '') continue;
        if (!$sid && !$err) $err = '積荷 ' . ($i + 1) . ' 行目：荷主を選んでください。';
        $l = array('shipper_id' => $sid ?: null, 'item' => mb_substr($item, 0, 100), 'not_ninushi' => !empty($r['not_ninushi']) ? 1 : 0);
        foreach (array('weight_kg', 'dist_km') as $k) { $raw = trim((string)($r[$k] ?? '')); $n = kc_num($raw); if ($raw !== '' && ($n === null || $n < 0) && !$err) $err = '積荷 ' . ($i + 1) . ' 行目：' . kc_load_cols()[$k] . 'は数で入れてください。'; $l[$k] = $raw === '' || $n === null ? '' : rtrim(rtrim(sprintf('%.3f', $n), '0'), '.'); }
        foreach (array('arrive', 'appt', 'uketsuke', 'start', 'end') as $k) { $raw = trim((string)($r[$k] ?? '')); $tm = kc_time($raw); if ($raw !== '' && $tm === '' && !$err) $err = '積荷 ' . ($i + 1) . ' 行目：' . kc_load_cols()[$k] . 'は 9:30 のように入れてください。'; $l[$k] = $tm; }
        $l['_id'] = (int)($r['id'] ?? 0);
        $out[] = $l;
    }
    return array($out, $err);
}
function kc_save_loads(int $trip_id, array $loads): void
{
    $keep = array();
    foreach ($loads as $l) {
        $id = $l['_id']; unset($l['_id']);
        if ($id && kc_one('SELECT id FROM loads WHERE id = ? AND trip_id = ?', array($id, $trip_id))) { kc_update('loads', $id, $l); $keep[] = $id; }
        else $keep[] = kc_insert('loads', $l + array('trip_id' => $trip_id));
    }
    kc_exec('DELETE FROM loads WHERE trip_id = ?' . ($keep ? ' AND id NOT IN (' . implode(',', array_map('intval', $keep)) . ')' : ''), array($trip_id));
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('KC_WEB_TEST')) {
    session_name('kco2report_' . substr(hash('sha256', __DIR__), 0, 12)); session_start();
    $p = (string)($_GET['p'] ?? '');
    if (($_GET['api'] ?? '') === 'mcp') { kc_api_mcp(); exit; }
    if ($p === 'login' || !kc_in()) { kc_page_login(); exit; }
    $id = (int)($_GET['id'] ?? 0);
    switch ($p) {
        case 'settings': kc_page_settings(); break;
        case 'rules': kc_page_rules(); break;
        case 'vehicles': kc_page_list('vehicles'); break;
        case 'vehicle_edit': kc_page_master_edit('vehicles', $id); break;
        case 'drivers': kc_page_list('drivers'); break;
        case 'driver_edit': kc_page_master_edit('drivers', $id); break;
        case 'shippers': kc_page_list('shippers'); break;
        case 'shipper_edit': kc_page_master_edit('shippers', $id); break;
        case 'trips': kc_page_trips(); break;
        case 'trip_edit': kc_page_trip_edit($id); break;
        case 'report': kc_page_report(); break;
        case 'summary': kc_page_summary(); break;
        case 'import': kc_page_import(); break;
        case 'drafts': kc_page_drafts(); break;
        case 'print': kc_page_print(); break;
        case 'csv': kc_page_csv(); break;
        case 'logout': $_SESSION = array(); kc_go(kc_u()); break;
        default: kc_page_home();
    }
}

/* ================= 画面 ================= */
function kc_page_login(): void
{
    $err = '';
    if (kc_post()) {
        if (KC_PASS !== '' && hash_equals((string)KC_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kc_in'] = kc_fp(); kc_go(kc_u()); return; }
        $err = KC_PASS === '' ? '合言葉（KC_PASS）が設定されていません。kco2report_config.php に書いてください。' : '合言葉が違います。';
        usleep(600000);
    }
    kc_head('ログイン｜' . KC_NAME); kc_top('login');
    echo '<div class="card" style="max-width:420px;margin:30px auto"><h1>ログイン</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<form method="post"><label class="f">合言葉</label><input type="password" name="pass" autocomplete="current-password" autofocus><p style="margin-top:12px"><button class="btn">入る</button></p></form>'
       . '<p class="mut">荷主・運行・運転者の記録が入っています。合言葉は担当の人だけに伝えてください。</p></div>';
    kc_foot();
}
/** 数の箱。 */
function kc_stat(string $href, string $n, string $label, bool $bad = false): string { return '<a class="stat" href="' . h($href) . '"><b' . ($bad ? ' class="ng"' : '') . '>' . h($n) . '</b><span>' . h($label) . '</span></a>'; }
function kc_page_home(): void
{
    $ym = substr(kc_today(), 0, 7); $prev = kc_add_months($ym, -1);
    $r = kc_report($prev, $ym); $w = kc_warnings();
    $sum = function (string $m) use ($r): array { $o = array('co2' => 0.0, 'tkm' => 0.0, 'trips' => 0, 'wait' => 0); foreach ($r['acc'] as $a) if (isset($a[$m])) { $o['co2'] += $a[$m]['co2_kg']; $o['tkm'] += $a[$m]['tkm']; $o['wait'] += $a[$m]['wait']; } return $o; };
    $c = $sum($ym); $p = $sum($prev);
    $nt = (int)kc_one('SELECT COUNT(*) n FROM trips WHERE run_on >= ?', array($ym . '-01'))['n'];
    kc_head('ホーム｜' . KC_NAME); kc_top('');
    echo '<div class="card"><h1>荷主に渡す輸送CO2と運行の報告</h1><p class="mut">運行（日付・車両・走行距離・燃料）と積荷（荷主・重量・輸送距離・荷待ちと荷役の時刻）を記録すると、荷主ごと・月ごとの CO2 排出量（燃料法・燃費法・改良トンキロ法）と、荷待ち時間・荷役等時間・積載率をまとめます。報告書は印刷と CSV で荷主に渡せます。</p>';
    if (!kc_one('SELECT id FROM vehicles LIMIT 1')) echo '<div class="note">はじめに「車両」で登録番号・燃料・最大積載量を入れ、「荷主」を足してください。そのあと「運行」で1日ごとの運行と積荷を入れるか、「運転日報の CSV」から取り込みます。</div>';
    echo '<div class="grid4" style="margin-top:8px">'
       . kc_stat(kc_u('summary', array('from' => $ym, 'to' => $ym)), kc_fmt($c['co2'] / 1000, 2) . ' t', kc_ym_label($ym) . 'の CO2（荷主の積荷の分）')
       . kc_stat(kc_u('summary', array('from' => $prev, 'to' => $prev)), kc_fmt($p['co2'] / 1000, 2) . ' t', kc_ym_label($prev) . 'の CO2')
       . kc_stat(kc_u('trips', array('ym' => $ym)), (string)$nt, kc_ym_label($ym) . 'の運行')
       . kc_stat(kc_u('summary', array('from' => $ym, 'to' => $ym)), kc_hm($c['wait']), kc_ym_label($ym) . 'の荷待ち時間（合計）')
       . kc_stat(kc_u('vehicles'), (string)count($w['vehicle']), '表と式が使えない車両（最大積載量など）', (bool)$w['vehicle'])
       . kc_stat('#warn', (string)count($w['trip']), '算定できない運行（直近3か月）', (bool)$w['trip'])
       . kc_stat('#warn', (string)count($w['over']), '積載率が100%を超える運行（直近3か月）', (bool)$w['over'])
       . kc_stat(kc_u('drafts'), (string)(int)kc_one('SELECT COUNT(*) n FROM drafts')['n'], 'AI の下書き（確かめ待ち）')
       . '</div></div>';
    if ($r['shippers']) {
        echo '<div class="card"><div class="bar"><h2 style="margin:0">荷主ごと（' . h(kc_ym_label($prev)) . '・' . h(kc_ym_label($ym)) . '）</h2><span style="flex:1"></span><a class="btn gray sm" href="' . h(kc_u('summary')) . '">荷主ごとの集計</a></div><div class="scroll-x" style="margin-top:8px"><table><tr><th>荷主</th><th class="n">' . h(kc_ym_label($prev)) . ' CO2（kg）</th><th class="n">' . h(kc_ym_label($ym)) . ' CO2（kg）</th><th class="n">トンキロ（今月）</th><th class="n">荷待ち（今月）</th><th></th></tr>';
        foreach ($r['shippers'] as $sid => $nm) { $a = $r['acc'][$sid]; echo '<tr><td><b>' . h($nm) . '</b></td><td class="n">' . (isset($a[$prev]) ? kc_fmt($a[$prev]['co2_kg'], 1) : '—') . '</td><td class="n">' . (isset($a[$ym]) ? kc_fmt($a[$ym]['co2_kg'], 1) : '—') . '</td><td class="n">' . (isset($a[$ym]) ? kc_fmt($a[$ym]['tkm'], 1) : '—') . '</td><td class="n">' . (isset($a[$ym]) ? kc_hm($a[$ym]['wait']) : '—') . '</td><td><a class="btn gray sm" href="' . h(kc_u('report', array('shipper' => $sid, 'from' => $prev, 'to' => $prev))) . '">報告書</a></td></tr>'; }
        echo '</table></div></div>';
    }
    if ($w['trip'] || $w['over'] || $w['vehicle']) {
        echo '<div class="card" id="warn"><h2>確かめたいこと</h2><ul class="mut">';
        foreach ($w['vehicle'] as $x) echo '<li>車両 <a href="' . h(kc_u('vehicle_edit', array('id' => $x['v']['id']))) . '">' . h($x['v']['plate']) . '</a>：' . h($x['why']) . '</li>';
        foreach (array_slice($w['trip'], 0, 30) as $x) echo '<li>' . h($x['t']['run_on']) . ' <a href="' . h(kc_u('trip_edit', array('id' => $x['t']['id']))) . '">' . h(kc_name('vehicles', (int)$x['t']['vehicle_id']) . ' ' . $x['t']['to_place']) . '</a>：' . h($x['why']) . '</li>';
        foreach ($w['over'] as $x) echo '<li>' . h($x['t']['run_on']) . ' <a href="' . h(kc_u('trip_edit', array('id' => $x['t']['id']))) . '">' . h(kc_name('vehicles', (int)$x['t']['vehicle_id'])) . '</a>：積載率 ' . kc_fmt($x['rate'], 1) . '%（重量か最大積載量の入れ間違いかもしれません）</li>';
        echo '</ul></div>';
    }
    kc_foot();
}

function kc_page_settings(): void
{
    $msg = ''; $err = '';
    if (kc_post() && kc_csrf_ok()) {
        $m = (string)($_POST['method'] ?? ''); if (isset(kc_methods()[$m])) kc_set('method', $m);
        foreach (array_keys(kc_fuels()) as $f) { $raw = trim((string)($_POST['co2_' . $f] ?? '')); $n = kc_num($raw); if ($raw === '' ) kc_set('co2_' . $f, ''); elseif ($n !== null && $n > 0 && $n < 10) kc_set('co2_' . $f, (string)$n); else $err = 'CO2 の係数は 2.62 のように入れてください。'; }
        if (!$err) $msg = '保存しました。';
    }
    kc_head('設定｜' . KC_NAME); kc_top('');
    echo '<div class="card" style="max-width:820px"><h1>設定</h1>' . kc_msgs($msg, $err) . '<form method="post">' . kc_csrf() . '<label class="f">いつも使う算定方法</label><select name="method">';
    foreach (kc_methods() as $k => $l) echo '<option value="' . h($k) . '"' . ($k === kc_default_method() ? ' selected' : '') . '>' . h($l) . '</option>';
    echo '</select><p class="mut">荷主への報告の画面で、報告書ごとに変えることもできます。告示は、燃料法・燃費法・トンキロ法のどれで算定してもよい形です（告示 1）。同じ荷主には毎月同じ方法で出すと比べやすくなります。</p>';
    foreach (kc_fuels() as $k => $f) echo '<label class="f">' . h($f['name']) . ' の CO2 の係数（kg-CO2/L）</label><input type="text" name="co2_' . h($k) . '" value="' . h(kc_set('co2_' . $k)) . '" placeholder="空なら ' . round(kc_co2_default($k), 4) . '（算定省令 別表第一：' . $f['heat'] . 'GJ/kL × ' . $f['ef'] . 'tC/GJ × 44/12）" inputmode="decimal">';
    echo '<p class="mut">空のままなら算定省令（令和8年度以降の算定に適用の版）の値で数えます。荷主から別の係数を指定されたときだけ入れてください。</p><p style="margin-top:12px"><button class="btn">保存</button></p></form>'
       . '<h2 style="margin-top:18px">会社の名前・合言葉・AI の窓口</h2><p class="mut">kco2report_config.php に書きます（KC_ORG_NAME・KC_ORG_INFO・KC_PASS・KC_API_TOKEN）。</p></div>';
    kc_foot();
}

function kc_page_rules(): void
{
    kc_head('決まりと出どころ｜' . KC_NAME); kc_top('');
    echo '<div class="card"><h1>決まりと出どころ</h1><p class="mut">告示・省令の本文から写した式と値です。数字は目安で、荷主の届出・報告に使う値は荷主が決めます。</p>';
    echo '<h2>3つの算定方法（告示 第66号）</h2><div class="scroll-x"><table><tr><th>方法</th><th>この台帳での数え方</th><th>根拠</th></tr>'
       . '<tr><td>燃料法</td><td>運行の燃料使用量（L）。積合せの運行は、積荷のトンキロの割合で荷主に分けます</td><td>告示 1(1)</td></tr>'
       . '<tr><td>燃費法</td><td>走行距離（km）÷ 燃費（km/L）。燃費は実測の値、無ければ別表第2（事業用・自家用、燃料、最大積載量、燃費の基準の区分ごと）。荷主への分け方は燃料法と同じ</td><td>告示 1(2)・3</td></tr>'
       . '<tr><td>改良トンキロ法</td><td>積荷ごとに トンキロ（重量 t × 輸送距離 km）× 燃料使用原単位（L/トンキロ）。原単位は積載率と最大積載量の式。積載率が分からない運行は別表第3 の値</td><td>告示 1(3)・4(1)(2)</td></tr>'
       . '</table></div>';
    echo '<h3>改良トンキロ法の式（x：L/トンキロ・y：積載率 %・z：最大積載量 kg）</h3><div class="scroll-x"><table><tr><th>燃料</th><th>燃費の基準の区分</th><th>式</th></tr>';
    foreach (kc_fuels() as $f => $fv) foreach (kc_grades($f) as $g => $gl) { $c = kc_tonkiro_coef($f, $g); echo '<tr><td>' . h($fv['name']) . '</td><td>' . h($gl) . '</td><td class="d">' . h($c[3]) . ' x = ' . $c[0] . ' ／ (y/100)^' . $c[1] . ' ／ z^' . $c[2] . '</td></tr>'; }
    echo '</table></div><p class="mut">積載率は、その運行の積荷の重さの合計 ÷ 最大積載量です（積合せの運行は全部の荷主の分を足します）。</p>';
    foreach (array('nenpi' => '別表第2 燃費（km/L）', 'tonkiro' => '別表第3 積載率が分からないときの燃料使用量（L/トンキロ）') as $wch => $ttl) {
        echo '<h3>' . h($ttl) . '</h3>';
        foreach (kc_uses() as $u => $ul) foreach (kc_fuels() as $f => $fv) {
            echo '<div class="scroll-x"><table style="margin-bottom:8px"><tr><th>' . h($ul . '・' . $fv['name']) . '</th><th class="n">(6)(7) を上回る</th><th class="n">(5) を上回る</th><th class="n">(2)(3)(4) を上回る</th><th class="n">その他</th></tr>';
            foreach (kc_ranges($f) as $i => $rg) { echo '<tr><td>' . h($rg[2]) . '</td>'; foreach (kc_table($wch, $u, $f)[$i] as $val) echo '<td class="n">' . ($val === null ? '—' : h((string)$val)) . '</td>'; echo '</tr>'; }
            echo '</table></div>';
        }
    }
    echo '<h2 style="margin-top:14px">エネルギーと CO2 への換算</h2><div class="scroll-x"><table><tr><th>燃料</th><th>エネルギー（省エネ法の発熱量）</th><th>CO2（算定省令）</th></tr>';
    foreach (kc_fuels() as $k => $f) echo '<tr><td>' . h($f['name']) . '</td><td>1kL = ' . $f['heat_kokuji'] . 'GJ（告示 別表第1）</td><td>' . $f['heat'] . 'GJ/kL × ' . $f['ef'] . 'tC/GJ × 44/12 = ' . round(kc_co2_default($k), 4) . 'kg-CO2/L（算定省令 別表第一・第2条第4項）' . (kc_set('co2_' . $k) !== '' ? '<br><b>設定で ' . h(kc_set('co2_' . $k)) . ' に変えています</b>' : '') . '</td></tr>';
    echo '</table></div><p class="mut">告示の発熱量は省エネ法のエネルギー使用量（GJ）に、算定省令の単位発熱量と排出係数は CO2 に使います（両者の発熱量は版が違うため値が違います）。経済産業省・国土交通省の「物流分野のCO2排出量に関する算定方法ガイドライン」も、CO2 は 燃料使用量 × 単位発熱量 × 排出係数 × 44/12 で、係数は最新のものを使うよう書いています。</p>';
    echo '<h2 style="margin-top:14px">荷待ち時間と荷役等時間（物流効率化法）</h2><div class="scroll-x"><table><tr><th>こと</th><th>決まり（短くしたもの）</th><th>根拠</th></tr>'
       . '<tr><td>荷待ち時間</td><td>運転者が集貨・配達の場所に着いた時刻から荷役等を始めた時刻まで（荷主・場所の管理者などの都合で待機した時間に限る）。決められた受渡しの時刻より前に着いたときはその時刻から、着いてすぐ受付をしたときは受付の時刻から数える</td><td>物流効率化法 第30条第2号・国交省令 第5条</td></tr>'
       . '<tr><td>荷役等時間</td><td>荷役等を始めた時刻から終えた時刻まで（荷役等をしていない時間を除く）。荷役のほか検品・荷造り・仕分・ラベル貼りなど</td><td>物流効率化法 第30条第3号・国交省令 第6条</td></tr>'
       . '<tr><td>荷主の努力義務</td><td>第一種荷主・第二種荷主は、運転者の荷待ち時間等の短縮と、1回の運送ごとの貨物の重量の増加に努める（' . h(KC_BUTSURYU_EFFORT_ON) . ' 施行）</td><td>物流効率化法 第42条</td></tr>'
       . '<tr><td>特定荷主</td><td>年度の貨物の重量が ' . number_format(KC_BUTSURYU_TON) . ' トン以上の荷主は届出、指定されると中長期計画・物流統括管理者・毎年度の報告（' . h(KC_BUTSURYU_TOKUTEI_ON) . ' 施行）</td><td>物流効率化法 第45条〜第48条・施行令 第6条</td></tr>'
       . '<tr><td>省エネ法の特定荷主</td><td>貨物輸送事業者に輸送させる年度の輸送量が ' . number_format(KC_SHOENE_TONKIRO / 10000) . '万トンキロ以上の荷主は届出、指定されると毎年度、輸送のエネルギー使用量と CO2 排出量などを報告</td><td>省エネ法 第113条・第115条・施行令 第12条</td></tr>'
       . '</table></div><p class="mut">この台帳の重量とトンキロは当社が運んだ分だけです。荷主が届出の要否を判断するには、荷主が他の運送会社に頼んだ分も足す必要があります。台帳の荷待ち時間は、入れた時刻から上の決まりで数えた目安で、「受付」は到着してすぐ受付をしたときの時刻を入れてください（到着より後の受付の時刻は、すぐかどうかにかかわらずそこから数えます）。時刻だけで日付を持たないので、数え始めから荷役開始までが12時間を超えるものは前後が逆とみて0分にします。日をまたいで待ったときはメモに残してください。荷主に渡す明細の CSV には運転者の名前を出さず、積合せの運行では出発地・到着地を出しません。</p>';
    echo '<h2 style="margin-top:14px">確かめていないこと（未確認）</h2><ul class="mut">'
       . '<li>告示は e-Gov 法令検索に載っていないため、国土交通省のサイトに載っている告示の PDF（令和4年経済産業省告示第84号による改正まで）の本文で確かめました。そのあとの改正の有無は官報で確かめていません。</li>'
       . '<li>「ロジスティクス分野におけるCO2排出量算定方法 共同ガイドライン Ver.3.2」（令和5年6月）は、荷主間の按分を「輸送量での按分を現在の標準手法、区間別の貨物重量按分を目標となる標準手法」としています（3.4）。この台帳はトンキロ（輸送量）の割合で分けます。按分の単位（運行ごと）と空車の扱いがガイドラインの表 II-5 のどれに当たるかは確かめていません。</li>'
       . '<li>積合せの運行の積載率を、全部の荷主の積荷の合計で出すこと（告示は「輸送させる貨物の重量を最大積載量で除して得た率」）。</li>'
       . '<li>電気・LPG・天然ガスの車両、鉄道・船舶・航空機（告示 別表第4）。この台帳は軽油と揮発油のトラックだけを数えます。</li>'
       . '<li>荷主が届出・報告に使う様式と項目（主務省令の様式）。報告書は荷主が写して使うための一覧で、様式そのものではありません。</li>'
       . '</ul><h2 style="margin-top:14px">確かめた法令と版</h2><ul class="mut">';
    foreach (kc_laws() as $k => $l) echo '<li><a href="' . h(kc_law_url($k)) . '" target="_blank" rel="noopener">' . h($l['name']) . '</a>（' . h($l['ver']) . '）</li>';
    echo '</ul></div>';
    kc_foot();
}

/* ----- 車両・運転者・荷主 ----- */
function kc_master_meta(string $table): array
{
    return array(
        'vehicles' => array('spec' => 'vehicle', 'title' => '車両', 'one' => '車両', 'edit' => 'vehicle_edit', 'col' => 'vehicle_id'),
        'drivers'  => array('spec' => 'driver', 'title' => '運転者', 'one' => '運転者', 'edit' => 'driver_edit', 'col' => 'driver_id'),
        'shippers' => array('spec' => 'shipper', 'title' => '荷主', 'one' => '荷主', 'edit' => 'shipper_edit', 'col' => 'shipper_id'),
    )[$table];
}
function kc_page_list(string $table): void
{
    $m = kc_master_meta($table); $rows = kc_all('SELECT * FROM ' . $table . ' ORDER BY ' . ($table === 'vehicles' ? 'active DESC, plate' : ($table === 'drivers' ? 'active DESC, name' : 'name')));
    $fy = kc_fy(kc_today());
    kc_head($m['title'] . '｜' . KC_NAME); kc_top($table);
    echo '<div class="card"><div class="bar"><h1 style="margin:0">' . h($m['title']) . '</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kc_u($m['edit'])) . '">＋ ' . h($m['one']) . 'を足す</a><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => $table))) . '">CSV</a></div>';
    if ($table === 'vehicles') {
        echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>登録番号</th><th>車名</th><th>事業用・自家用</th><th>燃料</th><th class="n">最大積載量</th><th>燃費の基準の区分</th><th class="n">燃費（燃費法）</th><th>状態</th></tr>';
        foreach ($rows as $v) { $pb = kc_vehicle_problem($v); [$np, $src] = isset(kc_fuels()[$v['fuel']]) && kc_num((string)$v['maxload']) ? kc_nenpi($v) : array(null, ''); echo '<tr><td><a href="' . h(kc_u('vehicle_edit', array('id' => $v['id']))) . '"><b>' . h($v['plate']) . '</b></a></td><td>' . h($v['name']) . '</td><td>' . h(kc_uses()[$v['use']] ?? '') . '</td><td>' . h(kc_fuels()[$v['fuel']]['name'] ?? '') . '</td><td class="n">' . ($v['maxload'] !== '' ? kc_fmt((float)$v['maxload'], 0) . 'kg' : '') . '</td><td>' . h(isset(kc_fuels()[$v['fuel']]) ? (kc_grades($v['fuel'])[$v['grade'] ?: 'other'] ?? '') : '') . '</td><td class="n">' . ($np ? h($np . 'km/L') . '<br><span class="mut">' . h($src) . '</span>' : '—') . '</td><td>' . (!(int)$v['active'] ? kc_tag('gray', '使っていない') : ($pb ? kc_tag('ng', $pb) : kc_tag('ok', '使える'))) . '</td></tr>'; }
    } elseif ($table === 'drivers') {
        echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>運転者</th><th>営業所</th><th class="n">今月の運行</th><th>状態</th></tr>';
        foreach ($rows as $d) echo '<tr><td><a href="' . h(kc_u('driver_edit', array('id' => $d['id']))) . '"><b>' . h($d['name']) . '</b></a></td><td>' . h($d['office']) . '</td><td class="n">' . (int)kc_one('SELECT COUNT(*) n FROM trips WHERE driver_id = ? AND run_on >= ?', array((int)$d['id'], substr(kc_today(), 0, 7) . '-01'))['n'] . '</td><td>' . ((int)$d['active'] ? kc_tag('ok', '在籍') : kc_tag('gray', '退職など')) . '</td></tr>';
    } else {
        echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>荷主</th><th>担当者</th><th class="n">' . $fy . '年度の重量（当社分）</th><th class="n">' . $fy . '年度のトンキロ（当社分）</th><th></th></tr>';
        foreach ($rows as $s) { $vol = kc_fy_volume((int)$s['id'], $fy); echo '<tr><td><a href="' . h(kc_u('shipper_edit', array('id' => $s['id']))) . '"><b>' . h($s['name']) . '</b></a><br><span class="mut">' . h($s['address']) . '</span></td><td>' . h($s['contact']) . '</td><td class="n">' . kc_fmt($vol['weight_t'], 1) . ' t</td><td class="n">' . kc_fmt($vol['tkm'], 0) . '</td><td><a class="btn gray sm" href="' . h(kc_u('report', array('shipper' => $s['id']))) . '">報告書</a></td></tr>'; }
    }
    echo '</table></div>' . (!$rows ? '<p class="mut">まだありません。</p>' : '');
    if ($table === 'shippers') echo '<p class="mut" style="margin-top:8px">年度（4月〜3月）の重量とトンキロは当社が運んだ分だけです。物流効率化法の特定荷主は年度 ' . number_format(KC_BUTSURYU_TON) . ' トン以上、省エネ法の特定荷主は年度 ' . number_format(KC_SHOENE_TONKIRO / 10000) . '万トンキロ以上で、荷主が他社に頼んだ分も含めて荷主が判断します。</p>';
    echo '</div>';
    kc_foot();
}
function kc_page_master_edit(string $table, int $id): void
{
    $m = kc_master_meta($table); $row = kc_get($table, $id); if ($id && !$row) { kc_404(); return; }
    $spec = kc_spec($m['spec']); $err = ''; $v = $row ?: array('active' => 1, 'use' => 'jigyo', 'fuel' => 'keiyu', 'grade' => 'other');
    if (kc_post()) {
        [$v, $err] = kc_read($spec, $_POST);
        if (!kc_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $row) {
            $used = $table === 'shippers' ? (int)kc_one('SELECT COUNT(*) n FROM loads WHERE shipper_id = ?', array($id))['n'] : (int)kc_one('SELECT COUNT(*) n FROM trips WHERE ' . $m['col'] . ' = ?', array($id))['n'];
            if ($used) $err = 'この' . $m['one'] . 'の運行の記録が ' . $used . ' 件あるので消せません。' . ($table !== 'shippers' ? '「使っている」「在籍している」の印を外してください。' : '');
            else { kc_exec('DELETE FROM ' . $table . ' WHERE id = ?', array($id)); kc_go(kc_u($table)); return; }
        }
        if (!$err && $table === 'vehicles') { $pb = kc_vehicle_problem($v); if ($pb !== '' && $pb !== '車両の最大積載量が未記入') $err = $pb . '。燃費の基準の区分を選び直してください。'; }
        if (!$err) { if ($row) kc_update($table, $id, $v); else kc_insert($table, $v); kc_go(kc_u($table)); return; }
    }
    $t = ($row ? $m['one'] . 'を直す' : $m['one'] . 'を足す');
    kc_head($t . '｜' . KC_NAME); kc_top($table);
    echo '<div class="card"><h1>' . h($t) . '</h1>' . kc_msgs('', $err) . '<form method="post">' . kc_csrf() . kc_fields($spec, $v)
       . '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kc_u($table)) . '">戻る</a>'
       . ($row ? '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'消しますか？\')">消す</button>' : '') . '</p></form></div>';
    kc_foot();
}

/* ----- 運行 ----- */
function kc_trip_filter(): array
{
    $ym = kc_ym((string)($_GET['ym'] ?? ''), substr(kc_today(), 0, 7));
    $sid = (int)($_GET['shipper'] ?? 0); $vid = (int)($_GET['vehicle'] ?? 0);
    return array(kc_calc_range($ym . '-01', kc_month_end($ym), '', $sid, $vid), array('ym' => $ym, 'shipper' => $sid, 'vehicle' => $vid));
}
function kc_sel(string $name, array $opts, string $sel): string { $o = '<select name="' . h($name) . '">'; foreach ($opts as $k => $v) $o .= '<option value="' . h($k) . '"' . ((string)$k === $sel ? ' selected' : '') . '>' . h($v) . '</option>'; return $o . '</select>'; }
function kc_ym_opts(int $back = 24, int $fwd = 1): array { $o = array(); $c = substr(kc_today(), 0, 7); for ($i = $fwd; $i >= -$back; $i--) { $m = kc_add_months($c, $i); $o[$m] = kc_ym_label($m); } return $o; }
function kc_page_trips(): void
{
    [$xs, $f] = kc_trip_filter();
    $so = kc_opts('shippers'); $so[''] = 'すべての荷主'; $vo = kc_opts('vehicles'); $vo[''] = 'すべての車両';
    kc_head('運行｜' . KC_NAME); kc_top('trips');
    echo '<div class="card"><div class="bar"><h1 style="margin:0">運行</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kc_u('trip_edit')) . '">＋ 運行を足す</a><a class="btn gray sm" target="_blank" href="' . h(kc_u('print', array('f' => 'trips') + $f)) . '">印刷</a><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => 'trips') + $f)) . '">CSV</a></div>'
       . '<form class="bar noprint" style="margin-top:8px"><input type="hidden" name="p" value="trips">' . kc_sel('ym', kc_ym_opts(), $f['ym']) . kc_sel('shipper', $so, $f['shipper'] ? (string)$f['shipper'] : '') . kc_sel('vehicle', $vo, $f['vehicle'] ? (string)$f['vehicle'] : '') . '<button class="btn gray sm">絞る</button></form>';
    echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>日付</th><th>車両・運転者</th><th>行き先</th><th>積荷（荷主・重量）</th><th class="n">走行距離</th><th class="n">積載率</th><th class="n">CO2（kg）</th><th>算定</th></tr>';
    foreach ($xs as $x) {
        $t = $x['t']; $c = $x['c'];
        $ld = array(); foreach ($x['loads'] as $l) $ld[] = h(kc_name('shippers', (int)$l['shipper_id'])) . ' <span class="mut">' . h($l['item']) . ' ' . ($l['weight_kg'] !== '' ? kc_fmt((float)$l['weight_kg'], 0) . 'kg' : '') . '</span>';
        echo '<tr><td class="d"><a href="' . h(kc_u('trip_edit', array('id' => $t['id']))) . '">' . h($t['run_on']) . '</a>' . ($t['trip_no'] !== '' ? '<br><span class="mut">' . h($t['trip_no']) . '</span>' : '') . '</td><td>' . h(kc_name('vehicles', (int)$t['vehicle_id'])) . '<br><span class="mut">' . h(kc_name('drivers', (int)$t['driver_id'])) . '</span></td><td>' . h(trim($t['from_place'] . ' → ' . $t['to_place'], ' →')) . '</td><td>' . ($ld ? implode('<br>', $ld) : kc_tag('q', '積荷なし')) . '</td><td class="n">' . ($t['distance_km'] !== '' ? kc_fmt((float)$t['distance_km'], 1) . 'km' : '—') . '</td><td class="n">' . ($c['load_rate'] !== null ? kc_fmt($c['load_rate'], 1) . '%' : '—') . '</td><td class="n">' . ($c['method'] !== '' ? kc_fmt($c['co2_kg'], 1) : '—') . '</td><td>' . ($c['method'] !== '' ? kc_tag('ok', kc_method_short($c['method'])) : kc_tag('ng', $c['why'])) . '</td></tr>';
    }
    echo '</table></div>' . (!$xs ? '<p class="mut">この月の運行はまだありません。</p>' : '<p class="mut">' . count($xs) . '件。算定は設定の「' . h(kc_method_short(kc_default_method())) . '」で出しています。</p>') . '</div>';
    kc_foot();
}
function kc_page_trip_edit(int $id): void
{
    $t = kc_get('trips', $id); if ($id && !$t) { kc_404(); return; }
    $draft = (int)($_GET['draft'] ?? 0); $d = $draft ? kc_get('drafts', $draft) : null;
    $err = ''; $msg = ''; $v = $t ?: array('run_on' => kc_today()); $loads = $t ? kc_loads_of($id) : array();
    if (!$t && $d) { $dj = json_decode((string)$d['data'], true) ?: array(); $v = array_merge($v, array_intersect_key($dj, array_flip(array_column(kc_spec('trip'), 'k')))); $loads = array_values(array_filter((array)($dj['loads'] ?? array()), 'is_array')); }
    if (!$t && !$d && ($cp = kc_get('trips', (int)($_GET['copy'] ?? 0)))) { $v = $cp; unset($v['id']); $loads = array_map(function ($l) { unset($l['id']); return $l; }, kc_loads_of((int)$cp['id'])); }
    if (kc_post()) {
        [$v, $err] = kc_read(kc_spec('trip'), $_POST); [$ls, $e2] = kc_read_loads($_POST); $err = $err ?: $e2; $loads = $ls;
        if (!kc_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $t) { kc_exec('DELETE FROM trips WHERE id = ?', array($id)); kc_go(kc_u('trips', array('ym' => substr((string)$t['run_on'], 0, 7)))); return; }
        if (!$err) {
            $db = kc_db(); $db->beginTransaction();
            if ($t) kc_update('trips', $id, $v); else { $id = kc_insert('trips', $v + array('source' => $d ? 'AI の下書き' : '')); }
            kc_save_loads($id, $ls);
            if ($d) kc_exec('DELETE FROM drafts WHERE id = ?', array($draft));
            $db->commit();
            if (!empty($_POST['next'])) { kc_go(kc_u('trip_edit', array('copy' => $id))); return; }
            kc_go(kc_u('trip_edit', array('id' => $id, 'saved' => 1))); return;
        }
    }
    if (!empty($_GET['saved'])) $msg = '保存しました。';
    $title = $t ? '運行（' . $t['run_on'] . '）' : '運行を足す';
    kc_head($title . '｜' . KC_NAME); kc_top('trips');
    echo '<div class="card"><h1>' . h($title) . '</h1>' . kc_msgs($msg, $err) . ($d ? '<div class="info">AI の下書きから入れています。中身を確かめて「保存」を押すと運行になり、下書きは消えます。</div>' : '') . '<form method="post">' . kc_csrf() . kc_fields(kc_spec('trip'), $v);
    echo '<h2 style="margin-top:16px">積荷（荷主ごと）</h2><p class="mut">輸送距離が空なら走行距離で数えます。時刻は 9:30 のように。荷待ち時間は「到着」（予約より早く着いたら「予約・指定」、着いてすぐ受付をしたら「受付」）から「荷役開始」まで、荷役等時間は「荷役開始」から「荷役終了」までです（国交省令 第5条・第6条）。</p><div class="scroll-x"><table class="ld"><tr>';
    foreach (kc_load_cols() as $k => $l) echo '<th>' . h($l) . '</th>';
    echo '</tr>';
    $so = kc_opts('shippers');
    $rows = array_values($loads); $want = max(3, count($rows) + 2); while (count($rows) < $want) $rows[] = array();
    foreach ($rows as $i => $l) {
        echo '<tr><td class="w"><input type="hidden" name="ld[' . $i . '][id]" value="' . (int)($l['id'] ?? $l['_id'] ?? 0) . '">' . kc_sel('ld[' . $i . '][shipper_id]', $so, (string)($l['shipper_id'] ?? '')) . '</td>';
        foreach (array('item', 'weight_kg', 'dist_km', 'arrive', 'appt', 'uketsuke', 'start', 'end') as $k) echo '<td><input type="text" name="ld[' . $i . '][' . $k . ']" value="' . h((string)($l[$k] ?? '')) . '"' . (in_array($k, array('weight_kg', 'dist_km'), true) ? ' inputmode="decimal"' : '') . (in_array($k, array('arrive', 'appt', 'uketsuke', 'start', 'end'), true) ? ' style="min-width:76px"' : '') . '></td>';
        echo '<td><label class="c" style="margin:4px 0"><input type="checkbox" name="ld[' . $i . '][not_ninushi]" value="1"' . (!empty($l['not_ninushi']) ? ' checked' : '') . '> <span style="font-weight:400;font-size:12.5px">数えない</span></label></td></tr>';
    }
    echo '</table></div><p class="mut">行が足りなければ、保存すると空の行が2つ増えます。</p>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><button class="btn ghost" name="next" value="1">保存して同じ車両の次の運行を入れる</button><a class="btn gray" href="' . h(kc_u('trips', array('ym' => substr((string)($v['run_on'] ?? kc_today()), 0, 7)))) . '">戻る</a>'
       . ($t ? '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この運行を消しますか？\')">消す</button>' : '') . '</p></form></div>';
    if ($t) {
        $vh = kc_get('vehicles', (int)$t['vehicle_id']); $lds = kc_loads_of($id);
        echo '<div class="card"><h2>この運行の算定</h2><div class="scroll-x"><table><tr><th>方法</th><th class="n">燃料（L）</th><th class="n">CO2（kg）</th><th>使った値</th></tr>';
        foreach (array('fuel', 'nenpi', 'tonkiro') as $mm) { $c = kc_calc_trip($t, $lds, $vh, $mm); echo '<tr><td>' . h(kc_method_short($c['method'] ?: $mm)) . ($mm === kc_calc_trip($t, $lds, $vh, 'auto')['method'] || ($mm === 'tonkiro' && kc_calc_trip($t, $lds, $vh, 'auto')['method'] === 'tonkiro_t') ? ' ' . kc_tag('ok', '自動ならこれ') : '') . '</td><td class="n">' . ($c['method'] ? kc_fmt($c['fuel_l'], 2) : '—') . '</td><td class="n">' . ($c['method'] ? kc_fmt($c['co2_kg'], 2) : '—') . '</td><td>' . h($c['method'] ? $c['note'] : $c['why']) . '</td></tr>'; }
        $c = kc_calc_trip($t, $lds, $vh);
        echo '</table></div><h3>荷主ごと（' . h(kc_method_short($c['method'])) . '）</h3><div class="scroll-x"><table><tr><th>荷主</th><th class="n">トンキロ</th><th class="n">割合</th><th class="n">CO2（kg）</th><th class="n">荷待ち</th><th class="n">荷役等</th></tr>';
        foreach ($lds as $l) { $r = $c['loads'][(int)$l['id']]; echo '<tr><td>' . h(kc_name('shippers', (int)$l['shipper_id'])) . '</td><td class="n">' . kc_fmt($r['tkm'], 2) . '</td><td class="n">' . (isset($r['share']) ? kc_fmt($r['share'] * 100, 1) . '%' : '—') . '</td><td class="n">' . ($c['method'] ? kc_fmt($r['co2_kg'], 2) : '—') . '</td><td class="n">' . kc_hm($r['wait']) . ($r['wait_excluded'] ? '<br><span class="mut">数えない ' . kc_hm($r['wait_excluded']) . '</span>' : '') . '</td><td class="n">' . kc_hm($r['handling']) . '</td></tr>'; }
        echo '</table></div></div>';
    }
    kc_foot();
}

/* ----- 荷主への報告・荷主ごとの集計 ----- */
function kc_report_args(): array
{
    $def = kc_add_months(substr(kc_today(), 0, 7), -1);
    $from = kc_ym((string)($_GET['from'] ?? ''), $def); $to = kc_ym((string)($_GET['to'] ?? ''), $from); if ($to < $from) $to = $from;
    $m = (string)($_GET['m'] ?? ''); if (!isset(kc_methods()[$m])) $m = kc_default_method();
    return array('from' => $from, 'to' => $to, 'm' => $m, 'shipper' => (int)($_GET['shipper'] ?? 0));
}
function kc_report_form(string $page, array $a, bool $shipper): string
{
    $so = kc_opts('shippers'); unset($so['']);
    $mo = array(); foreach (array_keys(kc_methods()) as $k) $mo[$k] = $k === 'auto' ? '自動（燃料法→燃費法→改良トンキロ法）' : kc_method_short($k);
    return '<form class="bar noprint" style="margin-top:8px"><input type="hidden" name="p" value="' . h($page) . '">' . ($shipper ? kc_sel('shipper', $so, (string)$a['shipper']) : '') . kc_sel('from', kc_ym_opts(), $a['from']) . '〜' . kc_sel('to', kc_ym_opts(), $a['to']) . kc_sel('m', $mo, $a['m']) . '<button class="btn gray sm">出す</button></form>';
}
/** 集計の1行（表のセル）。 */
function kc_acc_cells(?array $x): string
{
    if (!$x) return str_repeat('<td class="n">—</td>', 8);
    return '<td class="n">' . $x['trips'] . '</td><td class="n">' . kc_fmt($x['weight_kg'] / 1000, 2) . '</td><td class="n">' . kc_fmt($x['tkm'], 1) . '</td><td class="n">' . kc_fmt($x['fuel_l'], 1) . '</td><td class="n"><b>' . kc_fmt($x['co2_kg'], 1) . '</b>' . ($x['ng'] ? '<br>' . kc_tag('ng', '算定できない ' . $x['ng']) : '') . '</td><td class="n">' . ($x['rate'] !== null ? kc_fmt($x['rate'], 1) . '%' : '—') . '</td><td class="n">' . kc_hm($x['wait']) . '</td><td class="n">' . kc_hm($x['handling']) . '</td>';
}
function kc_acc_head(string $first): string { return '<tr><th>' . h($first) . '</th><th class="n">運行</th><th class="n">重量（t）</th><th class="n">トンキロ</th><th class="n">燃料（L）</th><th class="n">CO2（kg）</th><th class="n">平均積載率</th><th class="n">荷待ち</th><th class="n">荷役等</th></tr>'; }
function kc_page_report(): void
{
    $a = kc_report_args();
    if (!$a['shipper']) { $f = kc_one('SELECT id FROM shippers ORDER BY name'); $a['shipper'] = $f ? (int)$f['id'] : 0; }
    $s = kc_get('shippers', $a['shipper']);
    kc_head('荷主への報告｜' . KC_NAME); kc_top('report');
    echo '<div class="card"><h1>荷主への報告</h1><p class="mut">荷主を選び、期間（月）と算定方法を決めると、月ごとの CO2 排出量・トンキロ・燃料・積載率・荷待ち時間・荷役等時間と、運行の明細を出します。印刷か CSV で荷主に渡してください。</p>' . kc_report_form('report', $a, true);
    if (!$s) { echo '<p class="mut">荷主がまだありません。</p></div>'; kc_foot(); return; }
    $r = kc_report($a['from'], $a['to'], $a['m'], $a['shipper']); $acc = $r['acc'][$a['shipper']] ?? array();
    $q = array('shipper' => $a['shipper'], 'from' => $a['from'], 'to' => $a['to'], 'm' => $a['m']);
    echo '<div class="bar" style="margin-top:10px"><h2 style="margin:0">' . h($s['name']) . '（' . h(kc_ym_label($a['from']) . ($a['to'] !== $a['from'] ? '〜' . kc_ym_label($a['to']) : '')) . '）</h2><span style="flex:1"></span><a class="btn sm" target="_blank" href="' . h(kc_u('print', array('f' => 'report') + $q)) . '">報告書を印刷</a><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => 'report') + $q)) . '">CSV（月ごと）</a><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => 'report_trips') + $q)) . '">CSV（運行の明細）</a></div>';
    echo '<div class="scroll-x" style="margin-top:8px"><table>' . kc_acc_head('月');
    foreach ($r['months'] as $m) echo '<tr><td class="d">' . h(kc_ym_label($m)) . '</td>' . kc_acc_cells($acc[$m] ?? null) . '</tr>';
    echo '<tr style="background:#f4f8fb"><td><b>合計</b></td>' . kc_acc_cells($acc['total'] ?? null) . '</tr></table></div>';
    $ms = $r['methods'][$a['shipper']] ?? array();
    echo '<p class="mut">算定方法：' . h(kc_methods()[$a['m']]) . ($ms ? '。使った方法の内訳：' . h(implode('・', array_map(fn($k, $n) => kc_method_short($k) . ' ' . $n . '件', array_keys($ms), $ms))) : '') . '。CO2 の係数：' . h(implode('・', array_map(fn($k) => kc_fuels()[$k]['name'] . ' ' . round(kc_co2_factor($k), 4) . 'kg-CO2/L', array_keys(kc_fuels())))) . '。荷待ち時間は荷主等の都合で待った時間だけを数えています' . (($acc['total']['wait_excluded'] ?? 0) ? '（荷主都合でないとして数えなかった待ち ' . kc_hm($acc['total']['wait_excluded']) . '）' : '') . '。</p>';
    if ($bad = array_filter($r['bad'], fn($b) => $b['shipper'] === $a['shipper'])) { echo '<div class="note"><b>算定できない運行があります。</b>CO2 の合計には入っていません。<br>'; foreach (array_slice($bad, 0, 20) as $b) echo h($b['t']['run_on']) . ' <a href="' . h(kc_u('trip_edit', array('id' => $b['t']['id']))) . '">' . h(kc_name('vehicles', (int)$b['t']['vehicle_id'])) . '</a>：' . h($b['why']) . '<br>'; echo '</div>'; }
    $fy = kc_fy(kc_month_end($a['to'])); $vol = kc_fy_volume($a['shipper'], $fy);
    echo '<p class="mut">' . $fy . '年度（4月〜3月）の当社分：重量 ' . kc_fmt($vol['weight_t'], 1) . ' t・' . kc_fmt($vol['tkm'], 0) . ' トンキロ（荷主が他社に頼んだ分は入りません）。</p></div>';
    kc_foot();
}
function kc_page_summary(): void
{
    $a = kc_report_args(); $r = kc_report($a['from'], $a['to'], $a['m']);
    $q = array('from' => $a['from'], 'to' => $a['to'], 'm' => $a['m']);
    kc_head('荷主ごとの集計｜' . KC_NAME); kc_top('summary');
    echo '<div class="card"><div class="bar"><h1 style="margin:0">荷主ごとの集計</h1><span style="flex:1"></span><a class="btn gray sm" target="_blank" href="' . h(kc_u('print', array('f' => 'summary') + $q)) . '">印刷</a><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => 'summary') + $q)) . '">CSV</a></div>' . kc_report_form('summary', $a, false);
    echo '<div class="scroll-x" style="margin-top:8px"><table>' . kc_acc_head('荷主');
    $tot = array('co2' => 0.0, 'tkm' => 0.0);
    foreach ($r['shippers'] as $sid => $nm) { $x = $r['acc'][$sid]['total']; $tot['co2'] += $x['co2_kg']; $tot['tkm'] += $x['tkm']; echo '<tr><td><a href="' . h(kc_u('report', array('shipper' => $sid) + $q)) . '"><b>' . h($nm) . '</b></a></td>' . kc_acc_cells($x) . '</tr>'; }
    echo '</table></div>' . (!$r['shippers'] ? '<p class="mut">この期間の積荷はありません。</p>' : '<p class="mut">合計 CO2 ' . kc_fmt($tot['co2'] / 1000, 3) . ' t・' . kc_fmt($tot['tkm'], 0) . ' トンキロ（荷主の積荷の分。積荷の無い回送などは入りません）。</p>') . '</div>';
    kc_foot();
}

/* ----- 運転日報の CSV ----- */
function kc_csv_rows(string $text): array
{
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'SJIS-win');
    $text = (string)preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $f = fopen('php://memory', 'r+'); fwrite($f, $text); rewind($f); $rows = array();
    while (($r = fgetcsv($f, null, ',', '"', '\\')) !== false) { if ($r === array(null) || implode('', array_map('trim', array_map('strval', $r))) === '') continue; $rows[] = array_map(fn($x) => trim((string)$x), $r); }
    fclose($f); return $rows;
}
function kc_norm_head(string $s): string { return str_replace(array(' ', '　', "\t", '（', '）', '(', ')'), '', mb_convert_kana($s, 'as', 'UTF-8')); }
/** 日報の見出しの名前（左から順に探す）。 */
function kc_import_cols(): array
{
    return array(
        'run_on' => array('日付', '運行日', '年月日', '運行の日'), 'trip_no' => array('運行番号', '運行No', '運行NO', '便'), 'plate' => array('車両', '登録番号', '車両番号', '車番'), 'driver' => array('運転者', 'ドライバー', '乗務員'),
        'from_place' => array('出発地', '発地'), 'to_place' => array('到着地', '着地', '行き先'), 'distance_km' => array('走行距離km', '走行距離'), 'fuel_l' => array('燃料使用量L', '燃料使用量', '給油量L', '給油量', '燃料'),
        'shipper' => array('荷主'), 'item' => array('品名'), 'weight_kg' => array('重量kg', '重量', '積載量kg', '積載量'), 'dist_km' => array('輸送距離km', '輸送距離'),
        'arrive' => array('到着時刻', '到着'), 'appt' => array('予約時刻', '指定時刻', '予約'), 'uketsuke' => array('受付時刻', '受付'), 'start' => array('荷役開始', '荷役開始時刻'), 'end' => array('荷役終了', '荷役終了時刻'), 'not_ninushi' => array('荷主都合でない', '数えない'),
    );
}
/**
 * 運転日報の CSV を運行として取り込む。1行＝積荷1件。日付・車両・運行番号が同じ行は1つの運行にまとめる（運行番号が無ければ1行1運行）。
 * 運行番号のある運行がもう台帳にあれば（同じ日・車両・番号）、積荷を入れ直す。台帳に無い車両・運転者・荷主は足す（車両の最大積載量はあとで入れる）。
 */
function kc_import_csv(string $text, bool $dry = false): array
{
    $rows = kc_csv_rows($text); if (count($rows) < 2) return array('error' => 'CSV に見出しとデータの行がありません。');
    $head = array_map('kc_norm_head', array_shift($rows)); $ix = array();
    foreach (kc_import_cols() as $k => $names) foreach ($names as $n) { $p = array_search(kc_norm_head($n), $head, true); if ($p !== false) { $ix[$k] = $p; break; } }
    foreach (array('run_on' => '日付', 'plate' => '車両') as $k => $l) if (!isset($ix[$k])) return array('error' => '「' . $l . '」の列が見つかりません。見本の CSV の見出しに合わせてください。');
    $get = fn(array $r, string $k) => isset($ix[$k]) ? trim((string)($r[$ix[$k]] ?? '')) : '';
    $res = array('trips_added' => 0, 'trips_updated' => 0, 'loads' => 0, 'skipped' => 0, 'added' => array(), 'notes' => array());
    $groups = array();
    foreach ($rows as $n => $r) {
        $d = kc_date($get($r, 'run_on')); $pl = $get($r, 'plate');
        if ($d === '' || $pl === '') { $res['notes'][] = ($n + 2) . '行目：日付か車両が読めないので飛ばしました'; $res['skipped']++; continue; }
        $no = $get($r, 'trip_no'); $key = $no !== '' ? $d . '|' . $pl . '|' . $no : 'row' . $n;
        $groups[$key][] = array('n' => $n + 2, 'r' => $r, 'd' => $d, 'pl' => $pl, 'no' => $no);
    }
    $db = kc_db(); if (!$dry) $db->beginTransaction();
    $master = function (string $table, string $name, array $more) use ($dry, &$res): ?int {
        if ($name === '') return null; $col = $table === 'vehicles' ? 'plate' : 'name';
        $x = kc_one('SELECT id FROM ' . $table . ' WHERE ' . $col . ' = ?', array($name)); if ($x) return (int)$x['id'];
        $res['added'][] = array('vehicles' => '車両', 'drivers' => '運転者', 'shippers' => '荷主')[$table] . '「' . $name . '」';
        return $dry ? null : kc_insert($table, array($col => $name) + $more);
    };
    foreach ($groups as $g) {
        $f = $g[0]; $r0 = $f['r'];
        $vid = $master('vehicles', $f['pl'], array('name' => '', 'use' => 'jigyo', 'fuel' => 'keiyu', 'maxload' => '', 'nenpi_actual' => '', 'grade' => 'other', 'active' => 1, 'note' => '運転日報の CSV から足した（最大積載量を入れてください）'));
        $trip = array('run_on' => $f['d'], 'vehicle_id' => $vid, 'driver_id' => $master('drivers', $get($r0, 'driver'), array('office' => '', 'active' => 1, 'note' => '運転日報の CSV から足した')),
            'from_place' => mb_substr($get($r0, 'from_place'), 0, 100), 'to_place' => mb_substr($get($r0, 'to_place'), 0, 100), 'trip_no' => mb_substr($f['no'], 0, 40), 'distance_km' => '', 'fuel_l' => '', 'rate_unknown' => 0, 'note' => '');
        foreach (array('distance_km', 'fuel_l') as $k) { $v = kc_num($get($r0, $k)); if ($v !== null) $trip[$k] = (string)$v; elseif ($get($r0, $k) !== '') $res['notes'][] = $f['n'] . '行目：' . $k . ' を数として読めませんでした'; }
        $loads = array();
        foreach ($g as $x) {
            $r = $x['r']; $sh = $get($r, 'shipper'); if ($sh === '' && $get($r, 'weight_kg') === '') continue;
            $l = array('shipper_id' => $master('shippers', $sh, array('contact' => '', 'address' => '', 'tel' => '', 'email' => '', 'report_note' => '', 'note' => '運転日報の CSV から足した')), 'item' => mb_substr($get($r, 'item'), 0, 100), 'not_ninushi' => in_array($get($r, 'not_ninushi'), array('1', '○', '〇', 'はい', 'yes', 'y'), true) ? 1 : 0, '_id' => 0);
            foreach (array('weight_kg', 'dist_km') as $k) { $v = kc_num($get($r, $k)); $l[$k] = $v === null ? '' : (string)$v; }
            foreach (array('arrive', 'appt', 'uketsuke', 'start', 'end') as $k) { $tm = kc_time($get($r, $k)); if ($get($r, $k) !== '' && $tm === '') $res['notes'][] = $x['n'] . '行目：' . $k . ' の時刻を読めませんでした'; $l[$k] = $tm; }
            $loads[] = $l; $res['loads']++;
        }
        $old = ($f['no'] !== '' && $vid) ? kc_one('SELECT id FROM trips WHERE run_on = ? AND vehicle_id = ? AND trip_no = ?', array($f['d'], $vid, $f['no'])) : null;
        if ($dry) { $res[$old ? 'trips_updated' : 'trips_added']++; continue; }
        if ($old) { kc_update('trips', (int)$old['id'], $trip); kc_save_loads((int)$old['id'], $loads); $res['trips_updated']++; }
        else { $tid = kc_insert('trips', $trip + array('source' => '運転日報の CSV')); kc_save_loads($tid, $loads); $res['trips_added']++; }
    }
    if (!$dry) $db->commit();
    $res['added'] = array_values(array_unique($res['added']));
    return $res;
}
function kc_page_import(): void
{
    $msg = ''; $err = ''; $res = null;
    if (kc_post()) {
        $text = (string)($_POST['csv_text'] ?? ''); $f = $_FILES['csv'] ?? null;
        if ($f && $f['error'] === UPLOAD_ERR_OK) $text = (string)file_get_contents($f['tmp_name']);
        if (!kc_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (trim($text) === '') $err = 'CSV を選ぶか、貼ってください。';
        else { $res = kc_import_csv($text); if (isset($res['error'])) $err = $res['error']; else $msg = '運行を ' . $res['trips_added'] . '件足し、' . $res['trips_updated'] . '件を入れ直しました（積荷 ' . $res['loads'] . '件・飛ばした行 ' . $res['skipped'] . '件）。'; }
    }
    kc_head('運転日報の CSV｜' . KC_NAME); kc_top('import');
    echo '<div class="card"><h1>運転日報の CSV を取り込む</h1>' . kc_msgs($msg, $err);
    if ($res && !isset($res['error'])) { if ($res['added']) echo '<div class="info">台帳に足しました：' . h(implode('・', $res['added'])) . '。車両は最大積載量と燃費の基準の区分を入れてください。</div>'; if ($res['notes']) echo '<div class="note">' . implode('<br>', array_map('h', array_slice($res['notes'], 0, 30))) . '</div>'; }
    echo '<p>デジタコや日報の Excel から書き出した CSV を取り込みます（Shift_JIS でも UTF-8 でも読めます）。1行に積荷1件、1行目は見出しです。</p>'
       . '<p class="mut">見出しの名前で列を合わせます：日付・運行番号・車両（登録番号）・運転者・出発地・到着地・走行距離（km）・燃料使用量（L）・荷主・品名・重量（kg）・輸送距離（km）・到着時刻・予約時刻・受付時刻・荷役開始・荷役終了・荷主都合でない（1 なら荷待ちに数えない）。日付と車両は必ず要ります。同じ日・車両・運行番号の行は1つの運行（積合せ）にまとめ、走行距離と燃料はその最初の行から読みます。運行番号のある運行をもう一度取り込むと、積荷を入れ直します。</p>'
       . '<p><a class="btn gray sm" href="' . h(kc_u('csv', array('t' => 'sample'))) . '">見本の CSV</a></p>'
       . '<form method="post" enctype="multipart/form-data">' . kc_csrf() . '<div class="grid2"><div><label class="f">CSV ファイル</label><input type="file" name="csv" accept=".csv,text/csv"></div><div><label class="f">または貼る</label><textarea name="csv_text" placeholder="日付,運行番号,車両,運転者,…"></textarea></div></div><p style="margin-top:10px"><button class="btn">取り込む</button></p></form></div>';
    kc_foot();
}

/* ----- AI の下書き ----- */
function kc_page_drafts(): void
{
    $msg = '';
    if (kc_post() && kc_csrf_ok() && ($did = (int)($_POST['del'] ?? 0))) { kc_exec('DELETE FROM drafts WHERE id = ?', array($did)); $msg = '下書きを消しました。'; }
    $ds = kc_all('SELECT * FROM drafts ORDER BY id DESC');
    kc_head('AI の下書き｜' . KC_NAME); kc_top('');
    echo '<div class="card"><h1>AI の下書き</h1>' . kc_msgs($msg, '') . '<p class="mut">Claude などの AI が MCP の窓口から出した運行の下書きです。AI は台帳を書き換えられません。中身を確かめて「運行にする」を押し、運行の画面で保存したときに台帳に入ります。</p>';
    echo '<div class="scroll-x"><table><tr><th>出した日時</th><th>運行</th><th>積荷</th><th>AI のメモ</th><th></th></tr>';
    foreach ($ds as $d) {
        $j = json_decode((string)$d['data'], true) ?: array(); $ld = array();
        foreach ((array)($j['loads'] ?? array()) as $l) if (is_array($l)) $ld[] = h(kc_name('shippers', (int)($l['shipper_id'] ?? 0)) ?: '（荷主不明）') . ' ' . h((string)($l['item'] ?? '')) . ' ' . h((string)($l['weight_kg'] ?? '')) . 'kg';
        echo '<tr><td class="d">' . h($d['created_at']) . '</td><td>' . h(($j['run_on'] ?? '') . ' ' . kc_name('vehicles', (int)($j['vehicle_id'] ?? 0)) . ' ' . ($j['to_place'] ?? '')) . '<br><span class="mut">' . h(($j['distance_km'] ?? '') !== '' ? $j['distance_km'] . 'km' : '') . ' ' . h(($j['fuel_l'] ?? '') !== '' ? $j['fuel_l'] . 'L' : '') . '</span></td><td>' . implode('<br>', $ld) . '</td><td>' . h($d['note']) . '</td><td class="d"><a class="btn sm" href="' . h(kc_u('trip_edit', array('draft' => $d['id']))) . '">運行にする</a> <form method="post" style="display:inline" onsubmit="return confirm(\'この下書きを消しますか？\')">' . kc_csrf() . '<button class="btn gray sm" name="del" value="' . (int)$d['id'] . '">消す</button></form></td></tr>';
    }
    echo '</table></div>' . (!$ds ? '<p class="mut">下書きはありません。</p>' : '') . '</div>';
    kc_foot();
}

/* ----- CSV ----- */
function kc_csv_out(string $name)
{
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '_' . date('Ymd') . '.csv'));
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); return $o;
}
function kc_put($o, array $row): void { fputcsv($o, array_map('strval', $row), ',', '"', '\\'); }
function kc_r(float $n, int $d): string { return number_format($n, $d, '.', ''); }
function kc_page_csv(): void
{
    $t = (string)($_GET['t'] ?? '');
    $map = array('vehicles' => '車両', 'drivers' => '運転者', 'shippers' => '荷主', 'trips' => '運行', 'report' => '荷主への報告_月ごと', 'report_trips' => '荷主への報告_運行の明細', 'summary' => '荷主ごとの集計', 'sample' => '運転日報の見本');
    if (!isset($map[$t])) { kc_404(); return; }
    $name = $map[$t];
    if (in_array($t, array('report', 'report_trips'), true) && ($s = kc_get('shippers', (int)($_GET['shipper'] ?? 0)))) $name .= '_' . $s['name'];
    $o = kc_csv_out($name);
    if ($t === 'sample') {
        kc_put($o, array('日付', '運行番号', '車両', '運転者', '出発地', '到着地', '走行距離（km）', '燃料使用量（L）', '荷主', '品名', '重量（kg）', '輸送距離（km）', '到着時刻', '予約時刻', '受付時刻', '荷役開始', '荷役終了', '荷主都合でない'));
        kc_put($o, array(kc_today(), '1', '見本 100 か 12-34', '見本 太郎', '本社営業所', '見本市 卸売団地', '186', '42.5', '見本食品株式会社', '冷凍食品', '2800', '82', '8:10', '8:30', '', '9:05', '9:40', ''));
        kc_put($o, array(kc_today(), '1', '見本 100 か 12-34', '見本 太郎', '本社営業所', '見本市 卸売団地', '', '', '見本製紙株式会社', '段ボール', '900', '95', '10:20', '', '10:22', '10:50', '11:10', ''));
    } elseif ($t === 'vehicles') {
        kc_put($o, array('登録番号', '車名', '事業用・自家用', '燃料', '最大積載量（kg）', '燃費の基準の区分', '実測の燃費（km/L）', '燃費法の燃費（km/L）', '使っている', '問題', 'メモ'));
        foreach (kc_all('SELECT * FROM vehicles ORDER BY plate') as $v) { $ok = isset(kc_fuels()[$v['fuel']]) && kc_num((string)$v['maxload']); kc_put($o, array($v['plate'], $v['name'], kc_uses()[$v['use']] ?? '', kc_fuels()[$v['fuel']]['name'] ?? '', $v['maxload'], $ok ? (kc_grades($v['fuel'])[$v['grade'] ?: 'other'] ?? '') : '', $v['nenpi_actual'], $ok ? (string)(kc_nenpi($v)[0] ?? '') : '', (int)$v['active'] ? '1' : '0', kc_vehicle_problem($v), $v['note'])); }
    } elseif ($t === 'drivers') {
        kc_put($o, array('運転者', '営業所', '在籍', 'メモ'));
        foreach (kc_all('SELECT * FROM drivers ORDER BY name') as $d) kc_put($o, array($d['name'], $d['office'], (int)$d['active'] ? '1' : '0', $d['note']));
    } elseif ($t === 'shippers') {
        $fy = kc_fy(kc_today());
        kc_put($o, array('荷主', '担当者', '住所', '電話番号', 'メール', $fy . '年度の重量（t・当社分）', $fy . '年度のトンキロ（当社分）', 'メモ'));
        foreach (kc_all('SELECT * FROM shippers ORDER BY name') as $s) { $v = kc_fy_volume((int)$s['id'], $fy); kc_put($o, array($s['name'], $s['contact'], $s['address'], $s['tel'], $s['email'], kc_r($v['weight_t'], 3), kc_r($v['tkm'], 1), $s['note'])); }
    } elseif ($t === 'trips' || $t === 'report_trips') {
        if ($t === 'trips') { [$xs] = kc_trip_filter(); $only = 0; } else { $a = kc_report_args(); $xs = kc_calc_range($a['from'] . '-01', kc_month_end($a['to']), $a['m'], $a['shipper']); $only = $a['shipper']; }
        kc_put($o, array('日付', '運行番号', '車両', '運転者', '出発地', '到着地', '走行距離（km）', '燃料使用量（L・記録）', '積載率（%）', '算定方法', '算定できない理由', '荷主', '品名', '重量（kg）', '輸送距離（km）', 'トンキロ', '燃料（L・算定）', 'エネルギー（GJ）', 'CO2（kg）', '到着', '予約・指定', '受付', '荷役開始', '荷役終了', '荷待ち（分）', '荷役等（分）', '数えなかった待ち（分）', '使った値'));
        $empty = array('id' => 0, 'shipper_id' => 0, 'item' => '', 'weight_kg' => '', 'dist_km' => '', 'arrive' => '', 'appt' => '', 'uketsuke' => '', 'start' => '', 'end' => '');
        foreach ($xs as $x) { $tr = $x['t']; $c = $x['c'];
            foreach ($x['loads'] ?: array($empty) as $l) {
                if ($only && (int)$l['shipper_id'] !== $only) continue;
                $r = $c['loads'][(int)$l['id']] ?? null; $okm = $c['method'] !== '';
                $shared = $only && kc_trip_shared($x['loads'], $only);
                kc_put($o, array($tr['run_on'], $tr['trip_no'], kc_name('vehicles', (int)$tr['vehicle_id']), $only ? '' : kc_name('drivers', (int)$tr['driver_id']), $shared ? '' : $tr['from_place'], $shared ? '（積合せ）' : $tr['to_place'], $tr['distance_km'], $tr['fuel_l'], $c['load_rate'] !== null ? kc_r($c['load_rate'], 1) : '', kc_method_short($c['method']), $c['why'], kc_name('shippers', (int)$l['shipper_id']), $l['item'], $l['weight_kg'], $r ? kc_r($r['dist_km'], 1) : '', $r ? kc_r($r['tkm'], 3) : '', $r && $okm ? kc_r($r['fuel_l'], 3) : '', $r && $okm ? kc_r($r['gj'], 4) : '', $r && $okm ? kc_r($r['co2_kg'], 3) : '', $l['arrive'], $l['appt'], $l['uketsuke'], $l['start'], $l['end'], $r && $r['wait'] !== null ? (string)$r['wait'] : '', $r && $r['handling'] !== null ? (string)$r['handling'] : '', $r && $r['wait_excluded'] ? (string)$r['wait_excluded'] : '', $okm ? $c['note'] : ''));
            } }
    } else {
        $a = kc_report_args(); $r = kc_report($a['from'], $a['to'], $a['m'], $t === 'report' ? $a['shipper'] : 0);
        kc_put($o, array('荷主', '月', '運行', '積荷', '重量（t）', 'トンキロ', '燃料（L）', 'エネルギー（GJ）', 'CO2（kg）', 'CO2（t）', '平均積載率（%）', '荷待ち（分）', '荷役等（分）', '数えなかった待ち（分）', '算定できない積荷', '算定方法'));
        foreach ($r['shippers'] as $sid => $nm) foreach (array_merge($t === 'report' ? $r['months'] : array(), array('total')) as $m) {
            $x = $r['acc'][$sid][$m] ?? null; if (!$x) { kc_put($o, array($nm, kc_ym_label($m), 0, 0, 0, 0, 0, 0, 0, 0, '', 0, 0, 0, 0, kc_method_short($r['method']))); continue; }
            kc_put($o, array($nm, $m === 'total' ? '合計（' . kc_ym_label($r['from']) . '〜' . kc_ym_label($r['to']) . '）' : kc_ym_label($m), $x['trips'], $x['loads'], kc_r($x['weight_kg'] / 1000, 3), kc_r($x['tkm'], 1), kc_r($x['fuel_l'], 2), kc_r($x['gj'], 3), kc_r($x['co2_kg'], 2), kc_r($x['co2_kg'] / 1000, 4), $x['rate'] !== null ? kc_r($x['rate'], 1) : '', $x['wait'], $x['handling'], $x['wait_excluded'], $x['ng'], kc_method_short($r['method'])));
        }
    }
    fclose($o);
}

/* ================= AI（MCP）の窓口：読むだけ＋運行の下書き ================= */
function kc_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KC_API_TOKEN;
    if ($tok === '' || KC_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KC_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kc_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), fn($t) => $t > $now - 600));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KCO2REPORT_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) { $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX); usleep(300000); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $res = kc_mcp_cmd((string)($in['cmd'] ?? ''), is_array($in['args'] ?? null) ? $in['args'] : array());
    if (isset($res['_error'])) { $out($res['_code'], array('ok' => false, 'error' => $res['_error'])); return; }
    $out(200, array('ok' => true, 'result' => $res));
}
function kc_mcp_acc(?array $x): ?array
{
    if (!$x) return null;
    return array('trips' => $x['trips'], 'loads' => $x['loads'], 'weight_t' => round($x['weight_kg'] / 1000, 3), 'ton_km' => round($x['tkm'], 1), 'fuel_l' => round($x['fuel_l'], 2), 'energy_gj' => round($x['gj'], 3), 'co2_kg' => round($x['co2_kg'], 2),
        'avg_load_rate_pct' => $x['rate'] !== null ? round($x['rate'], 1) : null, 'waiting_min' => $x['wait'], 'handling_min' => $x['handling'], 'waiting_not_counted_min' => $x['wait_excluded'], 'loads_not_calculable' => $x['ng']);
}
/** MCP の命令（試験から直接呼べるように分けてある）。読むだけ。draft_trip だけは下書きの表に1件足す（台帳の運行は変えない）。 */
function kc_mcp_cmd(string $cmd, array $a): array
{
    $note = 'CO2・エネルギー・荷待ち時間・荷役等時間は、入れた記録と告示（平成18年経済産業省告示第66号）・算定省令・国交省令 第5条第6条で確かめた式と係数から出した目安。荷主の届出・報告の中身を決めるのは荷主。重量とトンキロは当社が運んだ分だけ。';
    $ymdef = kc_add_months(substr(kc_today(), 0, 7), -1);
    $m = (string)($a['method'] ?? ''); if (!isset(kc_methods()[$m])) $m = kc_default_method();
    if ($cmd === 'summary') {
        $ym = substr(kc_today(), 0, 7); $r = kc_report($ymdef, $ym); $w = kc_warnings();
        $by = array(); foreach ($r['shippers'] as $sid => $nm) $by[] = array('shipper_id' => $sid, 'shipper' => $nm, 'last_month_co2_kg' => round($r['acc'][$sid][$ymdef]['co2_kg'] ?? 0, 2), 'this_month_co2_kg' => round($r['acc'][$sid][$ym]['co2_kg'] ?? 0, 2));
        return array('today' => kc_today(), 'org' => KC_ORG_NAME, 'method' => kc_method_short(kc_default_method()), 'vehicles' => (int)kc_one('SELECT COUNT(*) n FROM vehicles WHERE active = 1')['n'], 'shippers' => (int)kc_one('SELECT COUNT(*) n FROM shippers')['n'],
            'trips_this_month' => (int)kc_one('SELECT COUNT(*) n FROM trips WHERE run_on >= ?', array($ym . '-01'))['n'], 'by_shipper' => $by,
            'vehicles_with_problem' => array_map(fn($x) => array('plate' => $x['v']['plate'], 'why' => $x['why']), $w['vehicle']), 'trips_not_calculable_3months' => count($w['trip']), 'trips_load_rate_over_100' => count($w['over']), 'drafts_waiting' => (int)kc_one('SELECT COUNT(*) n FROM drafts')['n'], 'note' => $note);
    }
    if ($cmd === 'shippers') { $fy = kc_fy(kc_today()); return array('fiscal_year' => $fy, 'shippers' => array_map(function ($s) use ($fy) { $v = kc_fy_volume((int)$s['id'], $fy); return array('id' => (int)$s['id'], 'name' => $s['name'], 'contact' => $s['contact'], 'fy_weight_t_ours' => round($v['weight_t'], 3), 'fy_ton_km_ours' => round($v['tkm'], 1)); }, kc_all('SELECT * FROM shippers ORDER BY name')), 'note' => $note); }
    if ($cmd === 'vehicles') return array('vehicles' => array_map(fn($v) => array('id' => (int)$v['id'], 'plate' => $v['plate'], 'name' => $v['name'], 'use' => kc_uses()[$v['use']] ?? null, 'fuel' => kc_fuels()[$v['fuel']]['name'] ?? null, 'max_load_kg' => kc_num((string)$v['maxload']), 'grade' => isset(kc_fuels()[$v['fuel']]) ? (kc_grades($v['fuel'])[$v['grade'] ?: 'other'] ?? null) : null, 'active' => (bool)(int)$v['active'], 'problem' => kc_vehicle_problem($v) ?: null), kc_all('SELECT * FROM vehicles ORDER BY plate')),
        'drivers' => array_map(fn($d) => array('id' => (int)$d['id'], 'name' => $d['name'], 'active' => (bool)(int)$d['active']), kc_all('SELECT * FROM drivers ORDER BY name')), 'note' => $note);
    if ($cmd === 'report') {
        $from = kc_ym((string)($a['from'] ?? ''), $ymdef); $to = kc_ym((string)($a['to'] ?? ''), $from); if ($to < $from) $to = $from;
        $sid = (int)($a['shipper_id'] ?? 0); $r = kc_report($from, $to, $m, $sid);
        $cf = array(); foreach (array_keys(kc_fuels()) as $k) $cf[$k] = round(kc_co2_factor($k), 4);
        $ss = array(); foreach ($r['shippers'] as $s => $nm) { $months = array(); foreach ($r['months'] as $mm) $months[] = array('month' => $mm) + (kc_mcp_acc($r['acc'][$s][$mm] ?? null) ?? array()); $ss[] = array('shipper_id' => $s, 'shipper' => $nm, 'months' => $months, 'total' => kc_mcp_acc($r['acc'][$s]['total']), 'methods_used' => $r['methods'][$s] ?? array()); }
        return array('from' => $from, 'to' => $to, 'method' => kc_methods()[$m], 'co2_factor_kg_per_l' => $cf, 'shippers' => $ss,
            'not_calculable' => array_map(fn($b) => array('trip_id' => (int)$b['t']['id'], 'run_on' => $b['t']['run_on'], 'shipper' => kc_name('shippers', $b['shipper']), 'why' => $b['why']), $r['bad']), 'note' => $note);
    }
    if ($cmd === 'trips') {
        $ym = kc_ym((string)($a['month'] ?? ''), substr(kc_today(), 0, 7));
        $out = array();
        foreach (kc_calc_range($ym . '-01', kc_month_end($ym), $m, (int)($a['shipper_id'] ?? 0)) as $x) {
            $c = $x['c']; $ls = array();
            foreach ($x['loads'] as $l) { $r = $c['loads'][(int)$l['id']]; $ls[] = array('shipper' => kc_name('shippers', (int)$l['shipper_id']), 'item' => $l['item'], 'weight_kg' => kc_num((string)$l['weight_kg']), 'ton_km' => round($r['tkm'], 3), 'co2_kg' => $c['method'] ? round($r['co2_kg'], 3) : null, 'waiting_min' => $r['wait'], 'handling_min' => $r['handling']); }
            $out[] = array('id' => (int)$x['t']['id'], 'run_on' => $x['t']['run_on'], 'trip_no' => $x['t']['trip_no'] ?: null, 'vehicle' => kc_name('vehicles', (int)$x['t']['vehicle_id']), 'driver' => kc_name('drivers', (int)$x['t']['driver_id']) ?: null, 'from' => $x['t']['from_place'], 'to' => $x['t']['to_place'],
                'distance_km' => kc_num((string)$x['t']['distance_km']), 'fuel_l_recorded' => kc_num((string)$x['t']['fuel_l']), 'load_rate_pct' => $c['load_rate'] !== null ? round($c['load_rate'], 1) : null, 'method_used' => kc_method_short($c['method']), 'why_not' => $c['why'] ?: null, 'co2_kg' => $c['method'] ? round($c['co2_kg'], 2) : null, 'loads' => $ls);
        }
        return array('month' => $ym, 'method' => kc_methods()[$m], 'trips' => $out, 'note' => $note);
    }
    if ($cmd === 'rules') {
        $co2 = array(); foreach (kc_fuels() as $k => $f) $co2[] = array('fuel' => $f['name'], 'heat_gj_per_kl' => $f['heat'], 'carbon_t_per_gj' => $f['ef'], 'co2_kg_per_l' => round(kc_co2_default($k), 4), 'used_kg_per_l' => round(kc_co2_factor($k), 4), 'basis' => '算定省令 別表第一・第2条第4項');
        return array('methods' => array('燃料法' => '告示 1(1)', '燃費法' => '告示 1(2)・3・別表第2', '改良トンキロ法' => '告示 1(3)・4(1)①〜⑦・積載率が分からないときは別表第3'), 'co2' => $co2,
            'waiting' => '物流効率化法 第30条第2号・国交省令 第5条（荷主等の都合で待機した時間に限る）', 'handling' => '物流効率化法 第30条第3号・国交省令 第6条',
            'thresholds' => array('butsuryu_tokutei_ninushi_t' => KC_BUTSURYU_TON, 'shoene_tokutei_ninushi_ton_km' => KC_SHOENE_TONKIRO, 'butsuryu_effort_from' => KC_BUTSURYU_EFFORT_ON, 'butsuryu_tokutei_from' => KC_BUTSURYU_TOKUTEI_ON),
            'laws' => array_values(array_map(fn($l) => $l['name'] . '（' . $l['ver'] . '）', kc_laws())), 'note' => $note);
    }
    if ($cmd === 'draft_trip') {
        $d = kc_date((string)($a['run_on'] ?? '')); if ($d === '') return array('_error' => 'run_on（運行の日）を 2026-04-01 のように入れてください', '_code' => 400);
        $vid = (int)($a['vehicle_id'] ?? 0); if (!kc_get('vehicles', $vid)) return array('_error' => 'vehicle_id が台帳の車両にありません（vehicles で確かめてください）', '_code' => 400);
        $data = array('run_on' => $d, 'vehicle_id' => $vid, 'driver_id' => kc_get('drivers', (int)($a['driver_id'] ?? 0)) ? (int)$a['driver_id'] : null);
        foreach (array('from_place', 'to_place', 'trip_no', 'note') as $k) $data[$k] = mb_substr((string)($a[$k] ?? ''), 0, 200);
        foreach (array('distance_km', 'fuel_l') as $k) { $n = kc_num((string)($a[$k] ?? '')); $data[$k] = $n === null ? '' : (string)$n; }
        $data['loads'] = array();
        foreach (array_slice((array)($a['loads'] ?? array()), 0, 20) as $l) {
            if (!is_array($l)) continue; $sid = (int)($l['shipper_id'] ?? 0);
            if (!kc_get('shippers', $sid)) return array('_error' => 'loads の shipper_id ' . $sid . ' が台帳の荷主にありません', '_code' => 400);
            $row = array('shipper_id' => $sid, 'item' => mb_substr((string)($l['item'] ?? ''), 0, 100), 'not_ninushi' => !empty($l['not_waiting_by_shipper']) ? 1 : 0);
            foreach (array('weight_kg', 'dist_km') as $k) { $n = kc_num((string)($l[$k] ?? '')); $row[$k] = $n === null ? '' : (string)$n; }
            foreach (array('arrive', 'appt', 'uketsuke', 'start', 'end') as $k) $row[$k] = kc_time((string)($l[$k] ?? ''));
            $data['loads'][] = $row;
        }
        $id = kc_insert('drafts', array('data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'note' => mb_substr((string)($a['memo'] ?? ''), 0, 500)));
        return array('draft_id' => $id, 'saved_as' => '下書き（台帳の運行はまだ変わっていません。人が画面の「AI の下書き」で確かめて保存すると運行になります）', 'review_path' => '?p=drafts');
    }
    return array('_error' => '知らない cmd です: ' . $cmd, '_code' => 400);
}

/* ================= デモの見本 ================= */
function kc_demo_seed(PDO $db): void
{
    $f = KC_HOME . '/demo_seed/seed.php';
    if (is_file($f)) { require_once $f; kc_demo_seed_run($db); }
}
