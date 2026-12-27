import { describe, expect, it } from 'vitest'
import { budgetTotals, daysLeft } from './budgets'
import type { Budget, Category } from '@/types/api'

const budget = (category_id: number, amount: string, spent?: string) => ({ category_id, amount, spent }) as Budget
const categories = [
  { id: 1, parent_id: null },
  { id: 2, parent_id: 1 },
  { id: 3, parent_id: null },
] as Category[]

describe('budgetTotals', () => {
  it('somma budget e speso', () => {
    expect(budgetTotals([budget(1, '300.00', '120.50'), budget(3, '100.00')], categories)).toEqual({ amount: 400, spent: 120.5, left: 279.5 })
  })

  it('non conta due volte una sottocategoria se anche la principale ha un budget', () => {
    expect(budgetTotals([budget(1, '300', '200'), budget(2, '100', '80')], categories)).toEqual({ amount: 300, spent: 200, left: 100 })
    expect(budgetTotals([budget(2, '100', '80')], categories).amount).toBe(100)
  })
})

describe('daysLeft', () => {
  const range = { from: '2026-03-27', to: '2026-04-26' }

  it('conta oggi e l\'ultimo giorno, anche a cavallo dell\'ora legale', () => {
    expect(daysLeft(range, '2026-04-26')).toBe(1)
    expect(daysLeft(range, '2026-03-27')).toBe(31)
  })

  it('fuori dal periodo è 0', () => {
    expect(daysLeft(range, '2026-04-27')).toBe(0)
    expect(daysLeft(range, '2026-03-26')).toBe(0)
  })
})
