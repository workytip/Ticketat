import type { ComponentProps } from 'react'
import { cn } from '@/lib/utils'

/** Native select styled like Input: accessible and mobile friendly by default. */
export function Select({ className, ...props }: ComponentProps<'select'>) {
  return (
    <select
      className={cn(
        'h-10 w-full rounded-lg border border-[var(--border)] bg-[var(--surface)] px-3 text-sm',
        'focus:border-gold-500 focus:outline-none disabled:opacity-60 aria-invalid:border-[var(--danger)]',
        className,
      )}
      {...props}
    />
  )
}
