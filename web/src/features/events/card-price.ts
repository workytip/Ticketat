import type { TicketType } from './types'

/**
 * The price a visitor can actually get: the cheapest ticket that is not sold out and does
 * not need the organizer's approval. A free Press ticket that needs approval must not make
 * a paid conference look free. When every ticket left needs approval, the cheapest of those
 * is shown; when every ticket is sold out, the card says so.
 */
export function cardPrice(types: TicketType[]): number | 'soldOut' | null {
  if (types.length === 0) return null
  const left = types.filter((type) => !type.soldOut)
  if (left.length === 0) return 'soldOut'
  const open = left.filter((type) => !type.requiresApproval)

  return Math.min(...(open.length > 0 ? open : left).map((type) => type.price))
}
