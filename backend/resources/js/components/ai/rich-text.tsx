import { Fragment, type ReactNode } from "react";

/** Only links to this portal become clickable (e.g. report download links). */
const safeHref = (url: string) => { try { const u = new URL(url); return u.protocol === "https:" && u.host === window.location.host ? u.href : null; } catch { return null; } };

/** Inline **bold**, `code` and [links](https://…), as React nodes (no HTML injection). */
function inline(text: string): ReactNode[] {
  return text.split(/(\*\*[^*]+\*\*|`[^`]+`|\[[^\]]+\]\(https?:\/\/[^)\s]+\)|https?:\/\/[^\s)]+)/g).filter(Boolean).map((part, i) => {
    if (part.startsWith("**") && part.endsWith("**")) return <strong key={i}>{part.slice(2, -2)}</strong>;
    if (part.startsWith("`") && part.endsWith("`")) return <code key={i} className="rounded bg-background/60 px-1 font-mono text-[12px]">{part.slice(1, -1)}</code>;
    const md = /^\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)$/.exec(part);
    const href = md ? safeHref(md[2]) : /^https?:\/\//.test(part) ? safeHref(part) : null;
    if (href) return <a key={i} href={href} className="font-medium text-gold underline underline-offset-2" rel="noopener noreferrer">{md ? md[1] : "Download"}</a>;
    return <Fragment key={i}>{md ? md[1] : part}</Fragment>;
  });
}

/** A small, safe renderer for the assistant's markdown: headings, bullets, numbered lists, pipe tables, paragraphs. */
export function RichText({ text }: { text: string }) {
  const lines = text.replace(/\r/g, "").split("\n");
  const out: ReactNode[] = [];
  let i = 0;
  while (i < lines.length) {
    const line = lines[i];
    if (/^\s*\|.*\|\s*$/.test(line)) {
      const rows: string[][] = [];
      while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) {
        if (!/^\s*\|[\s:|-]+\|\s*$/.test(lines[i])) rows.push(lines[i].trim().slice(1, -1).split("|").map((c) => c.trim()));
        i++;
      }
      const [head, ...body] = rows;
      out.push(
        <div key={`t${i}`} className="my-2 overflow-x-auto rounded-lg border border-border">
          <table className="w-full text-xs">
            {head && <thead className="bg-background/50"><tr>{head.map((c, k) => <th key={k} className="px-2.5 py-1.5 text-left font-semibold whitespace-nowrap">{inline(c)}</th>)}</tr></thead>}
            <tbody>{body.map((r, ri) => <tr key={ri} className="border-t border-border">{r.map((c, k) => <td key={k} className="px-2.5 py-1.5 align-top">{inline(c)}</td>)}</tr>)}</tbody>
          </table>
        </div>,
      );
      continue;
    }
    if (/^\s*([-*•]|\d+[.)])\s+/.test(line)) {
      const ordered = /^\s*\d+[.)]/.test(line);
      const items: string[] = [];
      while (i < lines.length && /^\s*([-*•]|\d+[.)])\s+/.test(lines[i])) {
        items.push(lines[i].replace(/^\s*([-*•]|\d+[.)])\s+/, ""));
        i++;
      }
      const List = ordered ? "ol" : "ul";
      out.push(<List key={`l${i}`} className={`my-1.5 space-y-0.5 pl-5 ${ordered ? "list-decimal" : "list-disc"}`}>{items.map((it, k) => <li key={k}>{inline(it)}</li>)}</List>);
      continue;
    }
    const h = /^\s*#{1,4}\s+(.*)$/.exec(line);
    if (h) {
      out.push(<div key={`h${i}`} className="mt-2 mb-1 font-semibold">{inline(h[1])}</div>);
    } else if (line.trim() !== "") {
      out.push(<p key={`p${i}`} className="my-1">{inline(line)}</p>);
    }
    i++;
  }
  return <>{out}</>;
}
