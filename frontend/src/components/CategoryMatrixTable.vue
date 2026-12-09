<script setup lang="ts">
import CategoryDot from '@/components/ui/CategoryDot.vue'
import { formatMonth } from '@/lib/date'
import type { CategoryMatrix } from '@/types/reports'

defineProps<{ title: string; matrix: CategoryMatrix; currency: string }>()

// Valuta nel titolo, celle solo numeriche; lo zero è un trattino per far risaltare i valori.
const number = new Intl.NumberFormat('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const cell = (value: string) => (parseFloat(value) ? number.format(parseFloat(value)) : '–')
</script>

<template>
  <section class="report-matrix">
    <h2 class="font-semibold text-slate-900">{{ title }} per categoria e mese ({{ currency }})</h2>
    <table v-if="matrix.rows.length" class="mt-2 w-full border-collapse text-[9px] leading-tight">
      <thead>
        <tr class="border-b border-slate-300 text-slate-500">
          <th scope="col" class="py-1 pr-2 text-left font-medium">Categoria</th>
          <th v-for="p in matrix.periods" :key="p" scope="col" class="px-1 py-1 text-right font-medium">
            {{ formatMonth(p) }}
          </th>
          <th scope="col" class="py-1 pl-2 text-right font-semibold text-slate-900">Totale</th>
        </tr>
      </thead>
      <tbody
        v-for="row in matrix.rows"
        :key="row.category_id ?? 'none'"
        class="break-inside-avoid border-b border-slate-200"
      >
        <tr class="font-semibold text-slate-900">
          <th scope="row" class="py-1 pr-2 text-left">
            <span class="inline-flex items-center gap-1.5"
              ><CategoryDot :color="row.category_color" />{{ row.category_name }}</span
            >
          </th>
          <td v-for="(v, i) in row.values" :key="i" class="num px-1 py-1 text-right">{{ cell(v) }}</td>
          <td class="num py-1 pl-2 text-right">{{ cell(row.total) }}</td>
        </tr>
        <tr
          v-for="child in row.children"
          :key="`${child.category_id}-${child.category_name}`"
          class="text-slate-600"
        >
          <th scope="row" class="py-0.5 pr-2 pl-4 text-left font-normal">{{ child.category_name }}</th>
          <td v-for="(v, i) in child.values" :key="i" class="num px-1 py-0.5 text-right">{{ cell(v) }}</td>
          <td class="num py-0.5 pl-2 text-right">{{ cell(child.total) }}</td>
        </tr>
      </tbody>
      <tfoot>
        <tr class="border-t-2 border-slate-400 font-semibold text-slate-900">
          <th scope="row" class="py-1 pr-2 text-left">Totale</th>
          <td v-for="(v, i) in matrix.totals" :key="i" class="num px-1 py-1 text-right">{{ cell(v) }}</td>
          <td class="num py-1 pl-2 text-right">{{ cell(matrix.total) }}</td>
        </tr>
      </tfoot>
    </table>
    <p v-else class="mt-2 text-xs text-slate-500">Nessun movimento nel periodo.</p>
  </section>
</template>
