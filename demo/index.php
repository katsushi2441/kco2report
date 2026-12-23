<?php
// デモのトップ：Kurage 輸送CO2レポート の説明。台帳の画面は kco2report.php
$base = is_file(__DIR__ . '/kco2report_seido.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME']);   // 手元の試験ではリンクで置くので、開いた場所の表を読む
require $base . '/kco2report_seido.php';
$url = 'https://proto.exbridge.jp/kco2report/';
$kapp = '40f14d8f914f4c29';
$title = '輸送CO2排出量の算定と荷主への報告書のシステム｜燃料法・燃費法・改良トンキロ法と荷待ち時間（Kurage 輸送CO2レポート）';
$desc = '運送会社が荷主に渡す輸送CO2排出量と運行の報告書を作る台帳システムのデモです。車両・運転者・荷主・運行を記録し、荷主ごと・月ごとのCO2排出量を燃料法・燃費法・改良トンキロ法（経済産業省告示第66号）で算定。荷待ち時間・荷役等時間・積載率もまとめ、印刷とCSVで渡せます。運転日報のCSV取り込みつき。';
$share = '【Kurage 輸送CO2レポート】荷主から「輸送のCO2を出して」と言われた運送会社のための台帳。燃料法・燃費法・改良トンキロ法の式と表は告示の本文で確かめた値だけ。荷待ち時間も一緒に報告書に。';
$co2k = round(kc_co2_default('keiyu'), 3);
$faq = array(
    array('荷主から輸送の CO2 排出量を求められるのはなぜですか？', '省エネ法では、貨物輸送事業者に輸送させる年度の輸送量が3,000万トンキロ以上の荷主が特定荷主に指定され、毎年度、輸送に係るエネルギーの使用量と、それに伴う二酸化炭素の排出量などを報告します（省エネ法 第113条・第115条、施行令 第12条）。荷主はその算定のために、運送会社に燃料の量や距離、積載率などを尋ねることがあります。台帳は荷主ごと・月ごとにその数字をまとめて、報告書として渡せるようにします。'),
    array('燃料法・燃費法・改良トンキロ法はどう違いますか？', '「貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法」（平成18年経済産業省告示第66号）が定める3つの方法です。燃料法は使った燃料の量、燃費法は走行距離を燃費で割った量、トンキロ法は貨物の重さ×距離に、積載率と最大積載量から出す燃料使用原単位を掛けた量で算定します。台帳は運行ごとに3つとも計算でき、報告書はどの方法で出すかを選べます。'),
    array('CO2 の係数は何を使っていますか？', '燃料の量から CO2 への換算は、特定排出者の事業活動に伴う温室効果ガスの排出量の算定に関する省令（算定省令）別表第一の単位発熱量と排出係数に44/12を掛けて出しています（第2条第4項）。軽油は38.0GJ/kL × 0.0188tC/GJ × 44/12 で、1Lあたり約<?CO2K?>kg-CO2です（令和8年度以降の算定に適用の版）。荷主から別の係数を指定されたときは設定で変えられます。'),
    array('積合せの便は、荷主ごとにどう分けますか？', '改良トンキロ法では、積荷ごとのトンキロに燃料使用原単位を掛けるので、荷主ごとにそのまま出ます。燃料法と燃費法では、運行の燃料を積荷のトンキロの割合で分けています。この分け方はこの台帳の決め方なので、荷主と取り決めがあれば報告書に添える言葉として書いておけます。'),
    array('荷待ち時間はどう数えますか？', '物流効率化法の荷待ち時間は、運転者が集貨・配達の場所に着いた時刻から荷役等を始めた時刻までのうち、荷主などの都合で待機した時間です。決められた受渡しの時刻より前に着いたときはその時刻から、着いてすぐ受付をしたときは受付の時刻から数えます（国土交通省関係物資の流通の効率化に関する法律施行規則 第5条）。荷役等時間は荷役等を始めた時刻から終えた時刻までです（同 第6条）。台帳は積荷ごとに時刻を入れると、荷主ごと・月ごとに合計します。'),
    array('運転日報やデジタコのデータを取り込めますか？', 'CSV で取り込めます。日付・運行番号・車両・運転者・走行距離・燃料・荷主・品名・重量・輸送距離・到着や荷役の時刻を見出しの名前で読み、同じ日・車両・運行番号の行は積合せの1運行にまとめます。Shift_JIS でも UTF-8 でも読めます。'),
    array('物流効率化法の特定荷主の判断にも使えますか？', '物流効率化法では、年度に運送させた貨物の重量が9万トン以上の第一種荷主が特定荷主の対象になります（物流効率化法 第45条・施行令 第6条。2026年4月1日施行）。台帳の重量とトンキロは当社が運んだ分だけなので、荷主が判断するには他の運送会社の分も足す必要があります。台帳は荷主ごとの年度の当社分を一覧にします。'),
);
foreach ($faq as $i => $q) $faq[$i][1] = str_replace('<?CO2K?>', (string)$co2k, $q[1]);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 輸送CO2レポート', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kco2report-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 輸送CO2レポート', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kco2report-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kco2report-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#1f5f99;--bd:#164a78;--ink:#16202a;--mut:#5a6672;--line:#d9e3ec;--paper:#f4f8fb}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e4eef7;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #c9d4d2}
.pshare .btn.xb{background:#17201f;color:#fff;border-color:#17201f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(23,32,31,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#2c3634}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e4eef7;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#eaf1f7}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#2c3634}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 輸送CO2レポート</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">荷主から「輸送の CO2 を出して」と言われた運送会社の方へ</span>
    <h1>荷主ごとの輸送 CO2 排出量と荷待ち時間を、毎月の報告書に。</h1>
    <p class="lead">車両・運転者・荷主と、毎日の運行（走行距離・燃料・積荷の重さと輸送距離・到着と荷役の時刻）を入れると、荷主ごと・月ごとの CO2 排出量を燃料法・燃費法・改良トンキロ法で算定し、積載率・荷待ち時間・荷役等時間と一緒に報告書にします。印刷と CSV で荷主に渡せます。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kco2report'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kco2report') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kco2report.php">デモを開く</a></div>
    <p class="hint">デモには、架空の運送会社の見本（車両5台・荷主4社・2か月あまりの運行、積合せの便、最大積載量が未記入の車両や積載率が100%を超える入れ間違いの例）が入っています。あなた専用で、2日で消えます。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">運行の記録</span><h3>車両・運転者・荷主・積荷</h3><p>運行ごとに日付・車両・運転者・走行距離・燃料を、積荷ごとに荷主・品名・重量・輸送距離と、到着・予約・受付・荷役の時刻を入れます。積合せの便も1つの運行に。</p></div>
  <div class="card"><span class="tag">CO2 の算定</span><h3>燃料法・燃費法・改良トンキロ法</h3><p>告示第66号の式と別表（事業用・自家用、燃料、最大積載量、燃費の基準の区分ごと）で燃料を出し、算定省令の係数で CO2 に換算します。運行ごとに3つの方法を見比べられます。</p></div>
  <div class="card"><span class="tag">荷主への報告書</span><h3>月ごとの集計と明細</h3><p>荷主ごと・月ごとに、運行・重量・トンキロ・燃料・CO2・平均積載率・荷待ち時間・荷役等時間をまとめ、算定方法と係数を添えた報告書を印刷。CSV でも渡せます。</p></div>
  <div class="card"><span class="tag">荷待ち時間</span><h3>物流効率化法の数え方で</h3><p>決められた時刻より早く着いたときは予約の時刻から、着いてすぐ受付をしたときは受付の時刻から荷役開始までを数えます。荷主都合でない待ちは除けます。</p></div>
  <div class="card"><span class="tag">運転日報の CSV</span><h3>デジタコや日報から取り込み</h3><p>見出しの名前で列を読み、同じ運行番号の行は積合せとしてまとめます。台帳に無い車両・運転者・荷主は足します。</p></div>
  <div class="card"><span class="tag">AI の窓口</span><h3>読むだけと下書き</h3><p>Claude などから集計や明細を読み、日報のメモから運行の下書きを出せます（MCP）。下書きは人が確かめて保存するまで台帳に入りません。</p></div>
</div></section>

<section><h2>改良トンキロ法の式（告示の本文で確かめた値）</h2>
<div class="scroll-x"><table><tr><th>燃料</th><th>燃費の基準の区分</th><th>燃料使用原単位 x（L/トンキロ）</th></tr>
<?php foreach (kc_fuels() as $f => $fv) foreach (kc_grades($f) as $g => $gl): $c = kc_tonkiro_coef($f, $g); ?><tr><td><?= e($fv['name']) ?></td><td><?= e($gl) ?></td><td><?= e($c[3] . ' x = ' . $c[0] . ' ／ (y/100)^' . $c[1] . ' ／ z^' . $c[2]) ?></td></tr>
<?php endforeach; ?></table></div>
<p class="hint">y は積載率（%）、z は最大積載量（kg）。積載率が分からないときは別表第3 の値を使います。式と別表は国土交通省が載せている告示（令和4年経済産業省告示第84号による改正まで）の本文と、試験で1つずつ突き合わせています。数字は目安で、荷主が国に出す値と方法は荷主が決めます。</p>
</section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>車両と荷主を入れる</h3><p>登録番号・燃料・最大積載量・燃費の基準の区分と、荷主（報告書の宛名）を入れます。</p></div>
  <div class="card"><h3>運行を記録する</h3><p>毎日の運行を画面で入れるか、運転日報の CSV を取り込みます。燃料の量が分かれば燃料法、無ければ燃費法で数えます。</p></div>
  <div class="card"><h3>月末に報告書を渡す</h3><p>荷主と期間を選び、月ごとの CO2 と荷待ち時間の報告書を印刷するか CSV で送ります。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>荷主の届出・報告は作りません</h3><p>省エネ法・物流効率化法の届出や定期報告の様式は作りません。報告書は荷主が写して使うための一覧です。重量とトンキロは当社が運んだ分だけです。</p></div>
  <div class="card rule"><h3>トラック（軽油・揮発油）だけ</h3><p>電気・LPG・天然ガスの車両、鉄道・船舶・航空機の算定はしません。デジタコの機械とは直接つながず、CSV で受け渡します。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社で使いたい運送会社の方へ</h2>
<p>PHP が動く社内のサーバーやレンタルサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。お使いの日報やデジタコの CSV に合わせた取り込みや、荷主ごとの報告書の形の調整もご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><?php if ($kapp !== ''): ?><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=<?= e($kapp) ?>#ref=kco2report-demo">導入版を見る</a><?php endif; ?><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kco2report-demo&amp;subject=<?= rawurlencode('「Kurage 輸送CO2レポート」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。デモの会社・車両の登録番号・運転者・荷主・運行は架空の見本です。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
