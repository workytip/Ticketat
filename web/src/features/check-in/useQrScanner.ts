import { useEffect, useEffectEvent, useRef, useState } from 'react'
import { createQrDecoder } from './decoder'

export type CameraStatus = 'starting' | 'scanning' | 'denied' | 'unavailable' | 'insecure'

/** About 6 reads a second: fast enough at a door, light on phone batteries. */
const SCAN_INTERVAL_MS = 150

/**
 * Runs the back camera into the returned video ref and calls `onCode` for each QR code it reads.
 * While `paused` (a result is on screen) the camera keeps running but nothing is read.
 * The camera is released when the page closes.
 */
export function useQrScanner({ paused, onCode }: { paused: boolean; onCode: (code: string) => void }) {
  const video = useRef<HTMLVideoElement>(null)
  // Cameras need HTTPS (or localhost); checked here rather than failing later
  const insecure = typeof window !== 'undefined' && (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia)
  const [status, setStatus] = useState<CameraStatus>('starting')
  const read = useEffectEvent((code: string) => {
    if (!paused) onCode(code)
  })

  useEffect(() => {
    if (insecure) return
    let stopped = false
    let stream: MediaStream | null = null
    let timer: ReturnType<typeof setTimeout> | undefined

    const start = async () => {
      try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
      } catch (error) {
        if (!stopped) setStatus(error instanceof DOMException && error.name === 'NotAllowedError' ? 'denied' : 'unavailable')
        return
      }
      const element = video.current
      if (stopped || !element) return stream.getTracks().forEach((track) => track.stop())

      element.srcObject = stream
      await element.play().catch(() => undefined)
      const decode = await createQrDecoder()
      setStatus('scanning')

      const tick = async () => {
        if (stopped) return
        const code = await decode(element).catch(() => null)
        if (code) read(code)
        timer = setTimeout(tick, SCAN_INTERVAL_MS)
      }
      void tick()
    }
    void start()

    return () => {
      stopped = true
      clearTimeout(timer)
      stream?.getTracks().forEach((track) => track.stop())
    }
  }, [insecure])

  return { video, status: (insecure ? 'insecure' : status) as CameraStatus }
}
