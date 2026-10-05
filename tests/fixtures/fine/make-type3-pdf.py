# LF-100447 — gera tests/fixtures/fine/type3-no-tounicode.pdf:
#   python3 tests/fixtures/fine/make-type3-pdf.py tests/fixtures/fine/type3-no-tounicode.pdf
#
# Uma página com uma fonte Type 3 sem ToUnicode, como os PDFs impressos pelo
# PDFCreator/Ghostscript 9.10: cada glifo é desenhado com a Helvetica dentro do
# CharProc, mas o código no conteúdo é uma letra arbitrária (por ordem de
# primeira utilização), por isso a página lê-se bem e o pdftotext devolve
# palavras de letras trocadas. Texto sintético, sem dados de clientes.
import sys
lines = sys.argv[2:] or [
    "FICHA DE INFORMACAO NORMALIZADA EUROPEIA (FINE)",
    "1. Mutuante: Banco Exemplo, S.A.",
    "A presente ficha contem as condicoes do emprestimo para a aquisicao de",
    "habitacao propria e permanente, de acordo com a proposta que pode ser",
    "aceite pelo cliente durante o prazo de validade indicado.",
    "3. Montante do emprestimo: 150000,00 EUR   Prazo: 360 meses",
    "4. Taxa de juro: TAN 3,250 %  Spread 1,000 %  Indexante Euribor a 6 meses",
    "6. Prestacao mensal no periodo inicial: 652,10 EUR",
    "8. Seguro multirriscos: 210,00 EUR por ano, exigido pelo mutuante.",
    "9. O consumidor pode reembolsar antecipadamente o emprestimo, total ou",
    "parcialmente, com a antecedencia prevista na lei e sem outros encargos.",
]
out = sys.argv[1]
codes = {}
# Códigos por ordem de primeira utilização, a começar em «H» e só letras —
# como o Ghostscript faz, o pdftotext devolve palavras de letras trocadas.
pool = [c for c in range(72, 91)] + [c for c in range(97, 123)] + [c for c in range(65, 72)] + list(range(48, 58)) + [33, 35, 36, 37, 38, 42, 43, 45, 47, 58, 59, 60, 61, 62, 63, 64]
seen = []
for l in lines:
    for c in l:
        if c not in seen: seen.append(c)
for c in seen:
    if c == ' ':
        codes[c] = 32; continue
    codes[c] = pool.pop(0)
objs = []
def add(s): objs.append(s); return len(objs)
helv = add("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>")
procs = {}
for c, code in codes.items():
    if c == ' ':
        body = "556 0 d0"
    else:
        esc = c.replace('\\','\\\\').replace('(','\\(').replace(')','\\)')
        body = f"600 0 d0 BT /H 1000 Tf 0 0 Td ({esc}) Tj ET"
    procs[c] = add(f"<< /Length {len(body)} >>\nstream\n{body}\nendstream")
diffs = " ".join(f"{code} /g{code}" for c, code in sorted(codes.items(), key=lambda x: x[1]))
charprocs = " ".join(f"/g{code} {procs[c]} 0 R" for c, code in codes.items())
first, last = min(codes.values()), max(codes.values())
widths = " ".join("600" for _ in range(first, last+1))
t3 = add(f"<< /Type /Font /Subtype /Type3 /FontBBox [0 0 1000 1000] /FontMatrix [0.001 0 0 0.001 0 0] /CharProcs << {charprocs} >> /Encoding << /Type /Encoding /Differences [{diffs}] >> /FirstChar {first} /LastChar {last} /Widths [{widths}] /Resources << /Font << /H {helv} 0 R >> >> >>")
content = "BT /T3 11 Tf 50 780 Td 14 TL\n"
for l in lines:
    s = "".join(chr(codes[c]) for c in l).replace('\\','\\\\').replace('(','\\(').replace(')','\\)')
    content += f"({s}) Tj T*\n"
content += "ET"
cs = add(f"<< /Length {len(content)} >>\nstream\n{content}\nendstream")
pages_id = len(objs) + 2
page = add(f"<< /Type /Page /Parent {pages_id} 0 R /MediaBox [0 0 595 842] /Contents {cs} 0 R /Resources << /Font << /T3 {t3} 0 R >> >> >>")
pages = add(f"<< /Type /Pages /Kids [{page} 0 R] /Count 1 >>")
cat = add(f"<< /Type /Catalog /Pages {pages} 0 R >>")
pdf = b"%PDF-1.4\n"
offs = []
for i, o in enumerate(objs, 1):
    offs.append(len(pdf)); pdf += f"{i} 0 obj\n{o}\nendobj\n".encode('latin-1')
xref = len(pdf)
pdf += f"xref\n0 {len(objs)+1}\n0000000000 65535 f \n".encode()
for o in offs: pdf += f"{o:010d} 00000 n \n".encode()
pdf += f"trailer\n<< /Size {len(objs)+1} /Root {cat} 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()
open(out,'wb').write(pdf)
