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

/**
 * Everything still expected to go out this year, one line per salary,
 * recurring expense, open expense, acquisition, block rest or VAT payment,
 * with filters.
 */
const props = defineProps({
  expenses: { type: Object, required: true },
  group: { type: String, default: '' },
})

const emit = defineEmits(['close'])
const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()

const kind = ref('all')
const groupFilter = ref(props.group)
const source = ref('')
const person = ref('')
const block = ref('')
const due = ref('')
const search = ref('')
const overdueOnly = ref(false)
const withVat = ref(true)
const sort = ref('date')

watch(() => props.group, (g) => { groupFilter.value = g })

const rows = computed(() => props.expenses.rows ?? [])
const sources = computed(() => [...new Set(rows.value.map((r) => r.source))])
const people = computed(() => [...new Set(rows.value.map((r) => r.person).filter(Boolean))].sort())
const blocks = computed(() => [...new Set(rows.value.map((r) => r.block).filter(Boolean))].sort())
const months = computed(() => [...new Set(rows.value.map((r) => (r.date ?? '').slice(0, 7)).filter(Boolean))].sort())

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  const list = rows.value.filter((r) =>
    (kind.value === 'all' || (kind.value === 'fixed') === r.fixed)
    && (!groupFilter.value || r.group === groupFilter.value)
    && (!source.value || r.source === source.value)
    && (!person.value || r.person === person.value)
    && (!block.value || r.block === block.value)
    && (!due.value || (r.date ?? '').startsWith(due.value))
    && (!overdueOnly.value || r.overdue)
    && (withVat.value || r.source !== 'vat')
    && (!q || [r.label, r.account, r.person, r.block].filter(Boolean).join(' ').toLowerCase().includes(q))
  )
  return sort.value === 'amount'
    ? [...list].sort((a, b) => Number(b.amount) - Number(a.amount))
    : list
})
const total = computed(() => filtered.value.reduce((s, r) => s + Number(r.amount), 0))

function label(row) {
  if (row.source === 'vat') return t('dash_expected_vat_' + (row.label ?? 'open'))
  return row.label || (row.account ? `${t('dash_expected_src_' + row.source)} ${row.account}` : t('dash_expected_src_' + row.source))
}
const selectClass = 'rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs'
</script>

<template>
  <Card>
    <CardHeader>
      <div class="flex items-start justify-between gap-2">
        <div>
          <CardTitle>{{ t('dash_expenses_detail_title') }}</CardTitle>
          <CardDescription>{{ t('dash_expenses_detail_desc') }}</CardDescription>
        </div>
        <button type="button" class="rounded p-1 hover:bg-[hsl(var(--muted))]" :aria-label="t('close')" @click="emit('close')"><X class="h-4 w-4" /></button>
      </div>
      <div class="mt-2 flex flex-wrap items-center gap-2">
        <div class="inline-flex overflow-hidden rounded-md border border-[hsl(var(--border))] text-xs">
          <button
            v-for="k in ['all', 'fixed', 'variable']"
            :key="k"
            type="button"
            :class="['px-2 py-1', kind === k ? 'bg-[hsl(var(--primary))] text-[hsl(var(--primary-foreground))]' : 'hover:bg-[hsl(var(--muted))]']"
            @click="kind = k"
          >{{ t('dash_kind_' + k) }}</button>
        </div>
        <select v-model="groupFilter" :class="selectClass">
          <option value="">{{ t('dash_filter_all_groups') }}</option>
          <option v-for="g in ['fixed', 'open', 'acquisition', 'block', 'vat']" :key="g" :value="g">{{ t('dash_expenses_' + g) }}</option>
        </select>
        <select v-model="source" :class="selectClass">
          <option value="">{{ t('dash_filter_all_sources') }}</option>
          <option v-for="s in sources" :key="s" :value="s">{{ t('dash_expected_src_' + s) }}</option>
        </select>
        <select v-if="people.length" v-model="person" :class="selectClass">
          <option value="">{{ t('dash_filter_all_people') }}</option>
          <option v-for="p in people" :key="p" :value="p">{{ p }}</option>
        </select>
        <select v-if="blocks.length" v-model="block" :class="selectClass">
          <option value="">{{ t('dash_filter_all_blocks') }}</option>
          <option v-for="b in blocks" :key="b" :value="b">{{ b }}</option>
        </select>
        <select v-model="due" :class="selectClass">
          <option value="">{{ t('dash_filter_all_months') }}</option>
          <option v-for="m in months" :key="m" :value="m">{{ m }}</option>
        </select>
        <input v-model="search" type="search" :placeholder="t('dash_search')" :class="[selectClass, 'w-40']">
        <label class="inline-flex items-center gap-1 text-xs"><input v-model="overdueOnly" type="checkbox">{{ t('dash_overdue_only') }}</label>
        <label class="inline-flex items-center gap-1 text-xs"><input v-model="withVat" type="checkbox">{{ t('dash_with_vat') }}</label>
        <select v-model="sort" :class="[selectClass, 'ml-auto']">
          <option value="date">{{ t('dash_sort_date') }}</option>
          <option value="amount">{{ t('dash_sort_amount') }}</option>
        </select>
      </div>
    </CardHeader>
    <CardContent>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="text-left text-xs text-[hsl(var(--muted-foreground))]">
            <tr>
              <th class="py-1 pr-2">{{ t('dash_col_item') }}</th>
              <th class="py-1 pr-2">{{ t('dash_col_source') }}</th>
              <th class="py-1 pr-2">{{ t('date') }}</th>
              <th class="py-1 pr-2">{{ t('dash_col_borne_by') }}</th>
              <th class="py-1 text-right">{{ t('amount') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in filtered" :key="i" class="border-t border-[hsl(var(--border))]">
              <td class="py-1 pr-2">
                <Link v-if="row.href" :href="row.href" class="hover:underline">{{ label(row) }}</Link>
                <span v-else>{{ label(row) }}</span>
                <span v-if="!row.in_result" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">({{ t('dash_payment_only') }})</span>
              </td>
              <td class="py-1 pr-2 text-xs">{{ t('dash_expected_src_' + row.source) }}</td>
              <td :class="['whitespace-nowrap py-1 pr-2 text-xs', row.overdue ? 'text-red-600 dark:text-red-400' : '']">{{ row.date ? formatDate(row.date) : t('dash_no_date') }}</td>
              <td class="py-1 pr-2 text-xs">{{ row.person ?? row.block ?? '' }}</td>
              <td class="whitespace-nowrap py-1 text-right tabular-nums">{{ formatCurrency(row.amount) }}</td>
            </tr>
            <tr v-if="!filtered.length"><td colspan="5" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</td></tr>
          </tbody>
          <tfoot>
            <tr class="border-t border-[hsl(var(--border))] font-semibold">
              <td colspan="4" class="py-1">{{ t('total') }}</td>
              <td class="py-1 text-right tabular-nums">{{ formatCurrency(total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </CardContent>
  </Card>
</template>
