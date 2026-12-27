import type { Account } from '@/types/api'

/** Conti da proporre in un form: quelli attivi, più quello già scelto anche se nel frattempo è stato archiviato. */
export function selectableAccounts(accounts: Account[], currentId?: number | null): Account[] {
  return accounts.filter((a) => !a.is_archived || a.id === currentId)
}

/** Conto proposto per un nuovo inserimento: il principale, altrimenti il primo attivo (0 = nessuno). */
export function defaultAccountId(accounts: Account[]): number {
  const active = selectableAccounts(accounts)
  return (active.find((a) => a.is_primary) ?? active[0])?.id ?? 0
}
