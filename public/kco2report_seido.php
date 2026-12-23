<?php
/**
 * Kurage 輸送CO2レポート — 制度の決まり（確かめた告示・省令の値だけを持つ。tests/verify_sources.py が出どころと突き合わせる）。
 *
 * - 燃料法・燃費法・改良トンキロ法の式と表：
 *   「貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法」（平成18年経済産業省告示第66号・令和4年経済産業省告示第84号まで改正・令和4年4月1日施行）。
 *   告示は e-Gov 法令API に無いので、国土交通省が載せている PDF（data/NOTICE.md）の本文から写した。
 * - 二酸化炭素への換算：特定排出者の事業活動に伴う温室効果ガスの排出量の算定に関する省令（算定省令）別表第一の単位発熱量と排出係数、第2条第4項（排出係数×44/12）。
 * - 荷待ち時間・荷役等時間：国土交通省関係物資の流通の効率化に関する法律施行規則 第5条・第6条。
 * 値を変えるときは、出どころを読み直してから data/NOTICE.md の版も直す。
 * MIT License / (c) 株式会社エクスブリッジ
 */

/* ---------- 出どころ ---------- */
function kc_laws(): array
{
    return array(
        'kokuji'  => array('name' => '貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法（平成18年経済産業省告示第66号）', 'short' => '告示', 'url' => 'https://www.mlit.go.jp/sogoseisaku/environment/content/001611371.pdf', 'ver' => '令和4年3月31日経済産業省告示第84号による改正まで（令和4年4月1日施行・令和4年度以降の算定に適用）'),
        'santei'  => array('name' => '特定排出者の事業活動に伴う温室効果ガスの排出量の算定に関する省令', 'short' => '算定省令', 'id' => '418M60001400003', 'ver' => '418M60001400003_20260401_508M60001400001（令和8年4月1日施行・令和8年度以降の算定に適用）'),
        'shoene'  => array('name' => 'エネルギーの使用の合理化及び非化石エネルギーへの転換等に関する法律', 'short' => '省エネ法', 'id' => '354AC0000000049', 'ver' => '354AC0000000049_20250601_504AC0000000068'),
        'shoenerei' => array('name' => 'エネルギーの使用の合理化及び非化石エネルギーへの転換等に関する法律施行令', 'short' => '省エネ法施行令', 'id' => '354CO0000000267', 'ver' => '354CO0000000267_20260701_508CO0000000205'),
        'butsuryu' => array('name' => '物資の流通の効率化に関する法律', 'short' => '物流効率化法', 'id' => '417AC0000000085', 'ver' => '417AC0000000085_20261101_508AC0000000021'),
        'butsuryurei' => array('name' => '物資の流通の効率化に関する法律施行令', 'short' => '物流効率化法施行令', 'id' => '417CO0000000298', 'ver' => '417CO0000000298_20261101_508CO0000000329'),
        'kokkosho' => array('name' => '国土交通省関係物資の流通の効率化に関する法律施行規則', 'short' => '国交省令', 'id' => '417M60000800100', 'ver' => '417M60000800100_20261101_508M60000800084'),
    );
}
function kc_law_url(string $k): string { $l = kc_laws()[$k]; return $l['url'] ?? ('https://laws.e-gov.go.jp/law/' . $l['id']); }

/* ---------- 燃料 ---------- */
/**
 * heat_kokuji: 告示 別表第1 の発熱量（GJ/kL）。省エネ法のエネルギー使用量（GJ）に使う。
 * heat / ef: 算定省令 別表第一 の単位発熱量（GJ/kL）と排出係数（tC/GJ）。CO2（kg/L）＝ heat × ef × 44/12。
 */
function kc_fuels(): array
{
    return array(
        'keiyu'   => array('name' => '軽油', 'heat_kokuji' => 37.7, 'heat' => 38.0, 'ef' => 0.0188, 'basis' => '算定省令 別表第一 第17号・告示 別表第1'),
        'kihatsu' => array('name' => '揮発油（ガソリン）', 'heat_kokuji' => 34.6, 'heat' => 33.4, 'ef' => 0.0187, 'basis' => '算定省令 別表第一 第13号・告示 別表第1'),
    );
}
/** 算定省令の値から出した CO2 の量（kg-CO2/L）。四捨五入しない。 */
function kc_co2_default(string $fuel): float { $f = kc_fuels()[$fuel]; return $f['heat'] * $f['ef'] * 44 / 12; }

/* ---------- 燃費の基準の区分（告示の言葉。燃費判断基準等＝平成27年経済産業省・国土交通省告示第1号） ---------- */
function kc_grades(string $fuel): array
{
    if ($fuel === 'kihatsu') return array(
        'k5'    => '燃費判断基準等 1 1-1(5) の基準を上回っている',
        'k234'  => '(5) を下回り、燃費判断基準等 1 1-1(2) の基準を上回っている',
        'other' => '燃費を把握できない・上の基準を下回っている（その他のもの）',
    );
    return array(
        'k67'   => '燃費判断基準等 1 1-1(6) 又は (7) の基準を上回っている',
        'k5'    => '燃費判断基準等 1 1-1(5) の基準を上回っている',
        'k234'  => '(6)(7)(5) を下回り、燃費判断基準等 1 1-1(2)(3)又は(4) の基準を上回っている',
        'other' => '燃費を把握できない・上の基準を下回っている（その他のもの）',
    );
}
const KC_GRADE_COLS = array('k67' => 0, 'k5' => 1, 'k234' => 2, 'other' => 3);

/* ---------- 改良トンキロ法の式（告示 4(1)①〜⑦）  x = a ／ (y/100)^b ／ z^c   x: L/トンキロ  y: 積載率（%）  z: 最大積載量（kg） ---------- */
function kc_tonkiro_coef(string $fuel, string $grade): ?array
{
    $T = array(
        'kihatsu' => array('k5' => array(6.96, 0.927, 0.612, '①'), 'k234' => array(6.23, 0.927, 0.565, '②'), 'other' => array(14.4, 0.927, 0.648, '③')),
        'keiyu'   => array('k67' => array(8.83, 0.812, 0.623, '④'), 'k5' => array(10.8, 0.812, 0.654, '⑤'), 'k234' => array(14.0, 0.812, 0.658, '⑥'), 'other' => array(15.0, 0.812, 0.654, '⑦')),
    );
    return $T[$fuel][$grade] ?? null;
}

/* ---------- 最大積載量の区分（告示 別表第2・第3） ---------- */
function kc_ranges(string $fuel): array
{
    if ($fuel === 'kihatsu') return array(array(0, 500, '500kg 未満'), array(500, 1500, '500kg 以上 1,500kg 未満'), array(1500, null, '1,500kg 以上'));
    return array(array(0, 1000, '1,000kg 未満'), array(1000, 2000, '1,000kg 以上 2,000kg 未満'), array(2000, 4000, '2,000kg 以上 4,000kg 未満'), array(4000, 6000, '4,000kg 以上 6,000kg 未満'),
        array(6000, 8000, '6,000kg 以上 8,000kg 未満'), array(8000, 10000, '8,000kg 以上 10,000kg 未満'), array(10000, 12000, '10,000kg 以上 12,000kg 未満'), array(12000, 17000, '12,000kg 以上 17,000kg 未満'), array(17000, null, '17,000kg 以上'));
}
function kc_range_ix(string $fuel, float $maxload): int
{
    foreach (kc_ranges($fuel) as $i => $r) if ($maxload >= $r[0] && ($r[1] === null || $maxload < $r[1])) return $i;
    return -1;
}
/** 別表第2（燃費 km/L）と別表第3（燃料使用量 L/トンキロ）。行は最大積載量の区分、列は (6)(7)・(5)・(2)(3)(4)・その他。null は表に値が無い欄。 */
function kc_table(string $which, string $use, string $fuel): array
{
    $n = null;
    $T = array(
        'nenpi' => array(
            'jigyo' => array(
                'kihatsu' => array(array($n, 15.9, 13.5, 9.48), array($n, 10.5, 8.49, 6.51), array($n, 8.79, 6.96, 5.53)),
                'keiyu'   => array(array($n, 12.9, 10.2, 9.31), array(8.50, 8.50, 6.93, 6.28), array(6.33, $n, 5.28, 4.78), array(5.13, $n, 4.36, 3.93), array(4.55, $n, 3.91, 3.52), array(3.88, $n, 3.37, 3.03), array(3.65, $n, 3.19, 2.86), array(3.35, $n, 2.96, 2.66), array(2.97, $n, 2.65, 2.38)),
            ),
            'jika' => array(
                'kihatsu' => array(array($n, 16.9, 14.4, 10.1), array($n, 11.1, 8.98, 6.89), array($n, 9.01, 7.14, 5.67)),
                'keiyu'   => array(array($n, 14.9, 11.8, 10.7), array(9.48, 9.48, 7.72, 7.00), array(6.71, $n, 5.60, 5.06), array(5.45, $n, 4.63, 4.18), array(4.73, $n, 4.07, 3.67), array(4.08, $n, 3.54, 3.18), array(3.78, $n, 3.30, 2.97), array(3.52, $n, 3.11, 2.79), array(2.99, $n, 2.67, 2.40)),
            ),
        ),
        'tonkiro' => array(
            'jigyo' => array(
                'kihatsu' => array(array($n, 0.725, 0.854, 1.21), array($n, 0.381, 0.472, 0.615), array($n, 0.250, 0.315, 0.397)),
                'keiyu'   => array(array($n, 0.714, 0.903, 0.992), array(0.286, 0.286, 0.351, 0.387), array(0.145, $n, 0.173, 0.192), array(0.0961, $n, 0.113, 0.125), array(0.0779, $n, 0.0906, 0.101), array(0.0525, $n, 0.0605, 0.0672), array(0.0463, $n, 0.0530, 0.0589), array(0.0390, $n, 0.0442, 0.0492), array(0.0314, $n, 0.0352, 0.0392)),
            ),
            'jika' => array(
                'kihatsu' => array(array($n, 1.63, 1.92, 2.73), array($n, 0.858, 1.06, 1.38), array($n, 0.460, 0.580, 0.731)),
                'keiyu'   => array(array($n, 1.20, 1.52, 1.67), array(0.602, 0.602, 0.738, 0.815), array(0.199, $n, 0.238, 0.263), array(0.120, $n, 0.141, 0.156), array(0.0944, $n, 0.110, 0.122), array(0.0639, $n, 0.0737, 0.0819), array(0.0564, $n, 0.0646, 0.0718), array(0.0475, $n, 0.0538, 0.0599), array(0.0383, $n, 0.0429, 0.0478)),
            ),
        ),
    );
    return $T[$which][$use][$fuel] ?? array();
}
/** 表の1つの値。表に無い組み合わせは null。 */
function kc_table_value(string $which, string $use, string $fuel, float $maxload, string $grade): ?float
{
    $i = kc_range_ix($fuel, $maxload); $c = KC_GRADE_COLS[$grade] ?? null;
    if ($i < 0 || $c === null) return null;
    return kc_table($which, $use, $fuel)[$i][$c] ?? null;
}
function kc_uses(): array { return array('jigyo' => '事業用貨物自動車', 'jika' => '自家用貨物自動車'); }

/* ---------- 算定方法 ---------- */
function kc_methods(): array
{
    return array(
        'auto'    => '自動（燃料の量があれば燃料法、無ければ燃費法、走行距離も無ければ改良トンキロ法）',
        'fuel'    => '燃料法（運行ごとの燃料使用量 × 係数）',
        'nenpi'   => '燃費法（走行距離 ÷ 燃費）',
        'tonkiro' => '改良トンキロ法（トンキロ × 積載率と最大積載量の式）',
    );
}
function kc_method_short(string $m): string { return array('fuel' => '燃料法', 'nenpi' => '燃費法', 'tonkiro' => '改良トンキロ法', 'tonkiro_t' => 'トンキロ法（別表第3）', 'auto' => '自動', '' => '算定できない')[$m] ?? $m; }

/* ---------- 法律の数字（条文で確かめた値） ---------- */
const KC_SHOENE_TONKIRO = 30000000;   // 省エネ法の特定荷主：年度の輸送量 三千万トンキロ以上（省エネ法 第113条第1項・施行令 第12条第2項）
const KC_BUTSURYU_TON = 90000;        // 物流効率化法の特定第一種荷主：年度の貨物の重量 九万トン以上（物流効率化法 第45条第1項・施行令 第6条第3項）
const KC_BUTSURYU_EFFORT_ON = '2025-04-01';   // 荷主・貨物自動車運送事業者等の努力義務の施行（令和6年法律第23号・e-Gov の改正履歴）
const KC_BUTSURYU_TOKUTEI_ON = '2026-04-01';  // 特定荷主等の指定・中長期計画・定期報告の施行（同）
