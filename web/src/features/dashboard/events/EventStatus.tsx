import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Badge } from '@/components/ui/badge'
import type { OrganizerEvent } from '../types'

/** Draft, published, or ended ("ended" is not stored: the end time has passed). */
export function EventStatus({ event }: { event: Pick<OrganizerEvent, 'status' | 'endsAt'> }) {
  const { t } = useTranslation()
  const [now] = useState(Date.now)
  const ended = new Date(event.endsAt).getTime() < now
  const status = ended ? 'ended' : event.status

  return <Badge tone={status === 'published' ? 'success' : status === 'draft' ? 'gold' : 'neutral'}>{t(`eventsAdmin.status.${status}`)}</Badge>
}
