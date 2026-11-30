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
/*
 * How it fits together: the API broadcasts SeatsChanged on Reverb (a WebSocket server)
 * whenever seats are taken or freed (SeatingService::broadcast). Laravel Echo, the
 * browser client, keeps one WebSocket open and calls our listener for each message.
 * The message only lists seat ids ({ taken: [12], released: [7] }), so it is merged into
 * the seat map already in the cache instead of downloading the whole map again.
 */
export function useLiveSeats(eventId: number | undefined, queryKey: QueryKey, onChange?: (change: SeatsChanged) => void): void {
  const queryClient = useQueryClient()

  // useEffectEvent: a function that always sees the latest props (queryKey, onChange) but
  // does not count as an effect dependency. Without it, the effect below would need them
  // as dependencies and would leave and re-join the channel on every render.
  const received = useEffectEvent((change: SeatsChanged) => {
    queryClient.setQueryData(queryKey, (map: { sections: Section[] } | undefined) => (map ? applySeatsChanged(map, change) : map))
    onChange?.(change)
  })
  const reconnected = useEffectEvent(() => void queryClient.invalidateQueries({ queryKey }))

  useEffect(() => {
    const echo = getEcho()
    if (!echo || eventId === undefined) return

    const channel = `events.${eventId}.seats`
    // The leading dot: listen to the event name exactly as broadcastAs() sets it, without
    // Echo adding the PHP namespace in front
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

    // Cleanup when the page closes or the event changes: stop listening and leave the channel
    return () => {
      stopWatching()
      echo.leaveChannel(channel)
    }
  }, [eventId])
}
