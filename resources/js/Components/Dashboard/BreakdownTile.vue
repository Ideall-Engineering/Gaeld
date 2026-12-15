<script setup>
import Card from '@/Components/UI/Card.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { ChevronRight } from 'lucide-vue-next'
import { useFormatters } from '@/lib/useFormatters'

/**
 * A dashboard tile: a title, the total and the lines it is made of. Each line
 * can open a detail view; dashed lines are shown but not counted.
 */
defineProps({
  title: { type: String, required: true },
  total: { type: [String, Number], default: null },
  totalClass: { type: String, default: '' },
  rows: { type: Array, default: () => [] },
  hint: { type: String, default: '' },
})

const emit = defineEmits(['open'])
const { formatCurrency } = useFormatters()

function negative(value) {
  return Number(value) < 0
}
</script>

<template>
  <Card class="flex flex-col">
    <CardContent class="flex flex-1 flex-col pt-5">
      <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ title }}</p>
      <p v-if="total !== null" :class="['mt-1 whitespace-nowrap text-2xl font-bold tabular-nums', totalClass]">{{ formatCurrency(total) }}</p>
      <ul v-if="rows.length" class="mt-3 space-y-0.5 text-xs">
        <li v-for="row in rows" :key="row.key">
          <component
            :is="row.open ? 'button' : 'div'"
            type="button"
            :class="[
              'flex w-full items-center gap-2 rounded px-1 py-0.5 text-left',
              row.open ? 'hover:bg-[hsl(var(--muted))]' : '',
              row.dashed ? 'border border-dashed border-[hsl(var(--border))] text-[hsl(var(--muted-foreground))]' : '',
              row.strong ? 'font-semibold' : '',
            ]"
            @click="row.open && emit('open', row.open)"
          >
            <span class="flex-1 truncate" :title="row.label">{{ row.label }}</span>
            <span :class="['shrink-0 whitespace-nowrap tabular-nums', negative(row.amount) ? 'text-red-600 dark:text-red-400' : '']">{{ formatCurrency(row.amount) }}</span>
            <ChevronRight v-if="row.open" class="h-3 w-3 shrink-0 text-[hsl(var(--muted-foreground))]" />
          </component>
        </li>
      </ul>
      <p v-if="hint" class="mt-auto pt-2 text-[11px] text-[hsl(var(--muted-foreground))]">{{ hint }}</p>
    </CardContent>
  </Card>
</template>
