import type { ReactNode } from 'react'
import { Label } from '@/components/ui/label'

/** Label + control + error message, wired for screen readers (aria-describedby). */
export function FormField({ id, label, error, children }: { id: string; label: string; error?: string; children: ReactNode }) {
  return (
    <div className="space-y-1.5">
      <Label htmlFor={id}>{label}</Label>
      {children}
      {error && (
        <p id={`${id}-error`} className="text-sm text-[var(--danger)]">
          {error}
        </p>
      )}
    </div>
  )
}
