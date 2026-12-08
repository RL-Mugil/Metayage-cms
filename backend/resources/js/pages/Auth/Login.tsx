import { Head, useForm, Link, usePage } from "@inertiajs/react";
import { useEffect } from "react";
import { Lock, Mail, Loader2 } from "lucide-react";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { useTurnstile } from "@/hooks/use-turnstile";

export default function Login() {
  const { props } = usePage() as any;
  const turnstileSiteKey: string | null = props.turnstileSiteKey ?? null;
  const turnstile = useTurnstile(turnstileSiteKey);

  const { data, setData, post, processing, errors } = useForm({
    email: "",
    password: "",
    remember: false,
    "cf-turnstile-response": "",
  });

  useEffect(() => {
    setData("cf-turnstile-response", turnstile.token);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [turnstile.token]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    post("/login", {
      // A Turnstile token is single-use — a failed submit (wrong password, etc.) needs a
      // fresh one before the next attempt can pass server-side verification.
      onError: () => turnstile.reset(),
    });
  };

  const captchaPending = !turnstile.solved;

  return (
    <>
      <Head title="Sign In" />
      <div className="flex min-h-screen w-full items-center justify-center bg-[#09090b] px-4 relative overflow-hidden">
        <div className="absolute top-[-10%] left-[-10%] h-[500px] w-[500px] rounded-full bg-primary/10 blur-[120px] pointer-events-none" />
        <div className="absolute bottom-[-10%] right-[-10%] h-[500px] w-[500px] rounded-full bg-gold/10 blur-[120px] pointer-events-none" />

        <div className="w-full max-w-md space-y-6 z-10">
          <div className="text-center space-y-2">
            <div className="inline-flex h-16 w-16 items-center justify-center rounded-2xl shadow-lg shadow-primary/20 overflow-hidden">
              <img src="/favicon.png" alt="MyIPStrategy" className="h-16 w-16 object-cover rounded-2xl" />
            </div>
            <h1 className="text-3xl font-display font-semibold tracking-tight text-white mt-4">
              Welcome back to MyIPStrategy
            </h1>
            <p className="text-sm text-zinc-400">Enterprise IP Practice & Operations Platform</p>
          </div>

          <div className="rounded-2xl border border-zinc-800 bg-zinc-950/80 backdrop-blur-xl p-8 shadow-2xl">
            {typeof window !== "undefined" && new URLSearchParams(window.location.search).get("reason") === "idle" && (
              <p role="status" className="mb-4 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-600">
                You were signed out after 5 minutes of inactivity. Please sign in again.
              </p>
            )}
            <form id="login-form" onSubmit={handleSubmit} className="space-y-4">
              {errors.email && (
                <div className="rounded-lg bg-destructive/15 border border-destructive/30 p-3 text-xs text-destructive">
                  {errors.email}
                </div>
              )}

              <div className="space-y-1.5">
                <label htmlFor="email" className="text-xs font-medium text-zinc-300">Email Address</label>
                <div className="relative">
                  <Mail className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-500" />
                  <Input
                    id="email"
                    name="email"
                    autoComplete="email"
                    type="email"
                    required
                    placeholder="name@myipstrategy.com"
                    value={data.email}
                    onChange={(e) => setData("email", e.target.value)}
                    className="pl-10 bg-zinc-900 border-zinc-800 text-white focus-visible:ring-gold"
                  />
                </div>
              </div>

              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <label htmlFor="password" className="text-xs font-medium text-zinc-300">Password</label>
                  <Link href="/forgot-password" className="text-xs text-gold hover:underline">Forgot?</Link>
                </div>
                <div className="relative">
                  <Lock className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-500" />
                  <Input
                    id="password"
                    name="password"
                    autoComplete="current-password"
                    type="password"
                    required
                    placeholder="••••••••"
                    value={data.password}
                    onChange={(e) => setData("password", e.target.value)}
                    className="pl-10 bg-zinc-900 border-zinc-800 text-white focus-visible:ring-gold"
                  />
                </div>
              </div>

              {turnstileSiteKey && (
                <div className="flex justify-center pt-1">
                  <div ref={turnstile.containerRef} />
                </div>
              )}

              <Button
                type="submit"
                disabled={processing || captchaPending}
                className="w-full bg-gradient-to-r from-primary to-gold text-primary-foreground font-medium py-6 rounded-lg transition-transform active:scale-[0.98]"
              >
                {processing ? <Loader2 className="h-4 w-4 animate-spin" /> : captchaPending ? "Verifying…" : "Sign In to Workspace"}
              </Button>
            </form>
          </div>
        </div>
      </div>
    </>
  );
}
