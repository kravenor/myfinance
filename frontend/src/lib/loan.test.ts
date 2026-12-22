import { describe, expect, it } from 'vitest'
import { lastInstallmentDate, loanPlan } from './loan'

describe('loanPlan', () => {
  it('calcola rata e interessi totali', () => {
    expect(loanPlan(150000, 3, 300)).toEqual({ installment: 711.32, interest: 63394.69 })
    expect(loanPlan(128258, 2.5, 180)).toEqual({ installment: 855.21, interest: 25679.94 })
  })

  it('gestisce il tasso zero', () => {
    expect(loanPlan(1200, 0, 12)).toEqual({ installment: 100, interest: 0 })
  })

  it('rifiuta dati non validi', () => {
    for (const [principal, rate, months] of [[0, 3, 12], [1000, -1, 12], [1000, 3, 0], [1000, 3, 1.5], [1000, 3, 601], [NaN, 3, 12]]) {
      expect(loanPlan(principal, rate, months)).toBeNull()
    }
  })
})

describe('lastInstallmentDate', () => {
  it('conta la prima rata e resta nei mesi corti', () => {
    expect(lastInstallmentDate('2027-01-15', 1)).toBe('2027-01-15')
    expect(lastInstallmentDate('2027-02-01', 300)).toBe('2052-01-01')
    expect(lastInstallmentDate('2027-01-31', 2)).toBe('2027-02-28')
    expect(lastInstallmentDate('2027-01-31', 3)).toBe('2027-03-31')
  })
})
