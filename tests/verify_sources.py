#!/usr/bin/env python3
"""台帳の式・表・係数・閾値を、出どころの本文と突き合わせる。
  /usr/bin/python3 scripts/egov_fetch.py              # e-Gov 法令API から現行の版を outputs/egov/ に取る
  /usr/bin/python3 tests/verify_sources.py            # 告示の PDF（outputs/src/、無ければ取る）と e-Gov の本文で確かめる
告示 第66号は e-Gov に無いので、国土交通省の PDF を pdftotext で文字にして、式の係数と別表の値が本文にあるかを見る。"""
import json, pathlib, re, subprocess, sys, unicodedata, urllib.request
ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from egov_text import load, txt, article  # noqa: E402

errors, n = [], [0]
def check(what, ok, detail=""):
    n[0] += 1
    print(("  OK  " if ok else "  NG  ") + what + (f"（{detail}）" if detail and not ok else ""))
    if not ok: errors.append(what)

php = subprocess.run(["php", "-r", r"""
require 'public/kco2report_seido.php';
$t = array(); foreach (array('nenpi','tonkiro') as $w) foreach (array('jigyo','jika') as $u) foreach (array('keiyu','kihatsu') as $f) $t[$w][$u][$f] = kc_table($w,$u,$f);
$c = array(); foreach (array('keiyu','kihatsu') as $f) foreach (kc_grades($f) as $g => $_) $c[$f][$g] = kc_tonkiro_coef($f,$g);
echo json_encode(array('laws'=>kc_laws(),'fuels'=>kc_fuels(),'tables'=>$t,'coef'=>$c,'shoene'=>KC_SHOENE_TONKIRO,'butsuryu'=>KC_BUTSURYU_TON,'eff'=>KC_BUTSURYU_EFFORT_ON,'tok'=>KC_BUTSURYU_TOKUTEI_ON));
"""], cwd=ROOT, capture_output=True, text=True, check=True)
S = json.loads(php.stdout)

print("■ 告示 第66号（国土交通省の PDF）")
pdf = ROOT / "outputs" / "src" / "kokuji66_mlit_001611371.pdf"
if not pdf.exists():
    pdf.parent.mkdir(parents=True, exist_ok=True)
    req = urllib.request.Request(S["laws"]["kokuji"]["url"], headers={"User-Agent": "Mozilla/5.0 kco2report-verify"})
    pdf.write_bytes(urllib.request.urlopen(req, timeout=90).read())
raw = subprocess.run(["pdftotext", "-layout", str(pdf), "-"], capture_output=True, text=True, check=True).stdout
K = unicodedata.normalize("NFKC", raw)
flat = re.sub(r"\s+", "", K)
check("告示の題名", "貨物輸送事業者に行わせる貨物の輸送に係るエネルギーの使用量の算定の方法" in flat)
check("令和4年3月31日経済産業省告示第84号まで", "令和4年3月31日経済産業省告示第84号" in flat)
for f, gs in S["coef"].items():
    for g, (a, b, c, no) in gs.items():
        a_s = (f"{a:.2f}".rstrip("0").rstrip(".") if a != int(a) else f"{a:.1f}")
        pat = f"x={a_s}/(y/100){b:g}/z{c:g}"
        pat = pat.replace("0.", "0.")
        check(f"式 {no} {f}・{g}: {pat}", pat in flat, "本文に無い")
nums = re.findall(r"\d+\.\d+", K)
def table_block(no):
    s = re.search(r"^\s*別表第\s*" + str(no) + r"\s*$", K, re.M).end(); e = re.search(r"^\s*別表第\s*" + str(no + 1) + r"\s*$", K, re.M).start()
    return [float(x) for x in re.findall(r"\d+\.\d+", K[s:e])]
b2 = table_block(2)
b3 = table_block(3)
def ours(w):  # PDF の並び（事業用 揮発油→軽油、自家用 揮発油→軽油、行ごとに左から）
    o = []
    for u in ("jigyo", "jika"):
        for f in ("kihatsu", "keiyu"):
            for row in S["tables"][w][u][f]:
                o += [v for v in row if v is not None]
    return o
check("別表第2 の値が本文の並びと同じ（" + str(len(ours('nenpi'))) + "個）", [round(x, 4) for x in b2] == [round(x, 4) for x in ours("nenpi")], f"本文 {b2[:8]}…")
check("別表第3 の値が本文の並びと同じ（" + str(len(ours('tonkiro'))) + "個）", [round(x, 4) for x in b3] == [round(x, 4) for x in ours("tonkiro")], f"本文 {b3[:8]}…")
check("別表第1 揮発油 34.6GJ・軽油 37.7GJ", "揮発油1kl34.6GJ" in flat and "軽油1kl37.7GJ" in flat and S["fuels"]["kihatsu"]["heat_kokuji"] == 34.6 and S["fuels"]["keiyu"]["heat_kokuji"] == 37.7)

print("■ 算定省令 別表第一")
d, root = load(ROOT / "outputs" / "egov" / "418M60001400003.json")
check("版", d["revision_info"]["law_revision_id"] in S["laws"]["santei"]["ver"], d["revision_info"]["law_revision_id"])
for a in root.iter("AppdxTable"):
    t = re.sub(r"\|+", "|", txt(a).replace("\n", "|"))
    if t.startswith("|別表第一|"): T1 = t; break
kan = {"〇": "0", "一": "1", "二": "2", "三": "3", "四": "4", "五": "5", "六": "6", "七": "7", "八": "8", "九": "9", "・": "."}
def kn(s): return "".join(kan.get(ch, ch) for ch in s)
for f, name in (("keiyu", "軽油"), ("kihatsu", "揮発油")):
    m = re.search(r"\|" + name + r"\|キロリットル\|([^|]+)\|([^|]+)\|", T1)
    heat = float(kn(m.group(1)).replace("十", "")) if m else None
    # 「三十八・〇」→ 38.0（十の位だけの書き方）
    if m:
        s = m.group(1); tens = kn(s.split("十")[0]) if "十" in s else "0"; rest = kn(s.split("十")[1]) if "十" in s else kn(s)
        heat = float((tens or "1") + (rest if not rest.startswith(".") else "0" + rest)) if "十" in s else float(rest)
    ef = float(kn(m.group(2))) if m else None
    check(f"{name}：単位発熱量 {S['fuels'][f]['heat']}GJ/kL・排出係数 {S['fuels'][f]['ef']}tC/GJ", m is not None and abs(heat - S["fuels"][f]["heat"]) < 1e-9 and abs(ef - S["fuels"][f]["ef"]) < 1e-9, f"本文 {m.group(1) if m else None} {m.group(2) if m else None}")
a2 = txt(article(root, "2"))
check("第2条第4項：排出係数に十二分の四十四を乗じる", "第五欄に掲げる係数に十二分の四十四を乗じて得た数" in a2)

print("■ 省エネ法・物流効率化法")
d, root = load(ROOT / "outputs" / "egov" / "354CO0000000267.json")
check("省エネ法施行令 第12条第2項：三千万トンキロ", "三千万トンキロ" in txt(article(root, "12")) and S["shoene"] == 30000000)
d, root = load(ROOT / "outputs" / "egov" / "354AC0000000049.json")
check("省エネ法 第115条：特定荷主の定期報告に CO2 排出量", "二酸化炭素の排出量" in txt(article(root, "115")))
d, root = load(ROOT / "outputs" / "egov" / "417CO0000000298.json")
check("物流効率化法施行令 第6条第3項：九万トン", "九万トン" in txt(article(root, "6")) and S["butsuryu"] == 90000)
d, root = load(ROOT / "outputs" / "egov" / "417AC0000000085.json")
check("物流効率化法の版", d["revision_info"]["law_revision_id"] == S["laws"]["butsuryu"]["ver"], d["revision_info"]["law_revision_id"])
check("第42条 荷主の努力義務", "荷主の努力義務" in txt(article(root, "42")))
check("第45条 特定荷主の指定", "特定荷主の指定" in txt(article(root, "45")))
d, root = load(ROOT / "outputs" / "egov" / "417M60000800100.json")
check("国交省令 第5条第2項：到着した時刻から荷役等を開始した時刻まで", "到着した時刻" in txt(article(root, "5")) and "荷役等（同条第三号に規定する荷役等をいう。次条第二項において同じ。）を開始した時刻までの時間" in txt(article(root, "5")))
check("国交省令 第6条第2項：荷役等を開始した時刻から終了した時刻まで", "荷役等を開始した時刻から終了した時刻までの時間" in txt(article(root, "6")))
try:
    req = urllib.request.Request("https://laws.e-gov.go.jp/api/2/law_revisions/417AC0000000085?response_format=json", headers={"User-Agent": "kco2report-verify/0.1"})
    revs = json.load(urllib.request.urlopen(req, timeout=60))["revisions"]
    ds = {r["amendment_enforcement_date"] for r in revs if r["amendment_law_num"] == "令和六年法律第二十三号"}
    check(f"令和6年法律第23号の施行日に {S['eff']} と {S['tok']} がある", S["eff"] in ds and S["tok"] in ds, str(sorted(ds)))
except Exception as e:  # 通信できないとき
    check("改正の履歴（e-Gov）", False, str(e))

print(f"\n確かめた数: {n[0]}  違い: {'・'.join(errors) if errors else 'なし'}")
sys.exit(1 if errors else 0)
