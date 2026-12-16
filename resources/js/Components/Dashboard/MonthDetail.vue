<script setup>
import { computed, ref, watch } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { Link } from '@inertiajs/vue3'
import { X } from 'lucide-vue-next'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { intlLocale } from '@/lib/utils'

/**
 * One month in detail: what was booked as revenue and as expenses, as two
 * lists, and beside it what is still expected in that month. The lists can be
 * narrowed to chart categories and by a search over name, description and
 * account; the totals follow what is shown.
 */
const props = defineProps({
  month: { type: String, required: true },
  isSelected: { type: Boolean, default: false },
  expectedIncome: { type: Array, default: () => [] },
  expectedExpenses: { type: Array, default: () => [] },
})

const emit = defineEmits(['clear'])
const { t } = useTranslations()
const { formatCurrency, formatDate, locale } = useFormatters()

const data = ref(null)
const state = ref('loading')

async function load() {
  state.value = 'loading'
  try {
    const response = await fetch(`/dashboard/month?month=${props.month}`, { headers: { Accept: 'application/json' } })
    if (!response.ok) throw new Error(String(response.status))
    data.value = await response.json()
    state.value = 'ready'
  } catch {
    state.value = 'error'
  }
}
watch(() => props.month, load, { immediate: true })

const title = computed(() => {
  const [y, m] = props.month.split('-').map(Number)
  return new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1))
})

function sum(list) {
  return list.reduce((total, row) => total + Number(row.amount), 0)
}

// The chart categories, as the server names them; the fallback keeps the
// filter working against an older payload.
const categories = computed(() => {
  const by = data.value?.categories ?? { revenue: ['jobs', 'material', 'other'], expenses: ['wages', 'rent', 'other'] }
  return [
    ...by.revenue.map((key) => ({ side: 'revenue', key })),
    ...by.expenses.map((key) => ({ side: 'expenses', key })),
  ]
})
const categoryId = (side, key) => `${side}:${key}`

// No category chosen means all of them.
const chosen = ref(new Set())
const search = ref('')
function toggleCategory(c) {
  const next = new Set(chosen.value)
  const key = categoryId(c.side, c.key)
  next.has(key) ? next.delete(key) : next.add(key)
  chosen.value = next
}
const filtering = computed(() => chosen.value.size > 0 || search.value.trim() !== '')

function matches(side, row, texts) {
  // Expected income is what jobs still bring, as in the chart.
  const category = row.category ?? (side === 'revenue' ? 'jobs' : 'other')
  if (chosen.value.size && !chosen.value.has(categoryId(side, category))) return false
  const needle = search.value.trim().toLowerCase()
  if (!needle) return true
  return texts.some((text) => String(text ?? '').toLowerCase().includes(needle))
}
const bookedTexts = (r) => [r.description, r.reference, r.account_code, r.account_name, `${r.account_code} ${r.account_name}`]
const expectedTexts = (r) => [r.label, r.job, r.person, r.block, r.account, r.source ? t('dash_expected_src_' + r.source) : null]

const income = computed(() => (data.value?.revenue ?? []).filter((r) => matches('revenue', r, bookedTexts(r))))
const expenses = computed(() => (data.value?.expenses ?? []).filter((r) => matches('expenses', r, bookedTexts(r))))
const inMonth = (row) => (row.date ?? '').startsWith(props.month)
const incomeExpected = computed(() => props.expectedIncome.filter((r) => r.sure && inMonth(r) && matches('revenue', r, expectedTexts(r))))
const expensesExpected = computed(() => props.expectedExpenses.filter((r) => r.in_result && inMonth(r) && matches('expenses', r, expectedTexts(r))))

function reset() {
  chosen.value = new Set()
  search.value = ''
  if (props.isSelected) emit('clear')
}

const lists = computed(() => [
  { key: 'income', title: t('dash_month_income'), rows: income.value, expected: incomeExpected.value, tone: 'text-green-700 dark:text-green-400' },
  { key: 'expenses', title: t('dash_month_expenses'), rows: expenses.value, expected: expensesExpected.value, tone: 'text-red-600 dark:text-red-400' },
])
</script>

<template>
  <Card>
    <CardHeader>
      <div class="flex items-start justify-between gap-2">
        <div>
          <CardTitle>{{ title }}</CardTitle>
          <CardDescription>{{ isSelected ? t('dash_month_selected') : t('dash_month_current') }}</CardDescription>
        </div>
        <button v-if="isSelected || filtering" type="button" class="inline-flex shrink-0 items-center gap-1 rounded-md bg-[hsl(var(--muted))] px-2 py-1 text-xs" @click="reset">
          <X class="h-3 w-3" />{{ t('clear_filter') }}
        </button>
      </div>
      <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
        <template v-for="(c, i) in categories" :key="categoryId(c.side, c.key)">
          <span v-if="i > 0 && c.side !== categories[i - 1].side" class="mx-1 h-4 w-px bg-[hsl(var(--border))]" aria-hidden="true" />
          <button
            type="button"
            :aria-pressed="chosen.has(categoryId(c.side, c.key))"
            :class="['rounded-full border px-2 py-0.5', chosen.has(categoryId(c.side, c.key))
              ? 'border-transparent bg-[hsl(var(--primary))] text-[hsl(var(--primary-foreground))]'
              : 'border-[hsl(var(--border))] hover:bg-[hsl(var(--muted))]']"
            @click="toggleCategory(c)"
          >{{ t(`dash_cat_${c.side}_${c.key}`) }}</button>
        </template>
        <input
          v-model="search"
          type="search"
          :placeholder="t('dash_month_search')"
          :aria-label="t('dash_month_search')"
          class="ml-auto w-56 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs"
        >
      </div>
      <div v-if="state === 'ready'" class="mt-2 flex flex-wrap gap-4 text-sm">
        <span>{{ t('dash_month_income') }} <strong class="tabular-nums text-green-700 dark:text-green-400">{{ formatCurrency(sum(income)) }}</strong></span>
        <span>{{ t('dash_month_expenses') }} <strong class="tabular-nums text-red-600 dark:text-red-400">{{ formatCurrency(sum(expenses)) }}</strong></span>
        <span>{{ t('dash_chart_result') }} <strong class="tabular-nums">{{ formatCurrency(sum(income) - sum(expenses)) }}</strong></span>
      </div>
    </CardHeader>
    <CardContent>
      <p v-if="state === 'loading'" class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('loading') }}</p>
      <p v-else-if="state === 'error'" class="text-sm text-red-600">{{ t('dash_load_error') }}</p>
      <div v-else class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <div v-for="list in lists" :key="list.key">
          <h3 :class="['mb-1 text-sm font-semibold', list.tone]">{{ list.title }}</h3>
          <table class="w-full text-sm">
            <thead class="text-left text-xs text-[hsl(var(--muted-foreground))]">
              <tr>
                <th class="py-1 pr-2">{{ t('date') }}</th>
                <th class="py-1 pr-2">{{ t('description') }}</th>
                <th class="py-1 pr-2">{{ t('dash_col_account') }}</th>
                <th class="py-1 text-right">{{ t('amount') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, i) in list.rows" :key="row.entry_id + '-' + i" class="border-t border-[hsl(var(--border))]">
                <td class="whitespace-nowrap py-1 pr-2 text-xs">{{ formatDate(row.date) }}</td>
                <td class="py-1 pr-2"><Link :href="`/accounting/journal-entries/${row.entry_id}`" class="hover:underline">{{ row.description || row.reference || '' }}</Link></td>
                <td class="py-1 pr-2 text-xs text-[hsl(var(--muted-foreground))]">{{ row.account_code }} {{ row.account_name }}</td>
                <td class="whitespace-nowrap py-1 text-right tabular-nums">{{ formatCurrency(row.amount) }}</td>
              </tr>
              <tr v-if="!list.rows.length"><td colspan="4" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</td></tr>
              <tr v-for="(row, i) in list.expected" :key="'e' + i" class="border-t border-dashed border-[hsl(var(--border))] text-[hsl(var(--muted-foreground))]">
                <td class="whitespace-nowrap py-1 pr-2 text-xs">{{ row.date ? formatDate(row.date) : '' }}</td>
                <td class="py-1 pr-2">{{ row.label || row.job || t('dash_expected_src_' + row.source) }} <span class="text-xs">({{ t('dash_legend_expected') }})</span></td>
                <td class="py-1 pr-2 text-xs">{{ row.account ?? '' }}</td>
                <td class="whitespace-nowrap py-1 text-right tabular-nums">{{ formatCurrency(row.amount) }}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="border-t border-[hsl(var(--border))] font-semibold">
                <td colspan="3" class="py-1">{{ t('total') }}</td>
                <td class="py-1 text-right tabular-nums">{{ formatCurrency(sum(list.rows)) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
    </CardContent>
  </Card>
</template>
