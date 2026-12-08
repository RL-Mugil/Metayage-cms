import { useEffect, useState } from "react"
import { toast } from "sonner"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { api, type NotificationChannelChoice, type NotificationChannelPrefs, type QuietHours } from "@/lib/api-client"

const OPTIONS: { value: NotificationChannelChoice; label: string }[] = [
  { value: "in_app", label: "In-app" },
  { value: "email", label: "Email" },
  { value: "both", label: "Both" },
  { value: "digest", label: "Digest" },
  { value: "off", label: "Quiet" },
]

/** How each kind of notification reaches this person, and when not to disturb them. Saved on every change. */
export function NotificationChannels() {
  const [prefs, setPrefs] = useState<NotificationChannelPrefs | null>(null)

  useEffect(() => { api.getNotificationChannels().then(setPrefs).catch(() => setPrefs(null)) }, [])
  if (!prefs) return null

  const choose = async (category: string, value: NotificationChannelChoice) => {
    const before = prefs
    setPrefs({ ...prefs, channels: { ...prefs.channels, [category]: value } })
    try { setPrefs(await api.updateNotificationChannels({ channels: { [category]: value } })) }
    catch (e) { setPrefs(before); toast.error((e as Error).message) }
  }

  const setQuiet = async (change: Partial<QuietHours>) => {
    const before = prefs
    setPrefs({ ...prefs, quiet_hours: { ...prefs.quiet_hours, ...change } })
    try { setPrefs(await api.updateNotificationChannels({ quiet_hours: change })) }
    catch (e) { setPrefs(before); toast.error((e as Error).message) }
  }

  return (
    <>
      <Card className="mt-6 border-border">
        <CardHeader>
          <CardTitle className="font-display">How each kind reaches you</CardTitle>
          <p className="text-xs text-muted-foreground">
            In-app shows it with the unread badge. Email also sends a copy to your inbox. Digest files it without an alert, for your summary email.
            Quiet keeps it in your notification history already read.
          </p>
        </CardHeader>
        <CardContent className="divide-y divide-border">
          {Object.entries(prefs.categories).map(([key, label]) => (
            <div key={key} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
              <span className="text-sm">{label}</span>
              <div className="flex rounded-md border border-border p-0.5 text-xs">
                {OPTIONS.map((o) => (
                  <button key={o.value} onClick={() => choose(key, o.value)}
                    className={`rounded px-2.5 py-1 ${prefs.channels[key] === o.value ? "bg-gold font-medium text-black" : "text-muted-foreground hover:text-foreground"}`}>{o.label}</button>
                ))}
              </div>
            </div>
          ))}
        </CardContent>
      </Card>

      <Card className="mt-6 border-border">
        <CardHeader>
          <CardTitle className="font-display">Quiet hours</CardTitle>
          <p className="text-xs text-muted-foreground">
            During these hours ({prefs.timezone}) alerts and emails wait until the window ends. They still appear in your notifications.
            Statutory deadline alerts are never held back.
          </p>
        </CardHeader>
        <CardContent className="flex flex-wrap items-center gap-4 text-sm">
          <label className="flex items-center gap-2">
            <input type="checkbox" checked={prefs.quiet_hours.enabled} onChange={(e) => setQuiet({ enabled: e.target.checked })} />
            Hold alerts during quiet hours
          </label>
          <label className="flex items-center gap-2">From
            <input type="time" value={prefs.quiet_hours.start} disabled={!prefs.quiet_hours.enabled}
              onChange={(e) => e.target.value && setQuiet({ start: e.target.value })}
              className="rounded-md border border-border bg-background px-2 py-1" />
          </label>
          <label className="flex items-center gap-2">to
            <input type="time" value={prefs.quiet_hours.end} disabled={!prefs.quiet_hours.enabled}
              onChange={(e) => e.target.value && setQuiet({ end: e.target.value })}
              className="rounded-md border border-border bg-background px-2 py-1" />
          </label>
        </CardContent>
      </Card>
    </>
  )
}
