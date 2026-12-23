#!/usr/bin/env python3
"""画面を通しで確かめる（playwright・/usr/bin/python3）。
デモの置き場（tests/serve_local.sh <ポート> demo）:
  説明のページ → ホーム（見本）→ 車両（足す・区分の誤りを断る）→ 荷主を足す → 運行を足す（積合せ・荷待ちの時刻）→ 運行の算定の比べ
  → 運行の一覧 → 荷主への報告（方法を変える）→ 荷主ごとの集計 → 運転日報の CSV → CSV の書き出し → 印刷（PNG と PDF）→ 決まりと出どころ → 設定 → スマホ幅
普通の置き場（tests/serve_local.sh <ポート>・合言葉 localtest・AI の窓口の合言葉 testtoken123）も --plain で:
  ログイン前は入れない → noindex → ログイン → AI の窓口（?api=mcp）を合言葉あり・なしで → 下書きを運行にする
  /usr/bin/python3 tests/e2e.py http://127.0.0.1:18411/kco2report.php --plain http://127.0.0.1:18412/kco2report.php
公開したデモは  /usr/bin/python3 tests/e2e.py https://proto.exbridge.jp/kco2report/kco2report.php
撮影は outputs/shots/、印刷は outputs/print/（PNG と PDF）。
"""
import json, pathlib, sys, urllib.request, urllib.error
from playwright.sync_api import sync_playwright

ROOT = pathlib.Path(__file__).resolve().parent.parent
argv = sys.argv[1:]
PLAIN = None
if "--plain" in argv:
    i = argv.index("--plain"); PLAIN = argv[i + 1]; del argv[i:i + 2]
URL = argv[0] if argv else "http://127.0.0.1:18411/kco2report.php"
LP = URL.rsplit("/", 1)[0] + "/"
SHOTS = ROOT / "outputs" / "shots"; SHOTS.mkdir(parents=True, exist_ok=True)
PRINT = ROOT / "outputs" / "print"; PRINT.mkdir(parents=True, exist_ok=True)
errors, n = [], [0]


def check(what, got, want):
    n[0] += 1
    ok = got == want
    print(f"  {'OK' if ok else 'NG'}  {what}: {got!r}" + ("" if ok else f"（答え {want!r}）"))
    if not ok: errors.append(what)


def no_overflow(page):
    return page.evaluate("""() => { const w = window.innerWidth;
        if (document.scrollingElement.scrollWidth > w + 1 || document.body.scrollWidth > w + 1) return false;
        return ![...document.querySelectorAll('body *')].some(e => !e.closest('.scroll-x') && !e.closest('.scroll') && e.getBoundingClientRect().right > w + 2); }""")


def mcp(url, token, cmd, args=None):
    req = urllib.request.Request(url + "?api=mcp", data=json.dumps({"cmd": cmd, "args": args or {}}).encode(), method="POST",
                                 headers={"Content-Type": "application/json", **({"X-KCO2REPORT-Token": token} if token else {})})
    try:
        with urllib.request.urlopen(req, timeout=60) as r: return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")


CSV = ("日付,運行番号,車両,運転者,出発地,到着地,走行距離（km）,燃料使用量（L）,荷主,品名,重量（kg）,輸送距離（km）,到着時刻,予約時刻,受付時刻,荷役開始,荷役終了,荷主都合でない\n"
       "{d},E2E-1,見本 100 か 11-02,見本 一郎,本社営業所,e2e 団地,120,30,くらげ食品株式会社（架空）,e2e 食品,1500,60,8:00,8:30,,9:00,9:30,\n"
       "{d},E2E-1,見本 100 か 11-02,見本 一郎,,,,,e2e 新しい荷主,e2e 紙,500,40,10:00,,10:05,10:20,10:40,1\n")

with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP", accept_downloads=True, user_agent="Mozilla/5.0 (X11; Linux x86_64) Chrome/130 e2e-browser")
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))
    page.on("dialog", lambda d: d.accept())
    def dl(url):
        with page.expect_download() as d:
            page.evaluate("u => { const a = document.createElement('a'); a.href = u; document.body.appendChild(a); a.click(); a.remove(); }", url)
        return pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig")
    body = lambda: page.inner_text("body")
    def shot(name): page.screenshot(path=str(SHOTS / f"e2e_{name}.png"), full_page=True)

    print("■ 説明のページ")
    r = page.goto(LP); check("説明のページ 200", r.status, 200)
    check("noindex なし", page.locator('meta[name=robots]').get_attribute("content"), "index,follow,max-image-preview:large")
    check("題名に輸送CO2排出量", "輸送CO2排出量" in page.title(), True)
    check("FAQ の JSON-LD", "FAQPage" in page.locator('script[type="application/ld+json"]').inner_text(), True)
    check("改良トンキロ法の式の表", "x = 15 ／ (y/100)^0.812 ／ z^0.654" in body(), True)
    shot("00_lp")

    print("■ ホーム（見本）")
    page.goto(URL); t = body()
    check("見本の会社名", "くらげ運輸（デモ・架空）" in t, True)
    check("デモの案内", "これはデモです" in t, True)
    check("荷主ごとの表に4社", sum(1 for s in ("くらげ食品", "見本製紙", "海月精機", "見本ホームセンター") if s in t), 4)
    check("確かめたいことに最大積載量が未記入", "見本 100 か 11-05：車両の最大積載量が未記入" in t.replace("\n", ""), True)
    check("ヘッダーのマスコット", page.locator("a.brand img").get_attribute("src"), "kco2report-mascot.png")
    shot("01_home")

    print("■ 車両")
    page.goto(URL + "?p=vehicles"); shot("02_vehicles")
    check("4t の燃費は別表第2 の 6.33", "6.33km/L" in body(), True)
    page.goto(URL + "?p=vehicle_edit")
    page.fill("#f_plate", "e2e 100 か 99-99"); page.select_option("#f_fuel", "kihatsu"); page.fill("#f_maxload", "1200"); page.select_option("#f_grade", "k67")
    page.click("button.btn:has-text('保存')")
    check("揮発油に (6)(7) は断る", "燃費の基準の区分がこの燃料に無い" in body(), True)
    page.select_option("#f_grade", "k5"); page.click("button.btn:has-text('保存')")
    check("保存すると一覧に", "e2e 100 か 99-99" in body(), True)

    print("■ 荷主を足す")
    page.goto(URL + "?p=shipper_edit"); page.fill("#f_name", "e2e 荷主株式会社"); page.fill("#f_contact", "e2e ご担当者様")
    with page.expect_navigation(): page.click("button.btn:has-text('保存')")
    page.wait_for_url("**p=shippers**")
    check("荷主の一覧に", "e2e 荷主株式会社" in body(), True)

    print("■ 運行を足す（積合せ）")
    page.goto(URL + "?p=trip_edit")
    page.select_option("#f_vehicle_id", label="見本 100 か 11-02"); page.fill("#f_distance_km", "200"); page.fill("#f_to_place", "e2e 行き先")
    page.select_option("select[name='ld[0][shipper_id]']", label="e2e 荷主株式会社"); page.fill("input[name='ld[0][weight_kg]']", "1000"); page.fill("input[name='ld[0][dist_km]']", "50")
    page.fill("input[name='ld[0][arrive]']", "8:10"); page.fill("input[name='ld[0][appt]']", "8:30"); page.fill("input[name='ld[0][start]']", "9:05"); page.fill("input[name='ld[0][end]']", "9:40")
    page.select_option("select[name='ld[1][shipper_id]']", label="見本製紙株式会社（架空）"); page.fill("input[name='ld[1][weight_kg]']", "2000"); page.fill("input[name='ld[1][dist_km]']", "100")
    page.click("button.btn:has-text('保存')"); t = body()
    check("保存した", "保存しました。" in t, True)
    check("3つの方法が並ぶ", all(s in t for s in ("燃料法", "燃費法", "改良トンキロ法")), True)
    check("燃費法 200km ÷ 6.33", "走行距離 200km ÷ 燃費 6.33km/L（告示 別表第2）" in t.replace(".0km", "km"), True)
    check("荷主ごとの割合 20%", "20.0%" in t, True)
    check("荷待ち 35分", "0時間35分" in t, True)
    shot("03_trip")
    page.fill("input[name='ld[0][arrive]']", "25:00"); page.click("button.btn:has-text('保存')")
    check("読めない時刻を断る", "到着は 9:30 のように入れてください" in body(), True)

    print("■ 運行の一覧・報告")
    page.goto(URL + "?p=trips"); shot("04_trips")
    check("一覧に e2e の運行", "e2e 行き先" in body(), True)
    page.goto(URL + "?p=report"); shot("05_report")
    check("報告の表に合計の行", "合計" in body(), True)
    sid = page.locator("select[name=shipper] option", has_text="くらげ食品").get_attribute("value")
    page.goto(URL + f"?p=report&shipper={sid}&m=tonkiro"); t = body()
    check("改良トンキロ法で出す", "改良トンキロ法（トンキロ × 積載率と最大積載量の式）" in t, True)
    page.goto(URL + "?p=summary"); shot("06_summary")
    check("集計に4社以上", body().count("（架空）") >= 4, True)

    print("■ 運転日報の CSV")
    import datetime
    d = datetime.date.today().isoformat()
    page.goto(URL + "?p=import"); page.fill("textarea[name=csv_text]", CSV.format(d=d)); page.click("button.btn:has-text('取り込む')"); t = body()
    check("1運行・積荷2件", "運行を 1件足し、0件を入れ直しました（積荷 2件" in t, True)
    check("新しい荷主を足した", "荷主「e2e 新しい荷主」" in t, True)
    page.goto(URL + "?p=import"); page.fill("textarea[name=csv_text]", CSV.format(d=d)); page.click("button.btn:has-text('取り込む')")
    check("同じ番号は入れ直し", "運行を 0件足し、1件を入れ直しました" in body(), True)
    shot("07_import")

    print("■ CSV")
    c = dl(URL + f"?p=csv&t=report&shipper={sid}")
    check("報告の CSV の見出し", c.splitlines()[0].startswith("荷主,月,運行,積荷,重量（t）,トンキロ"), True)
    c = dl(URL + f"?p=csv&t=report_trips&shipper={sid}")
    check("明細の CSV に告示の式", "告示 4(1)" in c or "燃料使用量" in c or "別表第2" in c, True)
    c = dl(URL + "?p=csv&t=sample")
    check("見本の CSV を取り込める見出し", c.splitlines()[0].split(",")[:3], ["日付", "運行番号", "車両"])

    print("■ 印刷")
    for f, q, name in (("report", f"&shipper={sid}", "report"), ("summary", "", "summary"), ("trips", "", "trips")):
        page.goto(URL + f"?p=print&f={f}{q}"); page.screenshot(path=str(PRINT / f"{name}.png"), full_page=True)
        page.pdf(path=str(PRINT / f"{name}.pdf"), prefer_css_page_size=True)
        check(f"印刷 {name}", page.locator("h1").inner_text() != "", True)
    page.goto(URL + f"?p=print&f=report&shipper={sid}")
    check("報告書に係数と式の出どころ", all(s in body() for s in ("平成18年経済産業省告示第66号", "kg-CO2/L", "国土交通省関係物資の流通の効率化に関する法律施行規則 第5条")), True)

    print("■ 決まり・設定・下書き")
    page.goto(URL + "?p=rules"); t = body(); shot("08_rules")
    check("別表第3 の 0.192", "0.192" in t, True)
    check("確かめていないこと", "確かめていないこと" in t, True)
    page.goto(URL + "?p=settings"); page.select_option("select[name=method]", "nenpi"); page.click("button.btn:has-text('保存')")
    check("設定を保存", "保存しました。" in body(), True)
    page.goto(URL + "?p=drafts"); check("下書きの画面", "AI の下書き" in body(), True)

    print("■ スマホ幅")
    m = b.new_context(viewport={"width": 390, "height": 844}, locale="ja-JP", is_mobile=True, user_agent="Mozilla/5.0 (iPhone) Mobile e2e-browser", storage_state=ctx.storage_state())
    mp = m.new_page()
    for q in ("", "?p=trips", "?p=report", "?p=summary", "?p=trip_edit", "?p=vehicles", "?p=import", "?p=rules"):
        mp.goto(URL + q); check(f"はみ出さない {q or 'ホーム'}", no_overflow(mp), True)
    mp.goto(LP); check("はみ出さない 説明のページ", no_overflow(mp), True); mp.screenshot(path=str(SHOTS / "e2e_09_mobile_lp.png"), full_page=True)
    mp.goto(URL); mp.screenshot(path=str(SHOTS / "e2e_10_mobile_home.png"), full_page=True)
    m.close()

    if PLAIN:
        print("■ 普通の置き場")
        q = b.new_context(locale="ja-JP"); pp = q.new_page()
        pp.goto(PLAIN); check("ログインの画面", pp.locator("h1").inner_text(), "ログイン")
        check("noindex", pp.locator('meta[name=robots]').get_attribute("content"), "noindex")
        pp.goto(PLAIN + "?p=trips"); check("入らずに運行は見えない", pp.locator("h1").inner_text(), "ログイン")
        pp.fill("input[name=pass]", "違う"); pp.click("button"); check("違う合言葉", "合言葉が違います" in pp.inner_text("body"), True)
        pp.fill("input[name=pass]", "localtest"); pp.click("button"); check("入れた", "荷主に渡す輸送CO2と運行の報告" in pp.inner_text("body"), True)
        st, j = mcp(PLAIN, "", "summary"); check("窓口：合言葉なしは 401", st, 401)
        st, j = mcp(PLAIN, "testtoken123", "summary"); check("窓口：summary", (st, j.get("ok")), (200, True))
        pp.goto(PLAIN + "?p=vehicle_edit"); pp.fill("#f_plate", "平 100 か 1"); pp.fill("#f_maxload", "3750"); pp.click("button.btn:has-text('保存')")
        pp.goto(PLAIN + "?p=shipper_edit"); pp.fill("#f_name", "平の荷主"); pp.click("button.btn:has-text('保存')")
        st, v = mcp(PLAIN, "testtoken123", "vehicles"); vid = v["result"]["vehicles"][-1]["id"]
        st, s = mcp(PLAIN, "testtoken123", "shippers"); sid2 = s["result"]["shippers"][-1]["id"]
        st, j = mcp(PLAIN, "testtoken123", "draft_trip", {"run_on": "2026-12-20", "vehicle_id": vid, "distance_km": 80, "loads": [{"shipper_id": sid2, "weight_kg": 1200, "arrive": "9:00", "start": "9:25", "end": "9:50"}], "memo": "e2e の下書き"})
        check("窓口：下書き", (st, j.get("ok")), (200, True))
        pp.goto(PLAIN + "?p=drafts"); check("下書きが画面に", "e2e の下書き" in pp.inner_text("body"), True)
        pp.click("a.btn:has-text('運行にする')"); pp.click("button.btn:has-text('保存')")
        check("下書きから運行になった", "保存しました。" in pp.inner_text("body"), True)
        st, j = mcp(PLAIN, "testtoken123", "trips", {"month": "2026-12"}); last = max(j["result"]["trips"], key=lambda x: x["id"]); check("窓口：下書きからの運行（80km）", last["distance_km"], 80)
        check("窓口：荷待ち 25分", last["loads"][0]["waiting_min"], 25)
        pp.goto(PLAIN + "?p=logout"); check("ログアウト", pp.locator("h1").inner_text(), "ログイン")
        q.close()
    b.close()

print(f"\n確かめた数: {n[0]}  違い: {'・'.join(errors) if errors else 'なし'}")
sys.exit(1 if errors else 0)
