<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { formatDate } from '@/lib/date'
import { lastInstallmentDate, loanPlan } from '@/lib/loan'
import { formatCurrency } from '@/lib/money'

const props = defineProps<{ currency: string; startsOn: string }>()
const emit = defineEmits<{
  apply: [item: { amount: string; description: string; starts_on: string; ends_on: string }]
}>()

const principal = ref<number | ''>('')
const rate = ref<number | ''>('')
const months = ref<number | ''>('')
const firstPayment = ref(props.startsOn)
const applied = ref(false)

const complete = computed(() => principal.value !== '' && rate.value !== '' && months.value !== '' && firstPayment.value !== '')
// La rata al tasso indicato e con 1 e 2 punti in più: quanto pesa un variabile che sale.
const plans = computed(() =>
  complete.value
    ? [0, 1, 2].map((extra) => ({ extra, plan: loanPlan(Number(principal.value), Number(rate.value) + extra, Number(months.value)) }))
    : [],
)
const plan = computed(() => plans.value[0]?.plan ?? null)
const lastPayment = computed(() => (plan.value ? lastInstallmentDate(firstPayment.value, Number(months.value)) : ''))

watch([principal, rate, months, firstPayment], () => (applied.value = false))

function apply() {
  if (!plan.value) return
  emit('apply', {
    amount: plan.value.installment.toFixed(2),
    description: `Rata prestito ${formatCurrency(Number(principal.value), props.currency)} al ${Number(rate.value).toLocaleString('it-IT')}%`,
    starts_on: firstPayment.value,
    ends_on: lastPayment.value,
  })
  applied.value = true
}
</script>

<template>
  <details class="rounded-sm bg-slate-50 p-3">
    <summary class="cursor-pointer text-sm font-medium">Calcola la rata di un mutuo o prestito</summary>
    <div class="mt-3 space-y-3">
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 items-start">
        <div>
          <label for="loan-principal" class="label">Importo ({{ currency }})</label>
          <input id="loan-principal" v-model="principal" type="number" step="0.01" min="0.01" class="input" placeholder="es. 150000" />
        </div>
        <div>
          <label for="loan-rate" class="label">TAN (%)</label>
          <input id="loan-rate" v-model="rate" type="number" step="0.001" min="0" class="input" placeholder="es. 3" />
        </div>
        <div>
          <label for="loan-months" class="label">Durata in mesi</label>
          <input id="loan-months" v-model="months" type="number" step="1" min="1" max="600" class="input" placeholder="es. 300" aria-describedby="hint-loan-months" />
          <p id="hint-loan-months" class="field-hint">25 anni = 300 mesi.</p>
        </div>
        <div>
          <label for="loan-first" class="label">Prima rata</label>
          <input id="loan-first" v-model="firstPayment" type="date" class="input" />
        </div>
      </div>

      <template v-if="plan">
        <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
          <div v-for="p in plans" :key="p.extra">
            <dt class="text-slate-500">{{ p.extra === 0 ? 'Rata mensile' : `Se il tasso sale di ${p.extra} ${p.extra === 1 ? 'punto' : 'punti'}` }}</dt>
            <dd v-if="p.plan" class="num font-semibold">
              {{ formatCurrency(p.plan.installment, currency) }}
              <span class="block text-xs font-normal text-slate-500">interessi totali {{ formatCurrency(p.plan.interest, currency) }}</span>
            </dd>
          </div>
        </dl>
        <p class="field-hint">
          Ultima rata il {{ formatDate(lastPayment) }}. Spese e assicurazioni escluse; anticipo, notaio e imposte vanno aggiunti come voci una tantum.
        </p>
      </template>
      <p v-else-if="complete" class="text-sm text-danger-600" role="alert">
        Controlla i dati: importo maggiore di zero, tasso non negativo, durata intera da 1 a 600 mesi.
      </p>

      <div class="flex flex-wrap items-center gap-3">
        <button type="button" class="btn-secondary" :disabled="!plan" @click="apply">Usa questa rata</button>
        <span v-if="applied" class="text-sm text-income-700" role="status">Dati inseriti qui sotto: scegli la categoria e premi «Aggiungi voce».</span>
      </div>
    </div>
  </details>
</template>
