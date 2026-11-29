import { useMemo, useRef, useState } from "react";
import { useAction, useLoad } from "../../api/hooks";
import { iniRange, listPhpIniSettings, parsePhpIni, phpIniText, setPhpIni } from "../../api/php";
import type { Website } from "../../api/types";
import { Card, Field, FormError } from "../../components/ui";

/**
 * The php.ini editor of a PHP website. The panel and the agent check each value with the same
 * table (schema/input-rules.json). The card shows the error of each line, and lists the settings
 * that a website can change.
 */
export function PhpIniCard({ website }: { website: Website }) {
  const [text, setText] = useState(() => phpIniText(website.runtime.phpIni));
  const [local, setLocal] = useState<{ line: number; message: string }[]>([]);
  const settings = useLoad(listPhpIniSettings, []);
  const save = useAction(setPhpIni);
  const area = useRef<HTMLTextAreaElement>(null);
  const parsed = useMemo(() => parsePhpIni(text), [text]);
  const memory = website.limits.memoryBytes;

  // The errors of the API have the key "phpIni.KEY". The card shows each with its line.
  const fields = Object.entries(save.error?.fields ?? {}).filter(([k]) => k.startsWith("phpIni."));
  const errors = local.length > 0 ? local : fields.map(([k, message]) => {
    const key = k.slice("phpIni.".length);
    return { line: parsed.lines[key] ?? 0, key, message };
  }).sort((a, b) => a.line - b.line);

  function add(key: string, example: string) {
    if (key in parsed.lines) return;
    setText((t) => `${t.trimEnd()}${t.trim() ? "\n" : ""}${key} = ${example}`);
    area.current?.focus();
  }

  return (
    <Card title="php.ini">
      <form className="card-body" noValidate onSubmit={(e) => {
        e.preventDefault();
        const p = parsePhpIni(text);
        setLocal(p.errors);
        save.clear();
        if (p.errors.length === 0) void save.run(website.id, p.values);
      }}>
        <FormError error={save.error} shown={fields.map(([k]) => k)} />
        <Field label="php.ini values" hint="One setting on each line, for example memory_limit = 256M. A line that starts with ; is a comment." error={errors.length > 0 ? (errors.length === 1 ? "1 line has an error." : `${errors.length} lines have an error.`) : undefined}>
          {(p) => <textarea {...p} ref={area} className="textarea" value={text} onChange={(e) => { setText(e.target.value); setLocal([]); }} rows={8} spellCheck={false} autoCapitalize="none" />}
        </Field>
        {errors.length > 0 && (
          <ul aria-label="Errors" style={{ margin: "8px 0 0", paddingLeft: 18, color: "var(--danger)", fontSize: 14 }}>
            {errors.map((e) => (
              <li key={`${e.line}-${e.message}`}>{e.line > 0 ? `Line ${e.line}: ` : ""}{e.message}</li>
            ))}
          </ul>
        )}
        <button type="submit" className="btn btn-primary" style={{ marginTop: 14 }} disabled={save.busy}>{save.busy ? "Saving…" : "Save php.ini"}</button>
        {settings.data && (
          <details style={{ marginTop: 16 }}>
            <summary>Settings that you can change ({settings.data.length})</summary>
            <ul aria-label="Settings" style={{ listStyle: "none", padding: 0, margin: "8px 0 0" }}>
              {settings.data.map((s) => (
                <li key={s.key} style={{ display: "flex", alignItems: "flex-start", justifyContent: "space-between", gap: 12, padding: "8px 0", borderBottom: "1px solid var(--border)" }}>
                  <span style={{ minWidth: 0 }}>
                    <code>{s.key}</code> <span className="muted" style={{ fontSize: 13.5 }}>{iniRange(s, memory)}</span>
                    <span className="hint" style={{ display: "block", marginTop: 2 }}>{s.description}</span>
                  </span>
                  <button type="button" className="btn btn-sm" disabled={s.key in parsed.lines} onClick={() => add(s.key, s.example)} aria-label={`Add ${s.key}`}>
                    {s.key in parsed.lines ? "Added" : "Add"}
                  </button>
                </li>
              ))}
            </ul>
          </details>
        )}
      </form>
    </Card>
  );
}
