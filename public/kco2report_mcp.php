<?php
/**
 * Kurage 輸送CO2レポート — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kco2report.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができること：読む（概要・荷主・車両と運転者・荷主ごと月ごとの集計・運行の明細・決まり）と、運行の下書きを出すこと（draft_trip）。
 * 下書きは台帳の運行を変えない。人が画面の「AI の下書き」で確かめて保存したときに運行になる。登録・変更・削除はできない。
 *
 * サーバー側の準備: kco2report_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KC_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kco2report \
 *     -e KCO2REPORT_URL=https://example.co.jp/unkou/kco2report.php \
 *     -e KCO2REPORT_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kco2report_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KCO2REPORT_URL') ?: '';
$TOKEN = getenv('KCO2REPORT_TOKEN') ?: '';
if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KCO2REPORT_URL と KCO2REPORT_TOKEN を環境変数で渡してください。\n例: claude mcp add kco2report -e KCO2REPORT_URL=https://example.co.jp/unkou/kco2report.php -e KCO2REPORT_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KCO2REPORT_URL は https:// で指定してください（合言葉と台帳の情報が平文で流れるため）。\n");
    exit(1);
}

function kc_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KCO2REPORT-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KCO2REPORT_URL が kco2report.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$method = ['type' => 'string', 'enum' => ['auto', 'fuel', 'nenpi', 'tonkiro'], 'description' => '算定方法。auto=燃料の量があれば燃料法・無ければ燃費法・走行距離も無ければ改良トンキロ法。省くと台帳の設定'];
$time = ['type' => 'string', 'description' => '時刻 9:30 の形'];
$TOOLS = [
    ['name' => 'kc_summary', 'description' => '概要：車両・荷主の数、今月の運行の数、荷主ごとの先月と今月の CO2（kg）、表と式が使えない車両、算定できない運行・積載率100%超の数、確かめ待ちの下書き。', 'inputSchema' => $S([])],
    ['name' => 'kc_shippers', 'description' => '荷主の一覧と、今年度（4月〜3月）に当社が運んだ重量（t）とトンキロ。', 'inputSchema' => $S([])],
    ['name' => 'kc_vehicles', 'description' => '車両（登録番号・燃料・最大積載量・燃費の基準の区分・問題）と運転者。draft_trip の vehicle_id・driver_id はここで確かめる。', 'inputSchema' => $S([])],
    ['name' => 'kc_report', 'description' => '荷主ごと・月ごとの集計：運行・重量・トンキロ・燃料・エネルギー（GJ）・CO2（kg）・平均積載率・荷待ち時間・荷役等時間、使った算定方法、算定できない運行と理由。荷主への報告書の中身。', 'inputSchema' => $S(['from' => ['type' => 'string', 'description' => '始めの月 2026-11 の形。省くと先月'], 'to' => ['type' => 'string', 'description' => '終わりの月。省くと from と同じ'], 'shipper_id' => ['type' => 'integer', 'description' => '荷主の id（kc_shippers）。省くと全部の荷主'], 'method' => $method])],
    ['name' => 'kc_trips', 'description' => '1か月の運行の明細：日付・車両・運転者・行き先・走行距離・燃料・積載率・算定方法・CO2・積荷ごとのトンキロと荷待ち・荷役等時間。', 'inputSchema' => $S(['month' => ['type' => 'string', 'description' => '月 2026-12 の形。省くと今月'], 'shipper_id' => ['type' => 'integer', 'description' => 'この荷主の積荷がある運行だけ'], 'method' => $method])],
    ['name' => 'kc_rules', 'description' => '決まり：3つの算定方法の根拠（告示 第66号）、CO2 の係数（算定省令）、荷待ち時間・荷役等時間の数え方（国交省令 第5条・第6条）、特定荷主の閾値、確かめた法令の版。', 'inputSchema' => $S([])],
    ['name' => 'kc_draft_trip', 'description' => '運行の下書きを出す（運転日報の写真やメモから）。台帳の運行は変わらず、人が画面の「AI の下書き」で確かめて保存すると運行になる。数字は資料にあるものだけを入れ、推測で埋めない。', 'inputSchema' => $S([
        'run_on' => ['type' => 'string', 'description' => '運行の日 2026-12-20'], 'vehicle_id' => ['type' => 'integer'], 'driver_id' => ['type' => 'integer'], 'from_place' => ['type' => 'string'], 'to_place' => ['type' => 'string'], 'trip_no' => ['type' => 'string'],
        'distance_km' => ['type' => 'number', 'description' => '走行距離（km）'], 'fuel_l' => ['type' => 'number', 'description' => '燃料使用量（L）。分からなければ省く'], 'memo' => ['type' => 'string', 'description' => '下書きの元（例：12/20 の日報の写真）'],
        'loads' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['shipper_id' => ['type' => 'integer'], 'item' => ['type' => 'string'], 'weight_kg' => ['type' => 'number'], 'dist_km' => ['type' => 'number'], 'arrive' => $time, 'appt' => $time, 'uketsuke' => $time, 'start' => $time, 'end' => $time, 'not_waiting_by_shipper' => ['type' => 'boolean', 'description' => 'true なら荷主都合でない待ち（荷待ちに数えない）']], 'required' => ['shipper_id']]],
    ], ['run_on', 'vehicle_id'])],
];
$MAP = ['kc_summary' => 'summary', 'kc_shippers' => 'shippers', 'kc_vehicles' => 'vehicles', 'kc_report' => 'report', 'kc_trips' => 'trips', 'kc_rules' => 'rules', 'kc_draft_trip' => 'draft_trip'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kco2report', 'version' => '0.1.0'],
                'instructions' => 'Kurage 輸送CO2レポート（運送会社が荷主に渡す輸送 CO2 排出量と運行の報告の台帳）の窓口です。荷主ごと・月ごとの CO2 やトンキロ、荷待ち時間を読む、算定できない運行を洗い出す、日報から運行の下書きを出す、といったことに使えます。数字は告示・省令の式と係数から出した目安です。台帳の書き換えはできず、下書きは人が確かめて保存します。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name])) { reply($id, ['content' => [['type' => 'text', 'text' => 'この機能は使えません: ' . $name]], 'isError' => true]); break; }
            [$ok, $text] = kc_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
