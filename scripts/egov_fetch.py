#!/usr/bin/env python3
"""e-Gov 法令API v2 から法令の全文（XML 入りの JSON）を取って outputs/egov/<法令ID>.json に置く。
  /usr/bin/python3 scripts/egov_fetch.py [法令ID ...]   （省くと kco2report が使う法令を全部）"""
import pathlib
import sys
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT = ROOT / "outputs" / "egov"
LAWS = {
    "417AC0000000085": "物資の流通の効率化に関する法律",
    "417CO0000000298": "物資の流通の効率化に関する法律施行令",
    "417M60000E00001": "物資の流通の効率化に関する法律施行規則",
    "507M60001FCA010": "物資の流通の効率化に関する法律の規定に基づく荷主に係る届出等に関する命令",
    "354AC0000000049": "エネルギーの使用の合理化及び非化石エネルギーへの転換等に関する法律",
    "354CO0000000267": "エネルギーの使用の合理化及び非化石エネルギーへの転換等に関する法律施行令",
    "354M50000400074": "エネルギーの使用の合理化及び非化石エネルギーへの転換等に関する法律施行規則",
    "418M60001400003": "特定排出者の事業活動に伴う温室効果ガスの排出量の算定に関する省令",
}
UA = {"User-Agent": "kco2report-verify/0.1"}


def fetch(law_id):
    OUT.mkdir(parents=True, exist_ok=True)
    req = urllib.request.Request(f"https://laws.e-gov.go.jp/api/2/law_data/{law_id}?law_full_text_format=xml&response_format=json", headers=UA)
    (OUT / f"{law_id}.json").write_bytes(urllib.request.urlopen(req, timeout=90).read())


if __name__ == "__main__":
    for i in sys.argv[1:] or LAWS:
        fetch(i)
        print(i, LAWS.get(i, ""))
