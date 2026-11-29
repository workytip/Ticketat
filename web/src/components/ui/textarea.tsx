import type { ComponentProps } from 'react'
import { cn } from '@/lib/utils'

export function Textarea({ className, ...props }: ComponentProps<'textarea'>) {
  return (
    <textarea
      className={cn(
        'min-h-24 w-full rounded-lg border border-[var(--border)] bg-[var(--surface)] px-3 py-2 text-sm',
        'placeholder:text-[var(--muted)] focus:border-gold-500 focus:outline-none aria-invalid:border-[var(--danger)]',
        className,
      )}
      {...props}
    />
  )
}
