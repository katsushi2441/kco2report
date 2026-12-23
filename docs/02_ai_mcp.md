# AI（MCP）の窓口

Claude Code・Claude Desktop・Codex などの AI から、台帳を読み、運行の下書きを出せます。台帳を書き換えることはできません。

## できること

| 窓口の名前 | 中身 |
|---|---|
| `kc_summary` | 車両・荷主の数、今月の運行、荷主ごとの先月と今月の CO2、表と式が使えない車両、算定できない運行、確かめ待ちの下書き |
| `kc_shippers` | 荷主と、今年度に当社が運んだ重量・トンキロ |
| `kc_vehicles` | 車両（燃料・最大積載量・区分・問題）と運転者 |
| `kc_report` | 荷主ごと・月ごとの集計（期間・荷主・算定方法を選べる） |
| `kc_trips` | 1か月の運行の明細 |
| `kc_rules` | 算定方法の根拠・係数・荷待ちの数え方・閾値・法令の版 |
| `kc_draft_trip` | 運行の下書きを出す（日報の写真やメモから）。画面の「AI の下書き」に入り、人が確かめて保存すると運行になる |

## 準備

1. サーバーの `kco2report_config.php` に合言葉を入れます（空なら窓口は閉じています）

   ```php
   define('KC_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
   ```

2. AI を使う PC に `kco2report_mcp.php` を置き、登録します（Claude Code の例。その PC にも PHP と curl の拡張が要ります）

   ```sh
   claude mcp add kco2report \
     -e KCO2REPORT_URL=https://example.co.jp/unkou/kco2report.php \
     -e KCO2REPORT_TOKEN=（サーバーに入れた合言葉） \
     -- php /path/to/kco2report_mcp.php
   ```

- 合言葉はヘッダー `X-KCO2REPORT-Token` で送ります。https でない URL は断ります（手元の 127.0.0.1 を除く）
- 合言葉の間違いが10分に10回続くと、その送り元をしばらく止めます
- デモでは窓口は閉じています

## 頼み方の例

- 「先月の荷主ごとの CO2 を表にして。算定できない運行があれば理由も」
- 「くらげ食品の 11 月の報告を、燃料法と燃費法で比べて」
- 「この日報の写真から、12/20 の運行の下書きを出して」（数字は写真にあるものだけ。下書きは画面で確かめてから保存）
