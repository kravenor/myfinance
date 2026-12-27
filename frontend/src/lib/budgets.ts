import type { Budget, Category } from '@/types/api'

export interface BudgetTotals {
  amount: number
  spent: number
  left: number
}

/**
 * Totali del mese. Lo speso di una categoria comprende le sue sottocategorie: se hanno un budget
 * sia la principale sia la figlia, quello della figlia è già dentro e non si somma due volte.
 */
export function budgetTotals(budgets: Budget[], categories: Category[]): BudgetTotals {
  const budgeted = new Set(budgets.map((b) => b.category_id))
  const parentOf = new Map(categories.map((c) => [c.id, c.parent_id]))
  const totals = { amount: 0, spent: 0 }
  for (const b of budgets) {
    const parent = parentOf.get(b.category_id)
    if (parent != null && budgeted.has(parent)) continue
    totals.amount += parseFloat(b.amount)
    totals.spent += parseFloat(b.spent ?? '0')
  }
  return { ...totals, left: totals.amount - totals.spent }
}

/** Giorni dal giorno `today` alla fine del periodo compresi; 0 se oggi è fuori dal periodo. */
export function daysLeft(range: { from: string; to: string }, today: string): number {
  if (today < range.from || today > range.to) return 0
  return Math.round((Date.parse(range.to) - Date.parse(today)) / 86_400_000) + 1
}
