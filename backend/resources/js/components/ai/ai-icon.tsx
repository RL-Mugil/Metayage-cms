/**
 * The AI Assistant's icon: a robot head (antenna, ear pieces, dark visor) whose face is the Metayage "M" mark
 * in its two blues. A super admin can replace it with their own picture in Settings → System.
 */
export function AiIcon({ size = 28, url, className }: { size?: number; url?: string | null; className?: string }) {
  if (url) return <img src={url} alt="" width={size} height={size} className={`rounded-full object-cover ${className ?? ""}`} style={{ width: size, height: size }} />;
  return (
    <svg width={size} height={size} viewBox="0 0 64 64" role="img" aria-hidden="true" className={className}>
      <line x1="32" y1="4" x2="32" y2="12" stroke="#3ee0ff" strokeWidth="3" strokeLinecap="round" />
      <circle cx="32" cy="5" r="3.5" fill="#3ee0ff" />
      <rect x="2.5" y="27" width="6" height="14" rx="3" fill="#1fb6ff" />
      <rect x="55.5" y="27" width="6" height="14" rx="3" fill="#1fb6ff" />
      <rect x="8" y="12" width="48" height="44" rx="13" fill="#0b1f3a" stroke="#1fb6ff" strokeWidth="2.5" />
      <polygon points="16,28 24,20 32,28 40,20 48,28 48,34 40,26 32,34 24,26 16,34" fill="#4ff0f5" />
      <polygon points="16,45 24,37 32,45 40,37 48,45 48,51 40,43 32,51 24,43 16,51" fill="#26b5ff" />
    </svg>
  );
}
