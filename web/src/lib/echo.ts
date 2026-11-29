import Echo, { type ConnectionStatus } from 'laravel-echo'
import Pusher from 'pusher-js'
import { useSyncExternalStore } from 'react'

const env = import.meta.env

let echo: Echo<'reverb'> | null = null

/**
 * The WebSocket client (Laravel Reverb speaks the Pusher protocol), created on first use
 * so pages without live data never open a connection.
 *
 * Returns null when VITE_REVERB_APP_KEY is not set: pages still work, they just do not
 * update live. Only public channels for now; private channels (check-in dashboard) will
 * add authorization with the API token.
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
