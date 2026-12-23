<script setup>
import { computed } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'

/**
 * The whole firm on top of the person page: income over expenses on the
 * same scale, split like the rows of the two cards below, and what is left.
 * A click on a part asks the page to jump to its row.
 *
 * income, expenses: the groups of the cards below, unfiltered.
 */
const props = defineProps({
  period: { type: String, required: true },
  income: { type: Array, required: true },
  expenses: { type: Array, required: true },
})
const emit = defineEmits(['select'])

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

function parts(groups) {
  return groups.map((g) => ({
    key: g.key,
    short: g.short,
    color: g.color,
    amount: g.items.reduce((s, i) => s + (Number(i.total) || 0), 0),
  }))
}

const rows = computed(() => {
  const list = [
    { side: 'income', label: t('dash_pp_firm_income'), parts: parts(props.income), class: 'text-green-700 dark:text-green-400' },
    { side: 'expenses', label: t('dash_pp_firm_expenses'), parts: parts(props.expenses), class: 'text-red-700 dark:text-red-400' },
  ].map((r) => ({ ...r, total: r.parts.reduce((s, p) => s + p.amount, 0), shown: r.parts.filter((p) => p.amount > 0) }))
  // Both bars on the scale of the longer one.
  const drawn = (r) => r.shown.reduce((s, p) => s + p.amount, 0)
  const scale = Math.max(...list.map(drawn), 0)
  return list.map((r) => ({
    ...r,
    shown: r.shown.map((p) => ({ ...p, width: `${scale > 0 ? (p.amount / scale) * 100 : 0}%` })),
  }))
})

const incomeTotal = computed(() => rows.value[0].total)
const result = computed(() => Math.round((incomeTotal.value - rows.value[1].total) * 100) / 100)
const resultNote = computed(() => (incomeTotal.value > 0 && result.value >= 0
  ? t('dash_pp_firm_result_left', { pct: Math.round((result.value / incomeTotal.value) * 100) })
  : t('dash_pp_firm_result_desc')))

const grid = 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 sm:grid-cols-[110px_minmax(0,1fr)_150px]'
</script>

<template>
  <Card>
    <CardContent class="pt-6">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="text-[17px] font-semibold">{{ t('dash_pp_firm_title') }}</h2>
        <span class="text-xs text-[hsl(var(--muted-foreground))]">{{ period }} · {{ t('dash_pp_firm_note') }}</span>
      </div>

      <div v-for="r in rows" :key="r.side" :class="[grid, 'mt-2.5']">
        <div class="text-[13px] font-semibold">{{ r.label }}</div>
        <div class="order-last col-span-2 min-w-0 sm:order-none sm:col-span-1">
          <div class="flex h-[22px] overflow-hidden rounded-md bg-[hsl(var(--muted))]">
            <button
              v-for="p in r.shown"
              :key="p.key"
              type="button"
              class="h-full hover:opacity-80"
              :style="{ width: p.width, background: p.color }"
              :title="`${p.short}: ${formatCurrency(p.amount)}`"
              :aria-label="`${r.label}, ${p.short}: ${formatCurrency(p.amount)}`"
              @click="emit('select', r.side, p.key)"
            />
          </div>
          <div class="mt-1 flex flex-wrap gap-x-3.5 gap-y-1 text-[11px]">
            <button v-for="p in r.shown" :key="p.key" type="button" class="inline-flex items-center gap-1.5 hover:underline" @click="emit('select', r.side, p.key)">
              <span aria-hidden="true" class="h-[9px] w-[9px] rounded-sm" :style="{ background: p.color }" />{{ p.short }}
            </button>
          </div>
        </div>
        <div :class="['whitespace-nowrap text-right text-lg font-bold tabular-nums', r.class]">{{ formatCurrency(r.total) }}</div>
      </div>

      <div :class="[grid, 'mt-3 border-t border-[hsl(var(--border))] pt-2.5']">
        <div class="text-[13px] font-bold">{{ t('dash_pp_firm_result') }}</div>
        <div class="order-last col-span-2 text-xs text-[hsl(var(--muted-foreground))] sm:order-none sm:col-span-1">{{ resultNote }}</div>
        <div :class="['whitespace-nowrap text-right text-xl font-bold tabular-nums', result < 0 ? 'text-red-700 dark:text-red-400' : 'text-green-700 dark:text-green-400']">{{ result > 0 ? '+ ' : '' }}{{ formatCurrency(result) }}</div>
      </div>
      <p class="mt-2 text-[11px] text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_firm_hint') }}</p>
    </CardContent>
  </Card>
</template>
