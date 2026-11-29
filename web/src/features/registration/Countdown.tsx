import { useEffect, useState } from 'react'

/** mm:ss until `until`; calls onExpire once when it reaches zero. */
export function Countdown({ until, onExpire }: { until: string; onExpire?: () => void }) {
  const [now, setNow] = useState(() => Date.now())
  const remaining = Math.max(0, Math.floor((new Date(until).getTime() - now) / 1000))

  useEffect(() => {
    if (remaining === 0) {
      onExpire?.()

      return
    }
    const timer = setTimeout(() => setNow(Date.now()), 1000)

    return () => clearTimeout(timer)
  }, [now, remaining, onExpire])

  const minutes = String(Math.floor(remaining / 60)).padStart(2, '0')
  const seconds = String(remaining % 60).padStart(2, '0')

  // LTR even in Arabic, so 09:41 never reads as 41:09
  return <time dir="ltr" className="font-mono text-2xl font-semibold tabular-nums">{minutes}:{seconds}</time>
}
