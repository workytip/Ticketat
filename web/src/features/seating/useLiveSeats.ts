import { type QueryKey, useQueryClient } from '@tanstack/react-query'
import { useEffect, useEffectEvent } from 'react'
import { getEcho } from '@/lib/echo'
import { applySeatsChanged, type Section, type SeatsChanged } from './types'

/**
 * Keep a cached seat map in sync with the event's public seats channel.
 *
 * - Changes are written straight into the TanStack Query cache, so everything reading that
 *   query re-renders with the new seats; no refetch per message.
 * - After a reconnect the map is refetched: messages sent while offline are not replayed.
 * - `onChange` lets the page react too (for example when a seat it was about to save is
 *   taken by someone else).
 */
export function useLiveSeats(eventId: number | undefined, queryKey: QueryKey, onChange?: (change: SeatsChanged) => void): void {
  const queryClient = useQueryClient()

  const received = useEffectEvent((change: SeatsChanged) => {
    queryClient.setQueryData(queryKey, (map: { sections: Section[] } | undefined) => (map ? applySeatsChanged(map, change) : map))
    onChange?.(change)
  })
  const reconnected = useEffectEvent(() => void queryClient.invalidateQueries({ queryKey }))

  useEffect(() => {
    const echo = getEcho()
    if (!echo || eventId === undefined) return

    const channel = `events.${eventId}.seats`
    echo.channel(channel).listen('.seats.changed', received)

    // Refetch only when a connection that was up comes back, not on the first connect
    let lost = false
    let connectedOnce = echo.connectionStatus() === 'connected'
    const stopWatching = echo.connector.onConnectionChange((status) => {
      if (status === 'connected') {
        if (lost) reconnected()
        connectedOnce = true
        lost = false
      } else if (connectedOnce) {
        lost = true
      }
    })

    return () => {
      stopWatching()
      echo.leaveChannel(channel)
    }
  }, [eventId])
}
