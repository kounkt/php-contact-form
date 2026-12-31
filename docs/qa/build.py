"""cases.json と2回の結果から、画面で読む報告書（HTML）と Excel を作る。
使い方: python3 docs/qa/build.py <HTML を置くフォルダ>"""
import html, json, shutil, sys
from collections import Counter
from pathlib import Path
from openpyxl import Workbook
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.utils import get_column_letter

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from content import BUGS, FLOW, IMPROVE, JUDGE, NEXT, PLAN, QUESTIONS, RISK, SPEC

cases = json.loads((HERE / "../../tests/qa/cases.json").read_text(encoding="utf-8"))
one, two = (json.loads((HERE / f"results-{n}.json").read_text(encoding="utf-8")) for n in (1, 2))
r1, r2 = ({r["id"]: r for r in d["results"]} for d in (one, two))
assert set(r1) == set(r2) == {c["id"] for c in cases}
n = len(cases)
import re
known = {c["id"] for c in cases}
for text in [q[4] for q in QUESTIONS] + [f[4] for f in FLOW] + [s[1] for s in SPEC] + [b["cases"] for b in BUGS]:
    assert set(re.findall(r"[A-D]\d\d", text)) <= known, text   # 表に書いた番号が、実際に在るか
c1, c2 = Counter(r["result"] for r in r1.values()), Counter(r["result"] for r in r2.values())
high = [c for c in cases if c["pri"] == "高"]
env = f"PHP {two['meta']['php']}・SQLite・{two['meta']['browser'].rsplit('.', 3)[0]}・画面の幅 1000px と 375px"
PLAN = [(k, v or env) for k, v in PLAN]
tech = Counter(c["tech"] for c in cases)
tech_note = {"境界値": "上限や下限ちょうどと、1つ外れた所を試す", "同値分割": "同じ扱いになる入力から、代表を1つ選ぶ", "状態遷移": "画面の行き来を表にし、1行ずつ通す", "エラー推測": "起きやすい失敗と、悪用される使い方から考える", "ユースケース": "使う人の動きをそのまま通す", "環境・互換": "使う環境を変えても、同じ結果になるかを見る"}
REPO = "https://github.com/kounkt/php-contact-form"
e = html.escape

# ---- HTML
def table(head, rows, cls=""):
    h = "".join(f"<th scope=col>{e(x)}</th>" for x in head)
    b = "".join("<tr>" + "".join(f'<td data-l="{e(l)}">{x}</td>' for l, x in zip(head, r)) + "</tr>" for r in rows)
    return f'<table class="{cls}"><thead><tr>{h}</tr></thead><tbody>{b}</tbody></table>'
mark = lambda r: f'<span class="{"ok" if r == "合格" else "ng"}">{"○" if r == "合格" else "×"} {e(r)}</span>'
def case_row(c):
    a, b = r1[c["id"]], r2[c["id"]]
    bad = a["result"] != "合格"
    act = (f'<span class="was">直す前：{e(a["actual"])}</span>直した後：' if bad else "") + e(b["actual"])
    cells = [("番号", c["id"]), ("機能と観点", f'<b>{e(c["func"])}</b>{e(c["view"])}'), ("前提と操作", f'<i>{e(c["pre"])}</i>{e(c["step"])}'), ("期待する結果", e(c["expect"])), ("実際の結果", act), ("優先度", c["pri"]), ("直す前", mark(a["result"])), ("直した後", mark(b["result"]))]
    return f'<tr id="{c["id"]}" data-bad="{int(bad)}" data-high="{int(c["pri"] == "高")}">' + "".join(f'<td data-l="{l}">{x}</td>' for l, x in cells) + "</tr>"
bug_html = ""
for i, b in enumerate(BUGS):
    pics = '<div class="pics"><figure><img src="a06-before.webp" width="760" height="670" alt="直す前。名前が空に見えるのに確認の画面へ進んでいる" loading="lazy"><figcaption>直す前：名前が空のまま、確認へ進んだ</figcaption></figure><figure><img src="a06-after.webp" width="760" height="670" alt="直した後。お名前の欄に赤い理由が出ている" loading="lazy"><figcaption>直した後：名前の欄に理由が出る</figcaption></figure></div>' if i == 0 else ""
    bug_html += f'<article class="bug"><h3>{e(b["id"])}　{e(b["title"])}</h3><p class="meta">重さ：{b["level"]}　ケース：{b["cases"]}　状態：<span class="ok">○ 直して、再試験に合格</span></p>{pics}<dl><dt>起こし方</dt><dd><ol>{"".join(f"<li>{e(s)}</li>" for s in b["steps"])}</ol></dd><dt>期待</dt><dd>{e(b["expect"])}</dd><dt>実際</dt><dd class="ngt">{e(b["actual"])}</dd><dt>困る事</dt><dd>{e(b["effect"])}</dd><dt>原因</dt><dd>{e(b["cause"])}</dd><dt>直し方</dt><dd>{e(b["fix"])}</dd></dl></article>'
flow = (HERE / "flow.svg").read_text(encoding="utf-8")
page = (HERE / "page.html").read_text(encoding="utf-8")
for k, v in {
    "N": str(n), "P1": str(c1["合格"]), "F1": str(c1["不合格"]), "P2": str(c2["合格"]), "HIGH": str(len(high)), "BUGN": str(len(BUGS)),
    "PLAN": "<dl class=plan>" + "".join(f"<dt>{e(k)}</dt><dd>{e(v)}</dd>" for k, v in PLAN) + "</dl>",
    "QUESTIONS": table(["番号", "質問", "書かれていない所", "決めた事", "ケース"], [[a, f"<b>{e(b)}</b>", e(c), e(d), k] for a, b, c, d, k in QUESTIONS], "stack"),
    "TECH": table(["考え方", "この題材での使い方", "件数"], [[f"<b>{t}</b>", tech_note[t], str(k)] for t, k in tech.most_common()], "stack tech"),
    "FLOW": flow, "FLOWT": table(["番号", "今の画面", "出来事", "次の画面", "ケース"], [[e(x) for x in f] for f in FLOW], "stack"),
    "SPEC": table(["説明書に書いてある動き", "ケース"], [[e(x) for x in s] for s in SPEC], "stack"),
    "IMPROVE": "".join(f"<li><b>{e(a)}</b><br>{e(b)}</li>" for a, b in IMPROVE), "RISK": "".join(f"<li>{e(x)}</li>" for x in RISK), "JUDGE": e(JUDGE), "NOTDONE": e(dict(PLAN)["範囲の外"]), "CASES": "".join(case_row(c) for c in cases), "BUGS": bug_html, "NEXT": "".join(f"<li>{e(x)}</li>" for x in NEXT),
    "RUN1": f'{REPO}/actions/runs/{one["meta"]["run"]}', "RUN2": f'{REPO}/actions/runs/{two["meta"]["run"]}', "REPO": REPO,
}.items():
    page = page.replace("{{" + k + "}}", v)
assert "{{" not in page

# ---- Excel
wb = Workbook(); thin = Side(style="thin", color="C9D0D8"); box = Border(thin, thin, thin, thin)
F = "游ゴシック"; HEAD = PatternFill("solid", fgColor="1F3A5F"); RED = PatternFill("solid", fgColor="FBE3E1"); GRN = PatternFill("solid", fgColor="E3F2E9")
def sheet(name, title, head, rows, widths, first=False, color=()):
    ws = wb.active if first else wb.create_sheet()
    ws.title = name; ws["A1"] = title; ws["A1"].font = Font(name=F, size=14, bold=True); ws.row_dimensions[1].height = 26
    for j, h in enumerate(head, 1):
        c = ws.cell(3, j, h); c.font = Font(name=F, bold=True, color="FFFFFF"); c.fill = HEAD; c.border = box; c.alignment = Alignment(vertical="center", horizontal="center")
    for i, r in enumerate(rows, 4):
        lines = 1
        for j, x in enumerate(r, 1):
            c = ws.cell(i, j); c.value = x
            if isinstance(x, str): c.data_type = "s"   # 「=1+1」を式にしない
            c.font = Font(name=F, size=10); c.border = box; c.alignment = Alignment(wrap_text=True, vertical="top")
            lines = max(lines, sum(-(-sum(2 if ord(k) > 255 else 1 for k in p) // max(1, int(widths[j - 1] - 2))) or 1 for p in str(x).split("\n")))
            if head[j - 1] in color: c.fill = GRN if x == "合格" else RED; c.alignment = Alignment(horizontal="center", vertical="top")
        ws.row_dimensions[i].height = 16 * lines + 4
    for j, w in enumerate(widths, 1): ws.column_dimensions[get_column_letter(j)].width = w
    ws.freeze_panes = "A4"; ws.sheet_view.showGridLines = False
    ws.page_setup.orientation = "landscape"; ws.page_setup.paperSize = 9; ws.page_setup.fitToWidth = 1; ws.page_setup.fitToHeight = 0; ws.sheet_properties.pageSetUpPr.fitToPage = True; ws.print_title_rows = "3:3"
    if len(rows) > 9: ws.auto_filter.ref = f"A3:{get_column_letter(len(head))}{len(rows) + 3}"
    return ws
sheet("報告書", "テスト報告書：お問い合わせフォーム", ["項目", "内容"], [
    ["結論", f"{n}件を試し、不具合を{len(BUGS)}つ見つけた。直して全件を再試験し、{c2['合格']}件すべて合格"],
    ["直す前", f"合格 {c1['合格']}件・不合格 {c1['不合格']}件（コミット {one['meta']['commit'][:7]}）"], ["直した後", f"合格 {c2['合格']}件・不合格 {c2['不合格']}件（コミット {two['meta']['commit'][:7]}）"],
    ["優先度「高」", f"{len(high)}件すべて合格"], ["出してよいか", JUDGE], ["残る心配", "\n".join(f"{i}. {x}" for i, x in enumerate(RISK, 1))], ["確かめていない事", dict(PLAN)["範囲の外"]],
    ["改善の案", "\n".join(f"{i}. {a}（{b}）" for i, (a, b) in enumerate(IMPROVE, 1))], ["次にする事", "\n".join(f"{i}. {x}" for i, x in enumerate(NEXT, 1))],
    ["記録", f"直す前 {REPO}/actions/runs/{one['meta']['run']}\n直した後 {REPO}/actions/runs/{two['meta']['run']}"]], [22, 100], True)
sheet("計画書", "テスト計画書", ["項目", "内容"], PLAN, [18, 104])
sheet("質問の表", "書かれていない動きへの質問（見本なので、答えは当社で決めた物）", ["番号", "質問", "書かれていない所", "決めた事", "ケース"], QUESTIONS, [8, 44, 44, 34, 14])
sheet("仕様との対応", "説明書に書いてある動きと、確かめるケース", ["説明書に書いてある動き", "ケース"], SPEC, [70, 26])
sheet("状態遷移表", "画面の行き来（×は、起きてはいけない移り方）", ["番号", "今の画面", "出来事", "次の画面", "ケース"], FLOW, [8, 14, 40, 26, 22])
sheet("テストの考え方", "テストの考え方と件数", ["考え方", "この題材での使い方", "件数"], [[t, tech_note[t], k] for t, k in tech.most_common()], [22, 60, 10])
sheet("テストケース", f"テストケース {n}件と結果", ["番号", "機能", "観点", "考え方", "前提", "操作", "期待する結果", "優先度", "直す前の結果", "直す前", "直した後の結果", "直した後"],
    [[c["id"], c["func"], c["view"], c["tech"], c["pre"], c["step"], c["expect"], c["pri"], r1[c["id"]]["actual"], r1[c["id"]]["result"], r2[c["id"]]["actual"], r2[c["id"]]["result"]] for c in cases],
    [7, 16, 18, 14, 20, 30, 32, 8, 32, 9, 32, 9], color=("直す前", "直した後"))
sheet("不具合の票", "不具合の票", ["番号", "題", "重さ", "ケース", "起こし方", "期待", "実際", "困る事", "原因", "直し方", "状態"],
    [[b["id"], b["title"], b["level"], b["cases"], "\n".join(f"{i}. {s}" for i, s in enumerate(b["steps"], 1)), b["expect"], b["actual"], b["effect"], b["cause"], b["fix"], "直して再試験に合格"] for b in BUGS], [9, 22, 7, 10, 32, 22, 22, 28, 26, 30, 14])
wb.save(HERE / "test-documents.xlsx")

if len(sys.argv) > 1:
    out = Path(sys.argv[1]); out.mkdir(parents=True, exist_ok=True)
    (out / "index.html").write_text(page, encoding="utf-8")
    for f in ("a06-before.webp", "a06-after.webp", "test-documents.xlsx"): shutil.copy(HERE / f, out / f)
print(n, dict(c1), dict(c2), dict(tech))
