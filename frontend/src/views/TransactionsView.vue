<script setup lang="ts">
import { formatDate, todayIso } from '@/lib/date'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '@/lib/api'
import { defaultAccountId, selectableAccounts } from '@/lib/accounts'
import BulkTransactionBar from '@/components/BulkTransactionBar.vue'
import { useCrud } from '@/composables/useCrud'
import AppIcon from '@/components/ui/AppIcon.vue'
import RowActions from '@/components/ui/RowActions.vue'
import Amount from '@/components/ui/Amount.vue'
import CategoryDot from '@/components/ui/CategoryDot.vue'
import AppModal from '@/components/ui/AppModal.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormErrors from '@/components/ui/FormErrors.vue'
import { useFormDirty } from '@/composables/useFormDirty'
import ListSkeleton from '@/components/ui/ListSkeleton.vue'
import { useQueryFilters } from '@/composables/useQueryFilters'
import { formatCurrency } from '@/lib/money'
import { FALLBACK_TAG_COLOR } from '@/lib/chartTheme'
import { TX_TYPE_LABEL, TX_TYPES } from '@/lib/labels'
import { categoryOptions as buildCategoryOptions } from '@/lib/categories'
import { useToastStore } from '@/stores/toast'
import type { Account, Category, Paginated, Tag, Transaction, TransactionTotals, TransactionType } from '@/types/api'
import { confirmAction } from '@/composables/useConfirm'

const { items, loading, meta, submitting, fieldErrors, list, create, update, destroy } = useCrud<Transaction>('transactions')
const toast = useToastStore()
const route = useRoute()
const router = useRouter()

const accounts = ref<Account[]>([])
const categories = ref<Category[]>([])
const tags = ref<Tag[]>([])

const { filters, isFiltered, reset: resetFilters } = useQueryFilters(
  { account_id: '', category_id: '', subcategories: '1', type: '', from: '', to: '', search: '', tag_id: '' },
  () => applyFilters(),
)
const expandedDescriptions = ref(new Set<number>())
function toggleDescription(id: number) {
  const set = expandedDescriptions.value
  if (set.has(id)) set.delete(id)
  else set.add(id)
  expandedDescriptions.value = new Set(set)
}
const page = ref(1)
const perPage = ref(25)

// Totali di tutte le transazioni che corrispondono ai filtri, non della sola pagina.
const totals = ref<TransactionTotals | null>(null)

const filterCategories = computed(() => ({
  expense: buildCategoryOptions(categories.value, 'expense'),
  income: buildCategoryOptions(categories.value, 'income'),
}))
const filterHasChildren = computed(() => categories.value.some((c) => String(c.parent_id) === filters.value.category_id))
const includeSubcategories = computed({
  get: () => filters.value.subcategories !== '0',
  set: (v: boolean) => (filters.value.subcategories = v ? '1' : '0'),
})

const selectedIds = ref(new Set<number>())
// Su mobile le caselle compaiono solo in modalità selezione, da md in su ci sono sempre.
const selecting = ref(false)
const selected = computed(() => items.value.filter((t) => selectedIds.value.has(t.id)))
const allSelected = computed(() => items.value.length > 0 && selected.value.length === items.value.length)

function toggleSelected(id: number) {
  const next = new Set(selectedIds.value)
  if (!next.delete(id)) next.add(id)
  selectedIds.value = next
}
function toggleAll() {
  selectedIds.value = new Set(allSelected.value ? [] : items.value.map((t) => t.id))
}
function clearSelection() {
  selectedIds.value = new Set()
  selecting.value = false
}
async function onBulkDone() {
  clearSelection()
  await applyFilters(false)
}

const editing = ref<Transaction | null>(null)
const showForm = ref(false)
const form = ref({
  account_id: 0,
  category_id: null as number | null,
  transfer_account_id: null as number | null,
  type: 'expense' as TransactionType,
  amount: '',
  transfer_amount: '',
  occurred_at: todayIso(),
  description: '',
  tag_ids: [] as number[],
})
const saves = ref(0)
const dirty = useFormDirty(form, showForm, saves)
const amountInput = ref<HTMLInputElement | null>(null)

function accountCurrency(id: number | null | undefined): string {
  if (!id) return ''
  return accounts.value.find((a) => a.id === id)?.currency ?? ''
}

// Per i transfer tra conti con valute diverse mostriamo il campo
// "importo ricevuto" nella valuta del conto destinazione.
const isCrossCurrencyTransfer = computed(
  () =>
    form.value.type === 'transfer' &&
    !!form.value.transfer_account_id &&
    accountCurrency(form.value.account_id) !== accountCurrency(form.value.transfer_account_id),
)

function toggleTag(id: number) {
  const i = form.value.tag_ids.indexOf(id)
  if (i === -1) form.value.tag_ids.push(id)
  else form.value.tag_ids.splice(i, 1)
}

const categoryOptions = computed(() => buildCategoryOptions(categories.value, form.value.type))

// Cambiando tipo, una categoria del tipo precedente non è più valida: meglio azzerarla che lasciarla nascosta.
watch(categoryOptions, (opts) => {
  if (form.value.category_id !== null && !opts.some((o) => o.id === form.value.category_id)) {
    form.value.category_id = null
  }
})

function accountName(id: number | null | undefined): string {
  if (!id) return '—'
  return accounts.value.find((a) => a.id === id)?.name ?? `#${id}`
}

function isPrimaryAccount(id: number | null | undefined): boolean {
  if (!id) return false
  return !!accounts.value.find((a) => a.id === id && a.is_primary)
}

function categoryColor(id: number | null | undefined): string | null {
  return id ? (categories.value.find((c) => c.id === id)?.color ?? null) : null
}

function categoryName(id: number | null | undefined): string {
  if (!id) return ''
  return categories.value.find((c) => c.id === id)?.name ?? ''
}

const TX_BORDER_CLASS: Record<TransactionType, string> = {
  income: 'border-income-500',
  expense: 'border-expense-400',
  transfer: 'border-transfer-300',
}

const TX_BADGE_CLASS: Record<TransactionType, string> = {
  income: 'bg-income-50 text-income-700',
  expense: 'bg-expense-50 text-expense-700',
  transfer: 'bg-transfer-50 text-transfer-700',
}

function fieldError(name: string): string | undefined {
  return fieldErrors.value[name]?.[0]
}

function reset() {
  editing.value = null
  fieldErrors.value = {}
  form.value = {
    account_id: defaultAccountId(accounts.value),
    category_id: null,
    transfer_account_id: null,
    type: 'expense',
    amount: '',
    transfer_amount: '',
    occurred_at: todayIso(),
    description: '',
    tag_ids: [],
  }
}

function startEdit(tx: Transaction) {
  editing.value = tx
  form.value = {
    account_id: tx.account_id,
    category_id: tx.category_id,
    transfer_account_id: tx.transfer_account_id,
    type: tx.type,
    amount: tx.amount,
    transfer_amount: tx.transfer_amount ?? '',
    occurred_at: tx.occurred_at,
    description: tx.description ?? '',
    tag_ids: (tx.tags ?? []).map((t) => t.id),
  }
  openForm()
}

function openForm() {
  fieldErrors.value = {}
  showForm.value = true
}

function openNew() {
  reset()
  openForm()
}

// Stessa transazione con la data di oggi, da rivedere prima di crearla. L'importo ricevuto si ricalcola col cambio di oggi.
function duplicate(tx: Transaction) {
  startEdit(tx)
  editing.value = null
  form.value = { ...form.value, occurred_at: todayIso(), transfer_amount: '' }
}

// Inserimento in serie: restano tipo, conto e data, che di solito non cambiano.
async function prepareNext() {
  const { type, account_id, transfer_account_id, occurred_at } = form.value
  reset()
  Object.assign(form.value, { type, account_id, transfer_account_id, occurred_at })
  saves.value++
  await nextTick()
  amountInput.value?.focus()
}

function submitAnother(event: Event) {
  if ((event.currentTarget as HTMLButtonElement).form?.reportValidity()) onSubmit(true)
}

async function onSubmit(another = false) {
  const payload: Record<string, unknown> = {
    account_id: form.value.account_id,
    category_id: form.value.category_id,
    type: form.value.type,
    amount: form.value.amount,
    occurred_at: form.value.occurred_at,
    description: form.value.description,
    tag_ids: form.value.tag_ids,
  }
  if (form.value.type === 'transfer') {
    payload.transfer_account_id = form.value.transfer_account_id
    payload.category_id = null
    // Override manuale del tasso solo se l'utente ha specificato l'importo ricevuto.
    if (isCrossCurrencyTransfer.value && form.value.transfer_amount !== '') {
      payload.transfer_amount = form.value.transfer_amount
    }
  }
  const wasEditing = editing.value !== null
  try {
    if (editing.value) {
      await update(editing.value.id, payload)
    } else {
      await create(payload)
    }
  } catch {
    // 422: errori sotto i campi, il form resta aperto con i dati inseriti.
    if (Object.keys(fieldErrors.value).length) toast.error('Controlla i campi evidenziati.')
    return
  }
  toast.success(wasEditing ? 'Transazione aggiornata.' : 'Transazione registrata.')
  if (another) {
    await prepareNext()
  } else {
    reset()
    showForm.value = false
  }
  await applyFilters(!wasEditing)
}

async function onDelete(tx: Transaction) {
  if (!(await confirmAction('Eliminare la transazione?'))) return
  await destroy(tx.id)
  toast.success('Transazione eliminata.')
  await applyFilters(false)
}

function filterParams(): Record<string, unknown> {
  const { subcategories, search, ...rest } = filters.value
  const params: Record<string, unknown> = Object.fromEntries(Object.entries({ ...rest, search: search.trim() }).filter(([, v]) => v))
  if (params.category_id && subcategories !== '0') params.subcategories = 1
  return params
}

let lastTotals = 0
async function loadTotals(params: Record<string, unknown>) {
  const request = ++lastTotals
  try {
    const { data } = await api.get<{ data: TransactionTotals }>('/transactions/summary', { params })
    if (request === lastTotals) totals.value = data.data
  } catch {
    // Meglio nessun totale che quello del filtro precedente.
    if (request === lastTotals) totals.value = null
  }
}

async function loadPage() {
  selectedIds.value = new Set()
  const params = { ...filterParams(), per_page: perPage.value }
  await list({ ...params, page: page.value })
  // Eliminata l'ultima riga dell'ultima pagina: si torna a quella che ora è l'ultima.
  if (!items.value.length && meta.value && page.value > meta.value.last_page) {
    page.value = meta.value.last_page
    await list({ ...params, page: page.value })
  }
}

async function applyFilters(resetPage = true) {
  if (resetPage) page.value = 1
  await Promise.all([loadPage(), loadTotals(filterParams())])
}

function goToPage(p: number) {
  if (meta.value && (p < 1 || p > meta.value.last_page)) return
  page.value = p
  loadPage()
}

onMounted(async () => {
  const [a, c, t] = await Promise.all([
    api.get<Paginated<Account>>('/accounts', { params: { per_page: 100 } }),
    api.get<Paginated<Category>>('/categories', { params: { per_page: 200 } }),
    api.get<Paginated<Tag>>('/tags', { params: { per_page: 200 } }),
  ])
  accounts.value = a.data.data
  categories.value = c.data.data
  tags.value = t.data.data
  form.value.account_id = defaultAccountId(accounts.value)
  openNewFromQuery()
  await applyFilters()
})

// "+ Transazione" della topbar arriva con ?new=1, anche quando si è già su questa pagina.
function openNewFromQuery() {
  if (route.query.new !== '1') return
  openNew()
  const query = { ...route.query }
  delete query.new
  router.replace({ query })
}
watch(() => route.query.new, () => {
  if (accounts.value.length) openNewFromQuery()
})
</script>

<template>
  <div class="space-y-4" :class="selected.length ? 'pb-48 lg:pb-20' : 'pb-20 lg:pb-0'">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl sm:text-2xl font-semibold">Transazioni</h1>
        <p class="page-desc">Tutti i movimenti dei tuoi conti: entrate, uscite e trasferimenti tra conti, da filtrare, cercare e correggere.</p>
      </div>
      <button class="btn-primary" @click="openNew()">Nuova transazione</button>
    </div>

    <button
      v-if="!showForm && !selected.length"
      type="button"
      class="lg:hidden fixed bottom-5 right-5 z-20 w-14 h-14 rounded-full btn-primary shadow-lg text-2xl leading-none"
      aria-label="Nuova transazione"
      @click="openNew()"
    >+</button>

    <details class="card filter-panel" open>
      <summary>Filtri</summary>
      <form class="p-4 pt-0 md:pt-4 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3" @submit.prevent>
        <div class="col-span-full">
          <label class="label">Cerca nella descrizione</label>
          <input
            v-model="filters.search"
            type="search"
            class="input"
            placeholder="Parole chiave… (premi / per cercare)"
            aria-keyshortcuts="/"
            aria-describedby="hint-search"
          />
          <p id="hint-search" class="field-hint">Trova le transazioni la cui descrizione contiene tutte le parole che scrivi, in qualsiasi ordine.</p>
        </div>
        <div>
          <label class="label">Conto</label>
          <select v-model="filters.account_id" class="input">
            <option value="">Tutti</option>
            <option v-for="a in accounts" :key="a.id" :value="String(a.id)">{{ a.name }}{{ a.is_primary ? ' ★' : '' }}</option>
          </select>
        </div>
        <div>
          <label class="label" for="filter-category">Categoria</label>
          <select id="filter-category" v-model="filters.category_id" class="input" @change="includeSubcategories = true">
            <option value="">Tutte</option>
            <option value="none">Senza categoria</option>
            <optgroup label="Uscite">
              <option v-for="c in filterCategories.expense" :key="c.id" :value="String(c.id)">{{ c.label }}</option>
            </optgroup>
            <optgroup label="Entrate">
              <option v-for="c in filterCategories.income" :key="c.id" :value="String(c.id)">{{ c.label }}</option>
            </optgroup>
          </select>
          <label v-if="filterHasChildren" class="mt-2 flex items-center gap-2 text-xs text-slate-600">
            <input v-model="includeSubcategories" type="checkbox" class="h-4 w-4" />
            Includi sottocategorie
          </label>
        </div>
        <div>
          <label class="label">Tipo</label>
          <select v-model="filters.type" class="input">
            <option value="">Tutti</option>
            <option v-for="t in TX_TYPES" :key="t" :value="t">{{ TX_TYPE_LABEL[t] }}</option>
          </select>
        </div>
        <div>
          <label class="label">Da</label>
          <input v-model="filters.from" type="date" class="input" />
        </div>
        <div>
          <label class="label">A</label>
          <input v-model="filters.to" type="date" class="input" />
        </div>
        <div>
          <label class="label">Tag</label>
          <select v-model="filters.tag_id" class="input">
            <option value="">Tutti</option>
            <option v-for="t in tags" :key="t.id" :value="String(t.id)">{{ t.name }}</option>
          </select>
        </div>
      </form>
    </details>

    <div v-if="meta" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 text-sm text-slate-500">
      <p>
        {{ meta.total }} transazion{{ meta.total === 1 ? 'e' : 'i' }}
        <span v-if="meta.total > 0"> · {{ meta.from }}–{{ meta.to }}</span>
      </p>
      <dl v-if="totals && totals.count" class="flex flex-wrap gap-x-4 gap-y-1" :class="{ 'opacity-60': loading }">
        <div class="flex gap-1.5"><dt>Entrate</dt><dd><Amount class="font-medium" :value="totals.income" :currency="totals.base_currency" type="income" /></dd></div>
        <div class="flex gap-1.5"><dt>Uscite</dt><dd><Amount class="font-medium" :value="totals.expense" :currency="totals.base_currency" type="expense" /></dd></div>
        <div class="flex gap-1.5"><dt>Entrate − uscite</dt><dd><Amount class="font-medium" :value="totals.net" :currency="totals.base_currency" signed /></dd></div>
        <div v-if="parseFloat(totals.transfers ?? '0')" class="flex gap-1.5"><dt>Giroconti</dt><dd><Amount class="font-medium" :value="totals.transfers ?? 0" :currency="totals.base_currency" signed /></dd></div>
      </dl>
      <button v-if="items.length" type="button" class="btn-secondary md:hidden" @click="selecting ? clearSelection() : (selecting = true)">
        {{ selecting ? 'Fine selezione' : 'Seleziona' }}
      </button>
    </div>

    <BulkTransactionBar
      v-if="selected.length"
      :selected="selected"
      :categories="categories"
      :tags="tags"
      @done="onBulkDone"
      @cancel="clearSelection"
    />

    <AppModal v-slot="{ close }" v-model="showForm" :dirty="dirty" :title="editing ? 'Modifica transazione' : 'Nuova transazione'">
      <form @submit.prevent="onSubmit()">
        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4 px-4 py-4 sm:px-6">
          <FormErrors
            class="col-span-full"
            :errors="fieldErrors"
            :shown="['account_id', 'transfer_account_id', 'category_id', 'amount', 'transfer_amount', 'occurred_at', 'description']"
          />
          <div>
            <label class="label">Tipo</label>
            <select v-model="form.type" class="input">
              <option v-for="t in TX_TYPES" :key="t" :value="t">{{ TX_TYPE_LABEL[t] }}</option>
            </select>
          </div>
          <div>
            <label class="label">Conto</label>
            <select v-model.number="form.account_id" class="input" :class="{ 'input-invalid': fieldError('account_id') }" required>
              <option v-for="a in selectableAccounts(accounts, form.account_id)" :key="a.id" :value="a.id">{{ a.name }}{{ a.is_primary ? ' ★' : '' }}</option>
            </select>
            <p v-if="fieldError('account_id')" class="field-error">{{ fieldError('account_id') }}</p>
          </div>
          <div v-if="form.type === 'transfer'">
            <label class="label">Conto destinazione</label>
            <select
              v-model.number="form.transfer_account_id"
              class="input"
              :class="{ 'input-invalid': fieldError('transfer_account_id') }"
              required
              aria-describedby="hint-transfer-account"
            >
              <option v-for="a in selectableAccounts(accounts, form.transfer_account_id).filter((a) => a.id !== form.account_id)" :key="a.id" :value="a.id">
                {{ a.name }}
              </option>
            </select>
            <p id="hint-transfer-account" class="field-hint">Il trasferimento sposta denaro tra due tuoi conti: non conta né come entrata né come uscita.</p>
            <p v-if="fieldError('transfer_account_id')" class="field-error">{{ fieldError('transfer_account_id') }}</p>
          </div>
          <div v-else>
            <label class="label">Categoria</label>
            <select v-model.number="form.category_id" class="input" :class="{ 'input-invalid': fieldError('category_id') }">
              <option :value="null">— Nessuna —</option>
              <option v-for="c in categoryOptions" :key="c.id" :value="c.id">{{ c.label }}</option>
            </select>
            <p v-if="fieldError('category_id')" class="field-error">{{ fieldError('category_id') }}</p>
          </div>
          <div>
            <label class="label">Importo<span v-if="form.type === 'transfer'"> ({{ accountCurrency(form.account_id) }})</span></label>
            <input
              ref="amountInput"
              v-model="form.amount"
              type="number"
              inputmode="decimal"
              step="0.01"
              min="0.01"
              class="input"
              :class="{ 'input-invalid': fieldError('amount') }"
              required
              aria-describedby="hint-amount"
            />
            <p id="hint-amount" class="field-hint">Inseriscilo sempre positivo: se il denaro entra o esce lo decide il tipo.</p>
            <p v-if="fieldError('amount')" class="field-error">{{ fieldError('amount') }}</p>
          </div>
          <div v-if="isCrossCurrencyTransfer">
            <label class="label">Importo ricevuto ({{ accountCurrency(form.transfer_account_id) }})</label>
            <input
              v-model="form.transfer_amount"
              type="number"
              step="0.01"
              min="0.01"
              class="input"
              :placeholder="`Auto (tasso del ${form.occurred_at})`"
              :class="{ 'input-invalid': fieldError('transfer_amount') }"
              aria-describedby="hint-transfer-amount"
            />
            <p id="hint-transfer-amount" class="field-hint">Quanto arriva sul conto destinazione nella sua valuta; se lo lasci vuoto viene calcolato con il tasso di cambio della data.</p>
            <p v-if="fieldError('transfer_amount')" class="field-error">{{ fieldError('transfer_amount') }}</p>
          </div>
          <div>
            <label class="label">Data</label>
            <input v-model="form.occurred_at" type="date" class="input" :class="{ 'input-invalid': fieldError('occurred_at') }" required />
            <p v-if="fieldError('occurred_at')" class="field-error">{{ fieldError('occurred_at') }}</p>
          </div>
          <div class="sm:col-span-2 md:col-span-3">
            <label class="label">Descrizione</label>
            <input v-model="form.description" class="input" :class="{ 'input-invalid': fieldError('description') }" />
            <p v-if="fieldError('description')" class="field-error">{{ fieldError('description') }}</p>
          </div>
          <div class="sm:col-span-2 md:col-span-3">
            <label class="label">Tag</label>
            <div v-if="tags.length" class="flex flex-wrap gap-2">
              <button
                v-for="t in tags"
                :key="t.id"
                type="button"
                class="px-3 py-1 rounded-full text-sm border transition"
                :class="form.tag_ids.includes(t.id)
                  ? 'text-white border-transparent'
                  : 'bg-surface text-slate-600 border-slate-300 hover:border-slate-400'"
                :style="form.tag_ids.includes(t.id) ? { background: t.color || FALLBACK_TAG_COLOR } : {}"
                @click="toggleTag(t.id)"
              >
                {{ t.name }}
              </button>
            </div>
            <p v-else class="text-sm text-slate-500">
              Nessun tag disponibile. Creane in
              <RouterLink class="underline" to="/tags">Tag</RouterLink>.
            </p>
          </div>
        </div>
        <div class="modal-footer">
          <button v-if="!editing" type="button" class="btn-secondary sm:mr-auto" :disabled="submitting" @click="submitAnother">Crea e aggiungi altra</button>
          <button type="button" class="btn-secondary" @click="close">Annulla</button>
          <button type="submit" class="btn-primary" :disabled="submitting">
            {{ submitting ? 'Salvataggio…' : editing ? 'Salva' : 'Crea' }}
          </button>
        </div>
      </form>
    </AppModal>

    <div class="card">
      <ListSkeleton v-if="loading && !items.length" />

      <!-- Mobile: una card per transazione, pensata per la lettura rapida (sotto md). -->
      <ul v-else class="md:hidden divide-y divide-slate-100" :class="{ 'opacity-60': loading }">
        <li
          v-for="tx in items"
          :key="tx.id"
          class="p-4 border-l-4"
          :class="TX_BORDER_CLASS[tx.type]"
        >
          <div class="flex items-start justify-between gap-3">
            <label v-if="selecting" class="-m-3 shrink-0 p-3">
              <input type="checkbox" class="h-5 w-5" :checked="selectedIds.has(tx.id)" :aria-label="`Seleziona ${tx.description || TX_TYPE_LABEL[tx.type]}`" @change="toggleSelected(tx.id)" />
            </label>
            <div class="min-w-0 flex-1">
              <p class="flex min-w-0 items-center gap-1.5 font-medium text-slate-800">
                <CategoryDot v-if="categoryName(tx.category_id)" :color="categoryColor(tx.category_id)" />
                <span class="truncate">
                  {{ tx.description || categoryName(tx.category_id) || (tx.type === 'transfer' ? TX_TYPE_LABEL.transfer : '—') }}
                </span>
              </p>
              <p class="text-xs text-slate-500 mt-0.5 truncate">
                {{ formatDate(tx.occurred_at) }} ·
                {{ accountName(tx.account_id) }}<span v-if="isPrimaryAccount(tx.account_id)" class="text-warning-500">★</span>
                <template v-if="tx.type === 'transfer'"> → {{ accountName(tx.transfer_account_id) }}</template>
                <template v-else-if="tx.description && categoryName(tx.category_id)"> · {{ categoryName(tx.category_id) }}</template>
              </p>
              <div v-if="tx.tags && tx.tags.length" class="flex flex-wrap gap-1 mt-1.5">
                <span
                  v-for="t in tx.tags"
                  :key="t.id"
                  class="inline-block px-2 py-0.5 rounded-full text-xs text-white"
                  :style="{ background: t.color || FALLBACK_TAG_COLOR }"
                >{{ t.name }}</span>
              </div>
            </div>
            <div class="text-right shrink-0">
              <Amount class="block font-semibold" :value="tx.amount" :currency="tx.currency" :type="tx.type" />
              <p
                v-if="tx.type === 'transfer' && tx.transfer_amount && accountCurrency(tx.transfer_account_id) !== tx.currency"
                class="text-xs font-normal text-slate-500 mt-0.5"
              >→ {{ formatCurrency(tx.transfer_amount, accountCurrency(tx.transfer_account_id)) }}</p>
              <RowActions class="mt-2 justify-end" @edit="startEdit(tx)" @delete="onDelete(tx)">
                <button type="button" class="icon-btn icon-btn-edit" title="Duplica" aria-label="Duplica" @click="duplicate(tx)">
                  <AppIcon name="document-duplicate" class="h-4 w-4" />
                </button>
              </RowActions>
            </div>
          </div>
        </li>
        <li v-if="items.length === 0">
          <EmptyState title="Non hai ancora registrato transazioni." :filtered="isFiltered" @reset="resetFilters()">
            <button type="button" class="btn-primary" @click="openNew()">Registra la prima</button>
          </EmptyState>
        </li>
      </ul>

      <!-- Desktop / tablet: tabella classica da md in su. -->
      <table v-if="!(loading && !items.length)" class="table max-md:hidden" :class="{ 'opacity-60': loading }">
        <thead class="bg-slate-100">
          <tr>
            <th class="w-8"><input type="checkbox" class="h-4 w-4 align-middle" :checked="allSelected" :indeterminate="selected.length > 0 && !allSelected" aria-label="Seleziona tutte le transazioni della pagina" @change="toggleAll" /></th>
            <th>Data</th>
            <th>Tipo</th>
            <th>Conto</th>
            <th>Descrizione</th>
            <th>Categoria</th>
            <th>Tag</th>
            <th class="text-right">Importo</th>
            <th></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="tx in items" :key="tx.id" :class="{ 'bg-primary-50': selectedIds.has(tx.id) }">
            <td><input type="checkbox" class="h-4 w-4 align-middle" :checked="selectedIds.has(tx.id)" :aria-label="`Seleziona ${tx.description || TX_TYPE_LABEL[tx.type]}`" @change="toggleSelected(tx.id)" /></td>
            <td>{{ formatDate(tx.occurred_at) }}</td>
            <td>
              <span class="inline-block rounded-sm px-2 py-0.5 text-xs font-medium" :class="TX_BADGE_CLASS[tx.type]">
                {{ TX_TYPE_LABEL[tx.type] }}
              </span>
            </td>
            <td>
              <span class="inline-flex items-center gap-2">
                <span>{{ accountName(tx.account_id) }}</span>
                <span v-if="isPrimaryAccount(tx.account_id)" class="text-warning-500" title="Conto principale">★</span>
              </span>
              <span v-if="tx.type === 'transfer'" class="text-slate-500"> → {{ accountName(tx.transfer_account_id) }}</span>
            </td>
            <td
              class="max-w-xs cursor-pointer"
              :class="expandedDescriptions.has(tx.id) ? 'whitespace-normal! wrap-break-word' : 'line-clamp-2 wrap-break-word'"
              :title="tx.description ?? ''"
              @click="toggleDescription(tx.id)"
            >{{ tx.description ?? '—' }}</td>
            <td>
              <span v-if="categoryName(tx.category_id)" class="inline-flex items-center gap-1.5">
                <CategoryDot :color="categoryColor(tx.category_id)" />
                {{ categoryName(tx.category_id) }}
              </span>
              <span v-else class="text-slate-500">—</span>
            </td>
            <td>
              <span v-if="tx.tags && tx.tags.length" class="flex flex-wrap gap-1">
                <span
                  v-for="t in tx.tags"
                  :key="t.id"
                  class="inline-block px-2 py-0.5 rounded-full text-xs text-white"
                  :style="{ background: t.color || FALLBACK_TAG_COLOR }"
                >{{ t.name }}</span>
              </span>
              <span v-else class="text-slate-500">—</span>
            </td>
            <td class="text-right font-medium">
              <Amount :value="tx.amount" :currency="tx.currency" :type="tx.type" />
              <span
                v-if="tx.type === 'transfer' && tx.transfer_amount && accountCurrency(tx.transfer_account_id) !== tx.currency"
                class="block text-xs font-normal text-slate-500"
              >→ {{ formatCurrency(tx.transfer_amount, accountCurrency(tx.transfer_account_id)) }}</span>
            </td>
            <td class="text-right">
              <RowActions @edit="startEdit(tx)" @delete="onDelete(tx)">
                <button type="button" class="icon-btn icon-btn-edit" title="Duplica" aria-label="Duplica" @click="duplicate(tx)">
                  <AppIcon name="document-duplicate" class="h-4 w-4" />
                </button>
              </RowActions>
            </td>
          </tr>
          <tr v-if="items.length === 0">
            <td colspan="9" class="whitespace-normal">
              <EmptyState title="Non hai ancora registrato transazioni." :filtered="isFiltered" @reset="resetFilters()">
                <button type="button" class="btn-primary" @click="openNew()">Registra la prima</button>
              </EmptyState>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <label v-if="meta && meta.total > 25" class="flex items-center justify-end gap-2 text-sm text-slate-500">
      Righe per pagina
      <select v-model.number="perPage" class="input w-auto" @change="page = 1; loadPage()">
        <option v-for="n in [25, 50, 100, 200]" :key="n" :value="n">{{ n }}</option>
      </select>
    </label>

    <div v-if="meta && meta.last_page > 1" class="flex items-center justify-between gap-3">
      <button
        class="btn-secondary"
        :disabled="meta.current_page <= 1"
        @click="goToPage(meta.current_page - 1)"
      >
        ‹ Precedente
      </button>
      <span class="text-sm text-slate-500">Pagina {{ meta.current_page }} di {{ meta.last_page }}</span>
      <button
        class="btn-secondary"
        :disabled="meta.current_page >= meta.last_page"
        @click="goToPage(meta.current_page + 1)"
      >
        Successiva ›
      </button>
    </div>
  </div>
</template>
