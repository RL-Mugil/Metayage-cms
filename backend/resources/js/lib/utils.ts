import { clsx, type ClassValue } from 'clsx'
import { twMerge } from 'tailwind-merge'
import { dynamicStatusColours } from './status-colours'

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs))
}

export const statusColor = (s: string): 'default' | 'secondary' | 'destructive' | 'outline' | 'success' => {
  if (s === 'Granted') return 'success'
  if (['Paid', 'Active', 'Done', 'Registered', 'Approved', 'Completed'].includes(s)) return 'default'
  if (['Overdue', 'Blocked', 'Rejected', 'Closed', 'Abandoned', 'Cancelled', 'Refused', 'Revoked', 'Expired', 'Resigned', 'Terminated', 'Suspended'].includes(s)) return 'destructive'
  if (['Draft', 'Todo', 'Onboarding', 'Probation', 'Open', 'On Probation', 'On Leave'].includes(s)) return 'outline'
  // Statuses the firm added (Rules & Workflows → Statuses) take the colour chosen for them.
  const own = dynamicStatusColours[s]
  if (own === 'green') return 'success'
  if (own === 'red') return 'destructive'
  if (own === 'blue' || own === 'purple') return 'outline'
  return 'secondary'
}
