export type Invitee = { email: string; name?: string }
export type ParsedInvitees = { invitees: Invitee[]; invalid: string[] }

// Loose on purpose ("something@something.something"): the API validates properly; this
// only sorts lines into "looks like an email" and "show it back as invalid"
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

/**
 * Turn a pasted list into invitations. One person per line: an email, optionally followed by
 * a name, separated by a comma, semicolon or tab (what you get when copying two columns from
 * a spreadsheet). "Name <email>" works too. The order of email and name does not matter.
 * Duplicates are left in: the API skips them and says why.
 */
export function parseInvitees(text: string): ParsedInvitees {
  const invitees: Invitee[] = []
  const invalid: string[] = []

  for (const raw of text.split(/\r?\n/)) {
    const line = raw.trim()
    if (!line) continue

    // "Mona Ali <mona@example.com>" → ["mona@example.com", "Mona Ali "]; otherwise split
    // on comma, semicolon or tab
    const angle = line.match(/^(.*)<([^>]+)>$/)
    const parts = angle ? [angle[2], angle[1]] : line.split(/[,;\t]/)
    // Trim, remove surrounding quotes (CSV exports add them), drop empty cells
    const cells = parts.map((part) => part.trim().replace(/^"|"$/g, '')).filter(Boolean)
    const email = cells.find((cell) => EMAIL.test(cell))

    if (!email) {
      invalid.push(line)
      continue
    }
    // Whatever is not the email is the name, so "email, name" and "name, email" both work
    const name = cells.filter((cell) => cell !== email).join(' ').trim()
    invitees.push(name ? { email: email.toLowerCase(), name } : { email: email.toLowerCase() })
  }

  return { invitees, invalid }
}
