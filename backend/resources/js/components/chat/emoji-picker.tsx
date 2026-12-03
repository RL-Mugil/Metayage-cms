import { useState } from "react"

/** A small built-in emoji set (no dependency): grouped, scrollable, one click to insert. */
const GROUPS: { label: string; icon: string; emojis: string[] }[] = [
  { label: "Smileys", icon: "😀", emojis: "😀 😃 😄 😁 😆 😅 😂 🤣 🙂 😉 😊 😇 🥰 😍 🤩 😘 😋 😛 🤔 🤨 😐 😑 😶 🙄 😏 😌 😴 😷 🤒 🥵 🥶 😎 🤓 😕 😟 🙁 😮 😲 😳 🥺 😢 😭 😤 😠 😡".split(" ") },
  { label: "Gestures", icon: "👍", emojis: "👍 👎 👌 ✌️ 🤞 🤝 👏 🙌 🙏 💪 👋 🤚 ✋ 👀 🫡 🤷 🙋 🙇".split(" ") },
  { label: "Work", icon: "📄", emojis: "📄 📑 📎 📌 📅 🗓️ ⏰ ⌛ ✅ ❌ ⚠️ ❗ ❓ 💡 📞 ✉️ 💼 🏢 📊 📈 📉 💰 🧾 🔒 🔑 🖊️ 🗂️".split(" ") },
  { label: "Symbols", icon: "❤️", emojis: "❤️ 🧡 💛 💚 💙 💜 🖤 💯 ✨ 🔥 🎉 🎊 🚀 ⭐ 🌟 ☀️ 🌈 ☕ 🍀 🎯 🏆".split(" ") },
]

export function EmojiPicker({ onPick, onClose }: { onPick: (emoji: string) => void; onClose: () => void }) {
  const [group, setGroup] = useState(0)
  return (
    <>
      <div className="fixed inset-0 z-40" onClick={onClose} aria-hidden="true" />
      <div role="dialog" aria-label="Emoji" className="glass absolute bottom-full left-0 z-50 mb-2 w-72 overflow-hidden rounded-2xl border border-border shadow-3d-lg">
        <div className="flex border-b border-border/60 bg-muted/30">
          {GROUPS.map((g, i) => (
            <button key={g.label} type="button" onClick={() => setGroup(i)} title={g.label} aria-label={g.label}
              className={`flex-1 py-1.5 text-lg transition-colors ${i === group ? "bg-background shadow-inner" : "opacity-70 hover:opacity-100"}`}>{g.icon}</button>
          ))}
        </div>
        <div className="thin-scrollbar grid max-h-44 grid-cols-8 gap-0.5 overflow-y-auto p-2">
          {GROUPS[group].emojis.map((e) => (
            <button key={e} type="button" onClick={() => onPick(e)} className="grid h-8 w-8 place-items-center rounded-md text-xl hover:bg-muted">{e}</button>
          ))}
        </div>
      </div>
    </>
  )
}
