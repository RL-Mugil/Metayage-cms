from pathlib import Path
import re
from docx import Document
from docx.shared import Inches, Pt, RGBColor
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.enum.section import WD_SECTION
from docx.enum.table import WD_TABLE_ALIGNMENT, WD_CELL_VERTICAL_ALIGNMENT
from docx.oxml import OxmlElement
from docx.oxml.ns import qn

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'docs' / 'portal-business-rules-and-workflows.md'
OUTPUT = ROOT / 'docs' / 'portal-business-rules-and-workflows-review.docx'

def shade(cell, fill):
    tcPr = cell._tc.get_or_add_tcPr()
    shd = tcPr.find(qn('w:shd'))
    if shd is None:
        shd = OxmlElement('w:shd')
        tcPr.append(shd)
    shd.set(qn('w:fill'), fill)

def set_cell_text(cell, text, bold=False, color=None):
    cell.text = ''
    p = cell.paragraphs[0]
    p.paragraph_format.space_after = Pt(0)
    r = p.add_run(text)
    r.bold = bold
    r.font.size = Pt(8.5)
    if color:
        r.font.color.rgb = RGBColor(*color)
    cell.vertical_alignment = WD_CELL_VERTICAL_ALIGNMENT.CENTER

def set_cell_width(cell, width_inches):
    tcPr = cell._tc.get_or_add_tcPr()
    tcW = tcPr.find(qn('w:tcW'))
    if tcW is None:
        tcW = OxmlElement('w:tcW')
        tcPr.append(tcW)
    tcW.set(qn('w:w'), str(int(width_inches * 1440)))
    tcW.set(qn('w:type'), 'dxa')

def add_page_number(paragraph):
    run = paragraph.add_run()
    fldChar1 = OxmlElement('w:fldChar')
    fldChar1.set(qn('w:fldCharType'), 'begin')
    instrText = OxmlElement('w:instrText')
    instrText.set(qn('xml:space'), 'preserve')
    instrText.text = 'PAGE'
    fldChar2 = OxmlElement('w:fldChar')
    fldChar2.set(qn('w:fldCharType'), 'end')
    run._r.append(fldChar1)
    run._r.append(instrText)
    run._r.append(fldChar2)

def add_hyperlink_like(text, paragraph):
    # Markdown links are rendered as readable label plus URL in parentheses.
    def repl(m):
        return f'{m.group(1)} ({m.group(2)})'
    text = re.sub(r'\[([^\]]+)\]\(([^)]+)\)', repl, text)
    return text

def add_rich_text(paragraph, text, size=10):
    text = add_hyperlink_like(text, paragraph)
    parts = re.split(r'(`[^`]+`|\*\*[^*]+\*\*)', text)
    for part in parts:
        if not part:
            continue
        bold = part.startswith('**') and part.endswith('**')
        code = part.startswith('`') and part.endswith('`')
        value = part[2:-2] if bold else part[1:-1] if code else part
        run = paragraph.add_run(value)
        run.bold = bold
        run.font.name = 'Consolas' if code else 'Aptos'
        run.font.size = Pt(9 if code else size)
        if code:
            run.font.color.rgb = RGBColor(31, 78, 121)

def parse_table(lines, start):
    rows = []
    i = start
    while i < len(lines) and lines[i].strip().startswith('|'):
        raw = lines[i].strip().strip('|')
        cells = [c.strip() for c in raw.split('|')]
        if not all(re.fullmatch(r':?-{3,}:?', c) for c in cells):
            rows.append(cells)
        i += 1
    return rows, i

def add_table(doc, rows):
    if not rows:
        return
    cols = max(len(r) for r in rows)
    table = doc.add_table(rows=len(rows), cols=cols)
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    table.style = 'Table Grid'
    widths = [6.6 / cols] * cols
    for ri, row in enumerate(rows):
        for ci in range(cols):
            value = row[ci] if ci < len(row) else ''
            cell = table.cell(ri, ci)
            set_cell_width(cell, widths[ci])
            set_cell_text(cell, add_hyperlink_like(value, cell.paragraphs[0]), bold=(ri == 0), color=(255,255,255) if ri == 0 else None)
            if ri == 0:
                shade(cell, '1F4E78')
            elif ri % 2 == 0:
                shade(cell, 'EAF2F8')
    doc.add_paragraph().paragraph_format.space_after = Pt(2)

def add_toc(doc):
    p = doc.add_paragraph()
    p.style = doc.styles['Normal']
    run = p.add_run()
    fld_begin = OxmlElement('w:fldChar'); fld_begin.set(qn('w:fldCharType'), 'begin')
    instr = OxmlElement('w:instrText'); instr.set(qn('xml:space'), 'preserve'); instr.text = 'TOC \\o "1-3" \\h \\z \\u'
    fld_sep = OxmlElement('w:fldChar'); fld_sep.set(qn('w:fldCharType'), 'separate')
    text = OxmlElement('w:t'); text.text = 'Right-click this field in Word and choose Update Field to generate the table of contents.'
    fld_sep.append(text)
    fld_end = OxmlElement('w:fldChar'); fld_end.set(qn('w:fldCharType'), 'end')
    run._r.append(fld_begin); run._r.append(instr); run._r.append(fld_sep); run._r.append(fld_end)

def build():
    lines = SOURCE.read_text(encoding='utf-8').splitlines()
    doc = Document()
    sec = doc.sections[0]
    sec.top_margin = Inches(0.65); sec.bottom_margin = Inches(0.65)
    sec.left_margin = Inches(0.75); sec.right_margin = Inches(0.75)

    styles = doc.styles
    styles['Normal'].font.name = 'Aptos'; styles['Normal'].font.size = Pt(10)
    styles['Normal'].paragraph_format.space_after = Pt(5)
    for name, size, color in [('Title', 24, '1F4E78'), ('Heading 1', 16, '1F4E78'), ('Heading 2', 13, '2F75B5'), ('Heading 3', 11, '5B9BD5')]:
        s = styles[name]; s.font.name = 'Aptos Display'; s.font.size = Pt(size); s.font.bold = True; s.font.color.rgb = RGBColor.from_string(color)

    header = sec.header.paragraphs[0]
    header.text = 'IPFlow / MYPL-CMS  •  Portal Business Rules and Workflow Register'
    header.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    header.runs[0].font.size = Pt(8); header.runs[0].font.color.rgb = RGBColor(100,100,100)
    footer = sec.footer.paragraphs[0]
    footer.alignment = WD_ALIGN_PARAGRAPH.CENTER
    r = footer.add_run('Review baseline: 12 December 2026  •  Page '); r.font.size = Pt(8); r.font.color.rgb = RGBColor(100,100,100)
    add_page_number(footer)

    # Cover page
    p = doc.add_paragraph(); p.alignment = WD_ALIGN_PARAGRAPH.CENTER; p.paragraph_format.space_before = Pt(80)
    r = p.add_run('IPFlow / MYPL-CMS'); r.bold = True; r.font.size = Pt(28); r.font.color.rgb = RGBColor(31,78,121)
    p = doc.add_paragraph(); p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    r = p.add_run('Portal Business Rules and Workflow Register'); r.bold = True; r.font.size = Pt(20)
    p = doc.add_paragraph(); p.alignment = WD_ALIGN_PARAGRAPH.CENTER; p.paragraph_format.space_before = Pt(20)
    r = p.add_run('Comprehensive implementation review document'); r.font.size = Pt(12); r.font.color.rgb = RGBColor(89,89,89)
    p = doc.add_paragraph(); p.alignment = WD_ALIGN_PARAGRAPH.CENTER; p.paragraph_format.space_before = Pt(50)
    r = p.add_run('Review baseline: 12 December 2026'); r.font.size = Pt(11)
    doc.add_page_break()
    p = doc.add_paragraph(); p.style = 'Heading 1'; p.add_run('Table of contents')
    add_toc(doc)
    doc.add_page_break()

    i = 0
    in_code = False; code_lines = []
    while i < len(lines):
        line = lines[i]
        if line.strip().startswith('```'):
            if not in_code:
                in_code = True; code_lines = []
            else:
                p = doc.add_paragraph(); p.paragraph_format.left_indent = Inches(0.25); p.paragraph_format.space_after = Pt(6)
                for j, cl in enumerate(code_lines):
                    r = p.add_run(cl + ('\n' if j < len(code_lines)-1 else '')); r.font.name = 'Consolas'; r.font.size = Pt(8.5); r.font.color.rgb = RGBColor(31,78,121)
                in_code = False
            i += 1; continue
        if in_code:
            code_lines.append(line); i += 1; continue
        if not line.strip():
            i += 1; continue
        if line.startswith('|') and i + 1 < len(lines) and lines[i+1].strip().startswith('|'):
            rows, i = parse_table(lines, i); add_table(doc, rows); continue
        m = re.match(r'^(#{1,3})\s+(.+)$', line)
        if m:
            level = len(m.group(1)); p = doc.add_paragraph(style=f'Heading {level}'); add_rich_text(p, m.group(2), 12 if level == 1 else 10); i += 1; continue
        m = re.match(r'^\s*[-*]\s+(.+)$', line)
        if m:
            p = doc.add_paragraph(style='List Bullet'); add_rich_text(p, m.group(1), 9.5); i += 1; continue
        m = re.match(r'^\s*\d+\.\s+(.+)$', line)
        if m:
            p = doc.add_paragraph(style='List Number'); add_rich_text(p, m.group(1), 9.5); i += 1; continue
        if line.startswith('> '):
            p = doc.add_paragraph(); p.paragraph_format.left_indent = Inches(0.25); p.paragraph_format.right_indent = Inches(0.25); p.paragraph_format.space_after = Pt(5)
            add_rich_text(p, line[2:], 9.5); i += 1; continue
        p = doc.add_paragraph(); add_rich_text(p, line, 9.8); i += 1

    doc.core_properties.title = 'IPFlow / MYPL-CMS Portal Business Rules and Workflow Register'
    doc.core_properties.subject = 'Comprehensive portal workflow, deadline, country rule and renewal review'
    doc.core_properties.author = 'OpenAI Codex'
    doc.save(OUTPUT)
    print(OUTPUT)

if __name__ == '__main__':
    build()
