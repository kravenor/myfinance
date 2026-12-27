<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import ListSkeleton from '@/components/ui/ListSkeleton.vue'
import { useCrud } from '@/composables/useCrud'
import AppModal from '@/components/ui/AppModal.vue'
import FormErrors from '@/components/ui/FormErrors.vue'
import FieldError from '@/components/ui/FieldError.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Amount from '@/components/ui/Amount.vue'
import { useFormDirty } from '@/composables/useFormDirty'
import { useToastStore } from '@/stores/toast'
import RowActions from '@/components/ui/RowActions.vue'
import AppIcon from '@/components/ui/AppIcon.vue'
import { CURRENCIES, formatCurrency } from '@/lib/money'
import { useAuthStore } from '@/stores/auth'
import { ACCOUNT_TYPE_LABEL } from '@/lib/labels'
import { api } from '@/lib/api'
import { todayIso } from '@/lib/date'
import type { Account, AccountType, Paginated, RecurringTransaction, SavingsGoal } from '@/types/api'
import { confirmAction } from '@/composables/useConfirm'

const { items, loading, submitting, fieldErrors, list, create, update, destroy } = useCrud<Account>('accounts')
const toast = useToastStore()
const auth = useAuthStore()
const baseCurrency = computed(() => auth.user?.currency ?? 'EUR')

const showArchived = ref(false)
const archivedCount = computed(() => items.value.filter((a) => a.is_archived).length)
// Gli archiviati in fondo, solo su richiesta.
const visible = computed(() => [
  ...items.value.filter((a) => !a.is_archived),
  ...(showArchived.value ? items.value.filter((a) => a.is_archived) : []),
])

const total = computed(() => items.value.reduce((sum, a) => sum + (a.include_in_net_worth ? parseFloat(a.balance_base ?? '0') : 0), 0))
const archivedInTotal = computed(() => items.value.some((a) => a.is_archived && a.include_in_net_worth && parseFloat(a.balance_base ?? '0')))

const load = () => list({ with_balance: 1, as_of: todayIso(), per_page: 200 })

const types: AccountType[] = ['cash', 'bank', 'card', 'investment', 'other']

const editing = ref<Account | null>(null)
const showForm = ref(false)
const form = ref({
  name: '',
  type: 'bank' as AccountType,
  currency: 'EUR',
  initial_balance: '0.00',
  is_primary: false,
  include_in_net_worth: true,
  notes: '',
})
const dirty = useFormDirty(form, showForm)

function reset() {
  editing.value = null
  fieldErrors.value = {}
  form.value = {
    name: '',
    type: 'bank' as AccountType,
    currency: 'EUR',
    initial_balance: '0.00',
    is_primary: false,
    include_in_net_worth: true,
    notes: '',
  }
}

function startEdit(acc: Account) {
  editing.value = acc
  fieldErrors.value = {}
  form.value = {
    name: acc.name,
    type: acc.type,
    currency: acc.currency,
    initial_balance: acc.initial_balance,
    is_primary: acc.is_primary ?? false,
    include_in_net_worth: acc.include_in_net_worth,
    notes: acc.notes ?? '',
  }
  showForm.value = true
}

async function onSubmit() {
  try {
    if (editing.value) {
      await update(editing.value.id, form.value)
      await load()
    } else {
      await create(form.value)
      await load()
    }
  } catch {
    // 422: riepilogo errori nella modale, i dati inseriti restano.
    return
  }
  toast.success('Conto salvato.')
  reset()
  showForm.value = false
}

async function setPrimary(acc: Account) {
  if (acc.is_primary) return
  await update(acc.id, { is_primary: true })
  await load()
}

// Le ricorrenti continuerebbero a registrare movimenti sul conto archiviato.
async function pauseLinked(acc: Account): Promise<boolean> {
  const [r, g] = await Promise.all([
    api.get<Paginated<RecurringTransaction>>('/recurring-transactions', { params: { active: 1, per_page: 200 } }),
    api.get<Paginated<SavingsGoal>>('/savings-goals', { params: { status: 'active', per_page: 200 } }),
  ])
  const recurring = r.data.data.filter((x) => x.account_id === acc.id || x.transfer_account_id === acc.id)
  const goals = g.data.data.filter((x) => x.account_id === acc.id)
  if (!recurring.length && !goals.length) return true

  const names = (list: (string | null)[]) => list.map((n) => `«${n || 'senza descrizione'}»`).join(', ')
  const ok = await confirmAction(`Archiviare «${acc.name}»?`, {
    title: 'Archivia conto',
    detail: [
      recurring.length && `Verranno messe in pausa le ricorrenti che lo usano: ${names(recurring.map((x) => x.description))}.`,
      goals.length && `Restano attivi, e continuano ad avvisarti, gli obiettivi collegati: ${names(goals.map((x) => x.name))}.`,
    ].filter(Boolean).join(' '),
    confirmLabel: recurring.length ? 'Archivia e metti in pausa' : 'Archivia',
    danger: false,
  })
  if (ok) await Promise.all(recurring.map((x) => api.patch(`/recurring-transactions/${x.id}`, { is_active: false })))
  return ok
}

async function setArchived(acc: Account, archived: boolean) {
  if (archived && !(await pauseLinked(acc))) return
  const wasPrimary = acc.is_primary
  await update(acc.id, { is_archived: archived })
  await load()
  const primary = wasPrimary && items.value.find((a) => a.is_primary)
  toast.success(
    archived
      ? `«${acc.name}» archiviato: movimenti e saldo restano nei report.${primary ? ` Il conto principale ora è «${primary.name}».` : ''}`
      : `«${acc.name}» di nuovo attivo. Le ricorrenti in pausa si riattivano da Ricorrenti.`,
  )
}

async function onDelete(acc: Account) {
  if (
    !(await confirmAction(`Eliminare il conto "${acc.name}"?`, {
      detail:
        'Verranno eliminate anche tutte le sue transazioni e le ricorrenti collegate, quindi cambieranno i report passati. Se il conto è solo chiuso, archivialo. L\'operazione non può essere annullata.',
      confirmLabel: 'Elimina conto e transazioni',
    }))
  )
    return
  await destroy(acc.id)
}

function badges(acc: Account): string {
  return [acc.is_primary && 'Principale', acc.is_archived && 'Archiviato', !acc.include_in_net_worth && 'Fuori dal patrimonio']
    .filter(Boolean)
    .join(' · ')
}

onMounted(load)
</script>

<template>
  <div class="space-y-4 pb-20 lg:pb-0">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-semibold">Conti</h1>
        <p class="page-desc">I conti in cui tieni il denaro: il saldo di ognuno parte dal saldo iniziale e si aggiorna con le transazioni.</p>
      </div>
      <button class="btn-primary" @click="showForm = true; reset()">
        Nuovo conto
      </button>
    </div>

    <button
      v-if="!showForm"
      type="button"
      class="lg:hidden fixed bottom-5 right-5 z-20 w-14 h-14 rounded-full btn-primary shadow-lg text-2xl leading-none"
      aria-label="Nuovo conto"
      @click="showForm = true; reset()"
    >+</button>

    <AppModal v-slot="{ close }" v-model="showForm" :dirty="dirty" :title="editing ? 'Modifica conto' : 'Nuovo conto'">
      <form @submit.prevent="onSubmit">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 px-4 py-4 sm:px-6">
          <FormErrors
            class="col-span-full"
            :errors="fieldErrors"
            :shown="['name', 'type', 'currency', 'initial_balance', 'notes']"
          />
          <div>
            <label class="label">Nome</label>
            <input v-model="form.name" class="input" :class="{ 'input-invalid': fieldErrors.name }" required />
            <FieldError :errors="fieldErrors" name="name" />
          </div>
          <div>
            <label class="label">Tipo</label>
            <select v-model="form.type" class="input" :class="{ 'input-invalid': fieldErrors.type }">
              <option v-for="t in types" :key="t" :value="t">{{ ACCOUNT_TYPE_LABEL[t] }}</option>
            </select>
            <FieldError :errors="fieldErrors" name="type" />
          </div>
          <div>
            <label class="label">Valuta</label>
            <select v-model="form.currency" class="input" :class="{ 'input-invalid': fieldErrors.currency }" required>
              <option v-for="c in CURRENCIES" :key="c" :value="c">{{ c }}</option>
            </select>
            <FieldError :errors="fieldErrors" name="currency" />
          </div>
          <div>
            <div class="flex items-center gap-2">
              <input id="is_primary" type="checkbox" v-model="form.is_primary" class="w-4 h-4" :disabled="editing?.is_archived" aria-describedby="hint-is-primary" />
              <label for="is_primary" class="text-sm">Conto principale</label>
            </div>
            <p id="hint-is-primary" class="field-hint">È il conto proposto in automatico per nuove transazioni, ricorrenti e import; ne puoi avere uno solo.{{ editing?.is_archived ? ' Un conto archiviato non può esserlo.' : '' }}</p>
          </div>
          <div>
            <div class="flex items-center gap-2">
              <input id="include_in_net_worth" v-model="form.include_in_net_worth" type="checkbox" class="w-4 h-4" aria-describedby="hint-net-worth" />
              <label for="include_in_net_worth" class="text-sm">Conta nel patrimonio netto</label>
            </div>
            <p id="hint-net-worth" class="field-hint">Toglilo per denaro che gestisci ma non è tuo, es. un conto cointestato o una cassa comune. Entrate e uscite restano nei report.</p>
          </div>
          <div>
            <label class="label">Saldo iniziale</label>
            <input
              v-model="form.initial_balance"
              type="number"
              step="0.01"
              class="input"
              :class="{ 'input-invalid': fieldErrors.initial_balance }"
              aria-describedby="hint-initial-balance"
            />
            <p id="hint-initial-balance" class="field-hint">Quanto c'era sul conto prima della prima transazione che registri; può essere negativo, es. per una carta.</p>
            <FieldError :errors="fieldErrors" name="initial_balance" />
          </div>
          <div class="md:col-span-2">
            <label class="label">Note</label>
            <textarea v-model="form.notes" class="input" :class="{ 'input-invalid': fieldErrors.notes }" rows="2"></textarea>
            <FieldError :errors="fieldErrors" name="notes" />
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-secondary" @click="close">Annulla</button>
          <button type="submit" class="btn-primary" :disabled="submitting">
            {{ submitting ? 'Salvataggio…' : editing ? 'Salva' : 'Crea' }}
          </button>
        </div>
      </form>
    </AppModal>

    <div v-if="items.length" class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-slate-600">
        Patrimonio netto <Amount class="ml-1 font-semibold" :value="total" :currency="baseCurrency" />
        <span v-if="archivedInTotal && !showArchived" class="text-xs text-slate-500">(archiviati compresi)</span>
      </p>
      <button v-if="archivedCount" type="button" class="btn-secondary" :aria-pressed="showArchived" @click="showArchived = !showArchived">
        {{ showArchived ? 'Nascondi archiviati' : `Mostra archiviati (${archivedCount})` }}
      </button>
    </div>

    <div class="card">
      <ListSkeleton v-if="loading && !items.length" />

      <!-- Mobile: una card per conto (sotto md). -->
      <ul v-else class="md:hidden divide-y divide-slate-100" :class="{ 'opacity-60': loading }">
        <li v-for="acc in visible" :key="acc.id" class="p-4" :class="{ 'text-slate-500': acc.is_archived }">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 flex items-start gap-2">
              <button
                type="button"
                class="text-warning-500 shrink-0 mt-0.5"
                :title="acc.is_primary ? 'Conto principale' : 'Imposta come principale'"
                :aria-label="acc.is_primary ? 'Conto principale' : `Imposta ${acc.name} come principale`"
                :disabled="acc.is_archived"
                @click="setPrimary(acc)"
              >
                <AppIcon name="star" class="h-4 w-4" :class="{ 'fill-current': acc.is_primary }" />
              </button>
              <div class="min-w-0">
                <p class="font-medium text-slate-800 truncate">
                  <RouterLink :to="{ name: 'transactions', query: { account_id: String(acc.id) } }" class="hover:text-primary-700">{{ acc.name }}</RouterLink>
                </p>
                <p class="text-xs text-slate-500 mt-0.5">{{ ACCOUNT_TYPE_LABEL[acc.type] }} · {{ acc.currency }}</p>
                <p v-if="badges(acc)" class="text-xs text-slate-500 mt-0.5">{{ badges(acc) }}</p>
              </div>
            </div>
            <div class="text-right shrink-0">
              <Amount v-if="acc.balance !== undefined" class="block font-semibold whitespace-nowrap" :value="acc.balance" :currency="acc.currency" />
              <span v-else class="text-slate-500">—</span>
              <span v-if="acc.balance_base !== undefined && acc.currency !== baseCurrency" class="num block text-xs font-normal text-slate-500">≈ {{ formatCurrency(acc.balance_base, baseCurrency) }}</span>
              <RowActions class="mt-2 justify-end" @edit="startEdit(acc)" @delete="onDelete(acc)">
                <button
                  type="button"
                  class="icon-btn icon-btn-edit"
                  :title="acc.is_archived ? 'Riattiva' : 'Archivia'"
                  :aria-label="`${acc.is_archived ? 'Riattiva' : 'Archivia'} ${acc.name}`"
                  @click="setArchived(acc, !acc.is_archived)"
                >
                  <AppIcon :name="acc.is_archived ? 'arrow-path' : 'archive-box'" class="h-4 w-4" />
                </button>
              </RowActions>
            </div>
          </div>
        </li>
        <li v-if="visible.length === 0">
          <EmptyState :title="archivedCount ? 'Tutti i tuoi conti sono archiviati.' : 'Non hai ancora creato conti.'">
            <button type="button" class="btn-primary" @click="showForm = true; reset()">{{ archivedCount ? 'Nuovo conto' : 'Crea il primo conto' }}</button>
          </EmptyState>
        </li>
      </ul>

      <!-- Desktop / tablet: tabella classica da md in su. -->
      <table v-if="!(loading && !items.length)" class="table max-md:hidden" :class="{ 'opacity-60': loading }">
        <thead class="bg-slate-100">
          <tr>
            <th>Nome</th>
            <th>Tipo</th>
            <th>Valuta</th>
            <th class="text-right">Saldo di oggi</th>
            <th></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="acc in visible" :key="acc.id" :class="{ 'text-slate-500': acc.is_archived }">
            <td class="font-medium">
              <span class="inline-flex items-center gap-2">
                <button
                  type="button"
                  class="text-warning-500"
                  :title="acc.is_primary ? 'Conto principale' : 'Imposta come principale'"
                :aria-label="acc.is_primary ? 'Conto principale' : `Imposta ${acc.name} come principale`"
                :disabled="acc.is_archived"
                  @click="setPrimary(acc)"
                >
                  <AppIcon name="star" class="h-4 w-4" :class="{ 'fill-current': acc.is_primary }" />
                </button>
                <RouterLink :to="{ name: 'transactions', query: { account_id: String(acc.id) } }" class="hover:text-primary-700" title="Vedi le transazioni">{{ acc.name }}</RouterLink>
                <span v-if="badges(acc)" class="text-xs font-normal text-slate-500">{{ badges(acc) }}</span>
              </span>
            </td>
            <td>{{ ACCOUNT_TYPE_LABEL[acc.type] }}</td>
            <td>{{ acc.currency }}</td>
            <td class="text-right">
              <Amount v-if="acc.balance !== undefined" class="font-medium" :value="acc.balance" :currency="acc.currency" />
              <span v-else class="text-slate-500">—</span>
              <span v-if="acc.balance_base !== undefined && acc.currency !== baseCurrency" class="num block text-xs font-normal text-slate-500">≈ {{ formatCurrency(acc.balance_base, baseCurrency) }}</span>
            </td>
            <td class="text-right">
              <RowActions @edit="startEdit(acc)" @delete="onDelete(acc)">
                <button
                  type="button"
                  class="icon-btn icon-btn-edit"
                  :title="acc.is_archived ? 'Riattiva' : 'Archivia'"
                  :aria-label="`${acc.is_archived ? 'Riattiva' : 'Archivia'} ${acc.name}`"
                  @click="setArchived(acc, !acc.is_archived)"
                >
                  <AppIcon :name="acc.is_archived ? 'arrow-path' : 'archive-box'" class="h-4 w-4" />
                </button>
              </RowActions>
            </td>
          </tr>
          <tr v-if="visible.length === 0">
            <td colspan="5" class="whitespace-normal">
              <EmptyState :title="archivedCount ? 'Tutti i tuoi conti sono archiviati.' : 'Non hai ancora creato conti.'">
                <button type="button" class="btn-primary" @click="showForm = true; reset()">{{ archivedCount ? 'Nuovo conto' : 'Crea il primo conto' }}</button>
              </EmptyState>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
