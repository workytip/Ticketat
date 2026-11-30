import Echo, { type ConnectionStatus } from 'laravel-echo'
import Pusher, { type ChannelAuthorizationCallback } from 'pusher-js'
import { useSyncExternalStore } from 'react'
import { tokenStore } from '@/lib/api'

const env = import.meta.env
/** Channel authorization lives at /api/broadcasting/auth, outside /api/v1. */
const AUTH_URL = (env.VITE_API_URL ?? 'http://localhost:8000/api/v1').replace(/\/$/, '').replace(/\/v\d+$/, '') + '/broadcasting/auth'

let echo: Echo<'reverb'> | null = null

/**
 * The WebSocket client (Laravel Reverb speaks the Pusher protocol), created on first use
 * so pages without live data never open a connection.
 *
 * Returns null when VITE_REVERB_APP_KEY is not set: pages still work, they just do not
 * update live.
 *
 * Private and presence channels (the check-in dashboard) are authorized by the API with the
 * signed-in user's token, read at the moment of joining so it is never stale.
 */
export function getEcho(): Echo<'reverb'> | null {
  if (echo || !env.VITE_REVERB_APP_KEY) return echo

  const scheme = env.VITE_REVERB_SCHEME ?? 'http'
  const port = Number(env.VITE_REVERB_PORT ?? (scheme === 'https' ? 443 : 8080))

  echo = new Echo({
    broadcaster: 'reverb',
    Pusher,
    key: env.VITE_REVERB_APP_KEY,
    wsHost: env.VITE_REVERB_HOST ?? 'localhost',
    wsPort: port,
    wssPort: port,
    forceTLS: scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    channelAuthorization: { customHandler: authorizeChannel },
  })

  return echo
}

/** Connection state for a "Live" indicator. "disabled" when live updates are not configured. */
export function useConnectionStatus(): ConnectionStatus | 'disabled' {
  return useSyncExternalStore(
    (onChange) => getEcho()?.connector.onConnectionChange(onChange) ?? (() => {}),
    () => getEcho()?.connectionStatus() ?? 'disabled',
  )
}

async function authorize(socketId: string, channelName: string) {
  const token = tokenStore.get()
  const response = await fetch(AUTH_URL, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
  })
  if (!response.ok) throw new Error(`Channel authorization failed (${response.status})`)

  return response.json()
}

function authorizeChannel({ socketId, channelName }: { socketId: string; channelName: string }, callback: ChannelAuthorizationCallback): void {
  authorize(socketId, channelName).then((data) => callback(null, data), (error: Error) => callback(error, null))
}
