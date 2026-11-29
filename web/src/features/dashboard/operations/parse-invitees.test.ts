import { parseInvitees } from './parse-invitees'

describe('pasted invitation lists', () => {
  it('reads emails with optional names in the common formats', () => {
    const { invitees, invalid } = parseInvitees([
      'ahmed@example.com, Ahmed Ali',
      'Mona Kamal\tmona@example.com',
      'Dr. Hoda Fouad <Hoda@Example.com>',
      'nour@example.com',
      '"omar@example.com";"Omar Hassan"',
      '',
      '   ',
    ].join('\n'))

    expect(invitees).toEqual([
      { email: 'ahmed@example.com', name: 'Ahmed Ali' },
      { email: 'mona@example.com', name: 'Mona Kamal' },
      { email: 'hoda@example.com', name: 'Dr. Hoda Fouad' },
      { email: 'nour@example.com' },
      { email: 'omar@example.com', name: 'Omar Hassan' },
    ])
    expect(invalid).toEqual([])
  })

  it('reports lines without an email instead of dropping them silently', () => {
    expect(parseInvitees('Ahmed Ali\nahmed@example\nok@example.com').invalid).toEqual(['Ahmed Ali', 'ahmed@example'])
  })
})
