export interface LoanPlan {
  installment: number
  interest: number
}

/**
 * Rata mensile e interessi totali di un piano alla francese, in centesimi come
 * lo calcola una banca: interessi arrotondati a ogni rata, l'ultima chiude il
 * residuo. `annualRate` è il TAN in percentuale. Null se i dati non sono validi.
 */
export function loanPlan(principal: number, annualRate: number, months: number): LoanPlan | null {
  if (!(principal > 0 && annualRate >= 0 && Number.isInteger(months) && months >= 1 && months <= 600)) return null

  const rate = annualRate / 1200
  let balance = Math.round(principal * 100)
  const installment = Math.round(rate === 0 ? balance / months : (balance * rate) / (1 - (1 + rate) ** -months))
  if (!Number.isFinite(installment) || installment < 1) return null

  let interest = 0
  for (let i = 0; i < months; i++) {
    const due = Math.round(balance * rate)
    interest += due
    balance -= installment - due
  }
  return { installment: installment / 100, interest: interest / 100 }
}

/** Data dell'ultima rata: stesso giorno della prima, o fine mese se il mese è più corto. */
export function lastInstallmentDate(first: string, months: number): string {
  const [year, month, day] = first.split('-').map(Number)
  const index = month - 1 + months - 1
  const lastDay = new Date(Date.UTC(year, index + 1, 0)).getUTCDate()
  return new Date(Date.UTC(year, index, Math.min(day, lastDay))).toISOString().slice(0, 10)
}
