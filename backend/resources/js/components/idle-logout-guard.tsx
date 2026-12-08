import { useCallback, useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useIsFetching, useIsMutating, useQueryClient } from "@tanstack/react-query";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { getCsrfToken } from "@/lib/api-client";

/** Keep in step with SESSION_IDLE_MINUTES on the server (the server is the authority; this only logs out sooner and cleaner). */
const IDLE_MS = 5 * 60_000;
const WARN_MS = 30_000;
const PING_EVERY_MS = 60_000;
const TICK_MS = 5_000;
/** One shared clock for all tabs. Holds only a timestamp, never data. */
const KEY = "ipflow:last-activity";
const EVENTS = ["mousemove", "mousedown", "keydown", "scroll", "touchstart", "wheel"] as const;

function readLast(): number {
  try { return Number(window.localStorage.getItem(KEY)) || Date.now(); } catch { return Date.now(); }
}

/**
 * Logs the user out after 5 minutes without activity: warns for the last 30 seconds, then ends the session, clears
 * every in-memory cache and sends them to the login page. Running fetches/saves count as activity so work isn't cut off.
 */
export function IdleLogoutGuard() {
  const queryClient = useQueryClient();
  const busy = useIsFetching() + useIsMutating();
  const busyRef = useRef(0);
  const lastRef = useRef(readLast());
  const lastPingRef = useRef(Date.now());
  const loggingOut = useRef(false);
  const [secondsLeft, setSecondsLeft] = useState<number | null>(null);
  busyRef.current = busy;

  const touch = useCallback(() => {
    const now = Date.now();
    lastRef.current = now;
    try { window.localStorage.setItem(KEY, String(now)); } catch { /* storage unavailable: this tab still tracks itself */ }
    // Tell the server the user is still here, at most once a minute, so its own idle clock agrees with ours.
    if (now - lastPingRef.current >= PING_EVERY_MS) {
      lastPingRef.current = now;
      void fetch("/api/session/ping", {
        method: "POST", credentials: "same-origin", keepalive: true,
        headers: { Accept: "application/json", "X-XSRF-TOKEN": getCsrfToken() },
      }).then((r) => { if (r.status === 401) endSession(); }).catch(() => undefined);
    }
  }, []);

  const endSession = useCallback(() => {
    if (loggingOut.current) return;
    loggingOut.current = true;
    queryClient.clear();
    try { window.localStorage.removeItem(KEY); } catch { /* ignore */ }
    const go = () => window.location.assign("/login?reason=idle");
    router.post("/logout", {}, { onFinish: go, onError: go });
    window.setTimeout(go, 4000); // never leave a signed-in screen up if the logout request hangs
  }, [queryClient]);

  useEffect(() => {
    let lastMove = 0;
    const onActivity = () => {
      const now = Date.now();
      if (now - lastMove < 1000) return; // throttle noisy events
      lastMove = now;
      if (Date.now() - lastRef.current >= IDLE_MS - WARN_MS) return; // in the warning window only the button counts
      touch();
    };
    const onStorage = (e: StorageEvent) => {
      if (e.key === KEY && e.newValue) lastRef.current = Number(e.newValue) || lastRef.current;
      if (e.key === KEY && e.newValue === null && !loggingOut.current) endSession(); // another tab logged out
    };
    EVENTS.forEach((ev) => window.addEventListener(ev, onActivity, { passive: true }));
    window.addEventListener("storage", onStorage);

    const timer = window.setInterval(() => {
      if (busyRef.current > 0) { lastRef.current = Date.now(); return; }
      const idle = Date.now() - lastRef.current;
      if (idle >= IDLE_MS) { endSession(); return; }
      setSecondsLeft(idle >= IDLE_MS - WARN_MS ? Math.ceil((IDLE_MS - idle) / 1000) : null);
    }, TICK_MS);

    return () => {
      EVENTS.forEach((ev) => window.removeEventListener(ev, onActivity));
      window.removeEventListener("storage", onStorage);
      window.clearInterval(timer);
    };
  }, [touch, endSession]);

  return (
    <Dialog open={secondsLeft !== null} onOpenChange={() => undefined}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Still there?</DialogTitle>
          <DialogDescription>
            For security you will be signed out after 5 minutes of inactivity. Unsaved changes on this page will be lost.
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={endSession}>Sign out now</Button>
          <Button onClick={() => { touch(); setSecondsLeft(null); }}>Stay signed in</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
