import type { ComponentProps } from 'react'
import { cn } from '@/lib/utils'

export function Input({ className, ...props }: ComponentProps<'input'>) {
  return (
    <input
      className={cn(
        'h-10 w-full rounded-lg border border-[var(--border)] bg-[var(--surface)] px-3 text-sm',
        'placeholder:text-[var(--muted)] focus:border-gold-500 focus:outline-none',
        'aria-invalid:border-[var(--danger)]',
        className,
      )}
      {...props}
    />
  )
}
