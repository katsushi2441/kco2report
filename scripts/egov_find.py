#!/usr/bin/env python3
"""法令の全文から言葉を探す（附則・様式の題名も）。調べもの用: python3 scripts/egov_find.py outputs/egov/<ID>.json 言葉 [--styles]"""
import sys
sys.path.insert(0, __import__("os").path.dirname(__file__))
from egov_text import load, txt
d, root = load(sys.argv[1])
if "--styles" in sys.argv:
    for s in root.iter():
        if s.tag in ("AppdxStyle", "AppdxFormat", "AppdxTable"):
            t = s.find("./*")
            print(s.tag, txt(t)[:120] if t is not None else "")
    sys.exit()
w = sys.argv[2]
for sp in root.iter("SupplProvision"):
    for a in sp.iter():
        if a.tag in ("Article", "Paragraph") and w in txt(a):
            print("[附則", sp.get("AmendLawNum", "本則の附則"), "]", txt(a)[:600]); print()
            break
