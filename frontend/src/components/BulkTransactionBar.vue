<script setup lang="ts">
import { computed, ref } from 'vue'
import { api } from '@/lib/api'
import { categoryOptions } from '@/lib/categories'
import { confirmAction } from '@/composables/useConfirm'
import { useToastStore } from '@/stores/toast'
import type { Category, Tag, Transaction } from '@/types/api'

// Azioni sulle transazioni selezionate nell'elenco.
const props = defineProps<{ selected: Transaction[]; categories: Category[]; tags: Tag[] }>()
const emit = defineEmits<{ (e: 'done'): void; (e: 'cancel'): void }>()
const toast = useToastStore()

const busy = ref(false)
const expenseOptions = computed(() => categoryOptions(props.categories, 'expense'))
const incomeOptions = computed(() => categoryOptions(props.categories, 'income'))
const has = (type: string) => props.selected.some((t) => t.type === type)
const count = computed(() => props.selected.length)
const plural = (n: number, one: string, many: string) => (n === 1 ? `1 ${one}` : `${n} ${many}`)

interface BulkResult { affected: number; skipped: number }

async function send(action: string, payload: Record<string, unknown> = {}): Promise<BulkResult> {
  const { data } = await api.post<{ data: BulkResult }>('/transactions/bulk', { action, ids: props.selected.map((t) => t.id), ...payload })
  return data.data
}

// `done` anche se fallisce a metà: ciò che è già stato applicato deve comparire nell'elenco.
async function run(steps: (() => Promise<string>)[]) {
  busy.value = true
  const messages: string[] = []
  try {
    for (const step of steps) messages.push(await step())
  } catch (e: unknown) {
    const err = e as { response?: { status?: number; data?: { message?: string } } }
    if (err.response?.status !== 422) throw e
    toast.error(err.response.data?.message ?? 'Operazione non riuscita.')
  } finally {
    busy.value = false
    if (messages.length) {
      toast.success(messages.join(' '))
      emit('done')
    }
  }
}

const category = ref('')
const tag = ref('')

// Le scelte partono solo con «Applica»: con la tastiera una select cambia valore a ogni freccia.
async function onApply() {
  const clearing = category.value === 'none'
  if (clearing && !(await confirmAction(`Togliere la categoria a ${plural(count.value, 'transazione', 'transazioni')}?`, {
    title: 'Togli categoria',
    detail: 'Le categorie attuali non si possono recuperare.',
    confirmLabel: 'Togli categoria',
  }))) return
  const steps: (() => Promise<string>)[] = []
  if (category.value) {
    steps.push(async () => {
      const { affected, skipped } = await send('categorize', { category_id: clearing ? null : Number(category.value) })
      const rest = skipped ? ` (${plural(skipped, 'saltata', 'saltate')}: tipo diverso)` : ''
      return `Categoria ${clearing ? 'tolta' : 'assegnata'} a ${plural(affected, 'transazione', 'transazioni')}${rest}.`
    })
  }
  if (tag.value) {
    steps.push(async () => `Tag aggiunto a ${plural((await send('add_tags', { tag_ids: [Number(tag.value)] })).affected, 'transazione', 'transazioni')}.`)
  }
  await run(steps)
}

async function onDelete() {
  if (await confirmAction(`Eliminare ${plural(count.value, 'transazione', 'transazioni')}?`)) await run([async () => `${plural((await send('delete')).affected, 'transazione eliminata', 'transazioni eliminate')}.`])
}
</script>

<template>
  <!-- In basso e fuori dal flusso: se spingesse giù l'elenco, la riga da selezionare dopo scapperebbe da sotto il puntatore. -->
  <div class="card fixed inset-x-3 bottom-3 z-20 flex flex-wrap items-center gap-2 p-3 shadow-lg lg:left-66 lg:right-6" role="region" aria-label="Azioni sulle transazioni selezionate">
    <p class="mr-auto text-sm font-medium text-slate-900" aria-live="polite">{{ plural(count, 'selezionata', 'selezionate') }}</p>
    <select v-model="category" class="input w-auto max-w-full" aria-label="Assegna categoria" :disabled="busy || (!has('expense') && !has('income'))">
      <option value="">Categoria…</option>
      <optgroup v-if="has('expense')" label="Uscite">
        <option v-for="c in expenseOptions" :key="c.id" :value="c.id">{{ c.label }}</option>
      </optgroup>
      <optgroup v-if="has('income')" label="Entrate">
        <option v-for="c in incomeOptions" :key="c.id" :value="c.id">{{ c.label }}</option>
      </optgroup>
      <option value="none">Togli categoria</option>
    </select>
    <select v-if="tags.length" v-model="tag" class="input w-auto max-w-full" aria-label="Aggiungi tag" :disabled="busy">
      <option value="">Tag…</option>
      <option v-for="t in tags" :key="t.id" :value="t.id">{{ t.name }}</option>
    </select>
    <button type="button" class="btn-primary" :disabled="busy || (!category && !tag)" @click="onApply">Applica</button>
    <button type="button" class="btn-danger" :disabled="busy" @click="onDelete">Elimina</button>
    <button type="button" class="btn-secondary" :disabled="busy" @click="$emit('cancel')">Deseleziona</button>
  </div>
</template>
