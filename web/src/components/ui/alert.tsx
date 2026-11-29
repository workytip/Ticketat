import type { ComponentProps } from 'react'
import { cn } from '@/lib/utils'

/** Inline message for API errors and confirmations. Announced by screen readers. */
export function Alert({ className, tone = 'danger', ...props }: ComponentProps<'div'> & { tone?: 'danger' | 'success' }) {
  return (
    <div
      role={tone === 'danger' ? 'alert' : 'status'}
      className={cn(
        'rounded-lg border px-4 py-3 text-sm',
        tone === 'danger' ? 'border-[var(--danger)]/30 text-[var(--danger)]' : 'border-[var(--success)]/30 text-[var(--success)]',
        className,
      )}
      {...props}
    />
  )
}
