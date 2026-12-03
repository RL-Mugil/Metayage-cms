import { getCsrfToken } from "@/lib/api-client";

export type AiProvider = "claude" | "groq";

export type AiEvent =
  | { type: "token"; text: string }
  | { type: "tool"; name: string }
  | { type: "done"; tools: string[]; provider: AiProvider };

/** Thrown for any failure; retryAfter is set when the server asked the user to wait (429). */
export class AiStreamError extends Error {
  constructor(message: string, public retryAfter?: number, public code?: string) {
    super(message);
  }
}

/**
 * Ask the assistant and read the answer as it is written (Server-Sent Events over fetch).
 * Resolves when the answer is complete; abort the signal to stop it.
 */
export async function streamAI(
  body: { query: string; provider: AiProvider; history: { role: "user" | "assistant"; content: string }[] },
  onEvent: (e: AiEvent) => void,
  signal?: AbortSignal,
): Promise<void> {
  const res = await fetch("/api/ai/stream", {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "text/event-stream", "X-XSRF-TOKEN": getCsrfToken() },
    credentials: "same-origin",
    body: JSON.stringify(body),
    signal,
  });
  if (!res.ok || !res.body) {
    const err = await res.json().catch(() => ({} as { message?: string; retry_after?: number }));
    if (res.status === 401) throw new AiStreamError("Your session has expired. Please sign in again.", undefined, "auth");
    throw new AiStreamError(err.message || "The assistant could not answer. Please try again.", err.retry_after ?? (Number(res.headers.get("Retry-After")) || undefined), String(res.status));
  }

  const reader = res.body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";
  for (;;) {
    const { value, done } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, "\n");
    let pos: number;
    while ((pos = buffer.indexOf("\n\n")) !== -1) {
      const block = buffer.slice(0, pos);
      buffer = buffer.slice(pos + 2);
      let event = "message";
      const data: string[] = [];
      for (const line of block.split("\n")) {
        if (line.startsWith("event:")) event = line.slice(6).trim();
        else if (line.startsWith("data:")) data.push(line.slice(5).trimStart());
      }
      if (!data.length) continue;
      let payload: Record<string, unknown>;
      try { payload = JSON.parse(data.join("\n")); } catch { continue; }
      if (event === "token") onEvent({ type: "token", text: String(payload.t ?? "") });
      else if (event === "tool") onEvent({ type: "tool", name: String(payload.name ?? "") });
      else if (event === "done") onEvent({ type: "done", tools: (payload.tools as string[]) ?? [], provider: payload.provider as AiProvider });
      else if (event === "error") throw new AiStreamError(String(payload.message ?? "The assistant could not answer."), Number(payload.retry_after) || undefined, String(payload.code ?? ""));
    }
  }
}
