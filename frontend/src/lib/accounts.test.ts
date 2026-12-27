import { describe, expect, it } from 'vitest'
import { defaultAccountId, selectableAccounts } from './accounts'
import type { Account } from '@/types/api'

const account = (id: number, extra: Partial<Account> = {}) => ({ id, is_archived: false, is_primary: false, ...extra }) as Account

describe('selectableAccounts', () => {
  const accounts = [account(1), account(2, { is_archived: true }), account(3, { is_archived: true })]

  it('esclude i conti archiviati', () => {
    expect(selectableAccounts(accounts).map((a) => a.id)).toEqual([1])
  })

  it('tiene il conto già scelto anche se archiviato', () => {
    expect(selectableAccounts(accounts, 2).map((a) => a.id)).toEqual([1, 2])
  })
})

describe('defaultAccountId', () => {
  it('propone il principale, poi il primo attivo, poi nessuno', () => {
    expect(defaultAccountId([account(1), account(2, { is_primary: true })])).toBe(2)
    expect(defaultAccountId([account(1, { is_archived: true }), account(2)])).toBe(2)
    expect(defaultAccountId([account(1, { is_archived: true })])).toBe(0)
  })
})
