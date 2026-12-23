<?php
/**
 * デモの見本（訪問者ごとの置き場を作るときに1回だけ入れる）。
 * 運送会社・車両の登録番号・運転者・荷主・行き先はすべて架空。数字も見本で、実在の運行ではない。
 * 日付は見本を開いた日から数える（いつ開いても今月と先月の報告が出るように）。乱数は種を決めているので、毎回同じ見本になる。
 */
function kc_demo_seed_run(PDO $db): void
{
    $db->beginTransaction();
    $veh = fn(array $x) => kc_insert('vehicles', $x + array('name' => '', 'use' => 'jigyo', 'fuel' => 'keiyu', 'nenpi_actual' => '', 'grade' => 'other', 'active' => 1, 'note' => '見本の車両（架空）'));
    $v1 = $veh(array('plate' => '見本 100 か 11-01', 'name' => '2t 平ボディ', 'maxload' => '2000', 'grade' => 'k234'));
    $v2 = $veh(array('plate' => '見本 100 か 11-02', 'name' => '4t ウイング（満タン法で燃料を記録）', 'maxload' => '3750', 'grade' => 'k67'));
    $v3 = $veh(array('plate' => '見本 100 か 11-03', 'name' => '大型 ウイング（積合せ便）', 'maxload' => '13500'));
    $v4 = $veh(array('plate' => '見本 400 あ 11-04', 'name' => '軽バン', 'fuel' => 'kihatsu', 'maxload' => '350', 'grade' => 'k5'));
    $v5 = $veh(array('plate' => '見本 100 か 11-05', 'name' => '増トン（最大積載量が未記入の例）', 'maxload' => ''));
    $drv = fn(string $n) => kc_insert('drivers', array('name' => $n, 'office' => '本社営業所', 'active' => 1, 'note' => '見本'));
    $d = array($drv('見本 一郎'), $drv('海月 二郎'), $drv('見本 三郎'), $drv('海月 四子'));
    $shp = fn(string $n, string $c, string $note = '') => kc_insert('shippers', array('name' => $n, 'contact' => $c, 'address' => '愛知県見本市（架空）', 'tel' => '000-000-0000', 'email' => '', 'report_note' => $note, 'note' => '見本の荷主'));
    $s1 = $shp('くらげ食品株式会社（架空）', '物流部 ご担当者様', '月末締め・翌月10日までにお渡しする取り決め（見本）');
    $s2 = $shp('見本製紙株式会社（架空）', '総務部 環境担当様');
    $s3 = $shp('海月精機株式会社（架空）', '購買部 ご担当者様');
    $s4 = $shp('見本ホームセンター株式会社（架空）', '店舗運営部 ご担当者様');
    mt_srand(20261223);
    $tm = fn(int $m) => sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60);
    $load = function (int $trip, int $sid, string $item, int $kg, int $km, bool $times = true, int $not = 0) use ($tm): void {
        $a = mt_rand(7 * 60 + 30, 9 * 60 + 30); $ap = mt_rand(0, 2) ? $a + mt_rand(-20, 30) : null; $base = ($ap !== null && $ap > $a) ? $ap : $a;
        $st = $base + (mt_rand(0, 3) ? mt_rand(5, 70) : mt_rand(90, 150)); $en = $st + mt_rand(20, 55);
        kc_insert('loads', array('trip_id' => $trip, 'shipper_id' => $sid, 'item' => $item, 'weight_kg' => (string)$kg, 'dist_km' => (string)$km, 'arrive' => $times ? $tm($a) : '', 'appt' => $times && $ap !== null ? $tm($ap) : '', 'uketsuke' => '', 'start' => $times ? $tm($st) : '', 'end' => $times ? $tm($en) : '', 'not_ninushi' => $not));
    };
    $trip = fn(string $day, int $v, int $drv, string $to, int $km, string $fuel = '', string $no = '1') => kc_insert('trips', array('run_on' => $day, 'vehicle_id' => $v, 'driver_id' => $drv, 'from_place' => '本社営業所', 'to_place' => $to, 'trip_no' => $no, 'distance_km' => (string)$km, 'fuel_l' => $fuel, 'rate_unknown' => 0, 'note' => '', 'source' => '見本'));
    for ($back = 70; $back >= 0; $back--) {
        $day = date('Y-m-d', strtotime(kc_today() . ' 12:00 -' . $back . ' days'));
        if ((int)date('N', strtotime($day)) >= 6) continue;
        // 2t：くらげ食品の配送
        $km = mt_rand(60, 140); $t = $trip($day, $v1, $d[0], '見本市 くらげ食品 物流センター → 店舗', $km);
        $load($t, $s1, '冷凍食品', mt_rand(900, 1900), (int)round($km * 0.55));
        // 4t：見本製紙（燃料は満タン法）
        $km = mt_rand(150, 260); $t = $trip($day, $v2, $d[1], '見本製紙 第二工場', $km, (string)round($km / mt_rand(55, 68) * 10, 1));
        $load($t, $s2, '段ボール原紙', mt_rand(2200, 3600), (int)round($km * 0.48));
        // 大型：積合せ（海月精機＋見本ホームセンター）
        if ($back % 2 === 0) { $km = mt_rand(280, 420); $t = $trip($day, $v3, $d[2], '見本市 → 隣県 物流拠点', $km);
            $load($t, $s3, '機械部品', mt_rand(3000, 6000), (int)round($km * 0.45)); $load($t, $s4, '園芸用品', mt_rand(2000, 5000), (int)round($km * 0.4), true, $back % 6 === 0 ? 1 : 0); }
        // 軽バン：くらげ食品の小口
        if ($back % 3 === 0) { $km = mt_rand(30, 80); $t = $trip($day, $v4, $d[3], '見本市内 小口配送', $km); $load($t, $s1, '業務用食材', mt_rand(120, 300), $km, false); }
    }
    // 確かめたいことの例
    $t = $trip(date('Y-m-d', strtotime(kc_today() . ' 12:00 -3 days')), $v5, $d[2], '見本製紙 本社工場', 120); $load($t, $s2, '紙製品', 4500, 60);
    $t = $trip(date('Y-m-d', strtotime(kc_today() . ' 12:00 -5 days')), $v1, $d[0], 'くらげ食品 物流センター', 90, '', '2'); $load($t, $s1, '冷凍食品（重量の入れ間違いの例）', 2300, 50);
    $trip(date('Y-m-d', strtotime(kc_today() . ' 12:00 -6 days')), $v3, $d[2], '回送（積荷なし）', 210, '', '2');
    $db->commit();
}
