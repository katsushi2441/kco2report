#!/usr/bin/env python3
"""デモの OGP 画像（1200×630）を作る: /usr/bin/python3 scripts/make_ogp.py → outputs/kco2report-ogp.png
看板は検索の言葉（輸送CO2排出量）をいちばん大きく。マスコットは public/kco2report-mascot.png をそのまま（変形させない）。"""
import base64, pathlib
from playwright.sync_api import sync_playwright
ROOT = pathlib.Path(__file__).resolve().parent.parent
m = base64.b64encode((ROOT / "public" / "kco2report-mascot.png").read_bytes()).decode()
html = f"""<!doctype html><html lang="ja"><meta charset="utf-8"><style>
body{{margin:0;width:1200px;height:630px;background:#f4f8fb;font-family:"Noto Sans CJK JP","Noto Sans JP",sans-serif;color:#13211f}}
.w{{position:absolute;inset:0;padding:60px 70px;border-top:18px solid #1f5f99}}
.k{{font-size:118px;font-weight:900;line-height:1.1;color:#164a78;letter-spacing:.02em}}
.s{{font-size:44px;font-weight:800;margin-top:22px;line-height:1.45}}
.t{{font-size:30px;font-weight:700;margin-top:14px;color:#3d5450}}
.b{{position:absolute;left:70px;bottom:44px;font-size:34px;font-weight:900;display:flex;flex-direction:column;gap:6px}}
.b small{{font-size:24px;font-weight:700;color:#5c6b68}}
img{{position:absolute;right:70px;bottom:48px;height:280px;width:auto}}
</style><div class="w"><div class="k">輸送CO2排出量</div><div class="s">荷主ごと・月ごとの算定と<br>荷待ち時間を報告書に</div>
<div class="t">燃料法・燃費法・改良トンキロ法・運転日報の CSV</div>
<div class="b">Kurage 輸送CO2レポート<small>株式会社エクスブリッジ</small></div><img src="data:image/png;base64,{m}" alt=""></div></html>"""
with sync_playwright() as p:
    b = p.chromium.launch(); pg = b.new_page(viewport={"width": 1200, "height": 630}); pg.set_content(html)
    (ROOT / "outputs").mkdir(exist_ok=True); pg.screenshot(path=str(ROOT / "outputs" / "kco2report-ogp.png")); b.close()
print(ROOT / "outputs" / "kco2report-ogp.png")
