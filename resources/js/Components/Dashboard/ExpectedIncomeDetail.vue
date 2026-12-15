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
 * Everything still expected to come in this year, one line per invoice,
 * rate or job, with filters. Unsure lines (open jobs with a payment day)
 * are shown dashed and counted apart.
 */
const props = defineProps({
  income: { type: Object, required: true },
  kind: { type: String, default: '' },
})

const emit = defineEmits(['close'])
const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()

const certainty = ref('all')
const kindFilter = ref(props.kind)
const group = ref('')
const person = ref('')
const status = ref('')
const due = ref('')
const search = ref('')
const overdueOnly = ref(false)
const sort = ref('date')

watch(() => props.kind, (k) => { kindFilter.value = k })

const rows = computed(() => props.income.rows ?? [])
const groups = computed(() => [...new Set(rows.value.map((r) => r.group).filter(Boolean))].sort())
const people = computed(() => [...new Set(rows.value.flatMap((r) => (r.people ?? []).map((p) => p.name)).filter(Boolean))].sort())
const statuses = computed(() => [...new Set(rows.value.map((r) => r.status).filter(Boolean))])
const months = computed(() => [...new Set(rows.value.map((r) => (r.date ?? '').slice(0, 7)).filter(Boolean))].sort())

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  const list = rows.value.filter((r) =>
    (certainty.value === 'all' || (certainty.value === 'sure') === r.sure)
    && (!kindFilter.value || r.kind === kindFilter.value)
    && (!group.value || r.group === group.value)
    && (!person.value || (r.people ?? []).some((p) => p.name === person.value))
    && (!status.value || r.status === status.value)
    && (!due.value || (r.date ?? '').startsWith(due.value))
    && (!overdueOnly.value || r.overdue)
    && (!q || [r.label, r.customer, r.job].filter(Boolean).join(' ').toLowerCase().includes(q))
  )
  return sort.value === 'amount'
    ? [...list].sort((a, b) => Number(b.amount) - Number(a.amount))
    : list
})
const total = computed(() => filtered.value.filter((r) => r.sure).reduce((s, r) => s + Number(r.amount), 0))
const unsure = computed(() => filtered.value.filter((r) => !r.sure).reduce((s, r) => s + Number(r.amount), 0))

function statusLabel(row) {
  return row.status === 'invoiced' && row.kind !== 'job' && row.kind !== 'pending' ? t('dash_status_invoice_open') : t('project_status_' + row.status)
}
const selectClass = 'rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs'
</script>

<template>
  <Card>
    <CardHeader>
      <div class="flex items-start justify-between gap-2">
        <div>
          <CardTitle>{{ t('dash_income_detail_title') }}</CardTitle>
          <CardDescription>{{ t('dash_income_detail_desc') }}</CardDescription>
        </div>
        <button type="button" class="rounded p-1 hover:bg-[hsl(var(--muted))]" :aria-label="t('close')" @click="emit('close')"><X class="h-4 w-4" /></button>
      </div>
      <div class="mt-2 flex flex-wrap items-center gap-2">
        <div class="inline-flex overflow-hidden rounded-md border border-[hsl(var(--border))] text-xs">
          <button
            v-for="c in ['all', 'sure', 'unsure']"
            :key="c"
            type="button"
            :class="['px-2 py-1', certainty === c ? 'bg-[hsl(var(--primary))] text-[hsl(var(--primary-foreground))]' : 'hover:bg-[hsl(var(--muted))]']"
            @click="certainty = c"
          >{{ t('dash_certainty_' + c) }}</button>
        </div>
        <select v-model="kindFilter" :class="selectClass">
          <option value="">{{ t('dash_filter_all_kinds') }}</option>
          <option v-for="k in ['invoice', 'job', 'installment', 'pending']" :key="k" :value="k">{{ t('dash_income_' + k) }}</option>
        </select>
        <select v-if="groups.length" v-model="group" :class="selectClass">
          <option value="">{{ t('dash_filter_all_groups') }}</option>
          <option v-for="g in groups" :key="g" :value="g">{{ g }}</option>
        </select>
        <select v-if="people.length" v-model="person" :class="selectClass">
          <option value="">{{ t('dash_filter_all_people') }}</option>
          <option v-for="p in people" :key="p" :value="p">{{ p }}</option>
        </select>
        <select v-model="status" :class="selectClass">
          <option value="">{{ t('dash_filter_all_status') }}</option>
          <option v-for="s in statuses" :key="s" :value="s">{{ s === 'invoiced' ? t('dash_status_invoice_open') : t('project_status_' + s) }}</option>
        </select>
        <select v-model="due" :class="selectClass">
          <option value="">{{ t('dash_filter_all_months') }}</option>
          <option v-for="m in months" :key="m" :value="m">{{ m }}</option>
        </select>
        <input v-model="search" type="search" :placeholder="t('dash_search_income')" :class="[selectClass, 'w-44']">
        <label class="inline-flex items-center gap-1 text-xs"><input v-model="overdueOnly" type="checkbox">{{ t('dash_overdue_only') }}</label>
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
              <th class="py-1 pr-2">{{ t('status') }}</th>
              <th class="py-1 pr-2">{{ t('dash_col_payment_date') }}</th>
              <th class="py-1 pr-2">{{ t('dash_col_people') }}</th>
              <th class="py-1 text-right">{{ t('dash_col_net') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, i) in filtered"
              :key="row.href + i"
              :class="['border-t', row.sure ? 'border-[hsl(var(--border))]' : 'border-dashed border-[hsl(var(--border))] text-[hsl(var(--muted-foreground))]']"
            >
              <td class="py-1 pr-2">
                <Link :href="row.href" class="hover:underline">{{ row.label }}</Link>
                <span v-if="row.customer" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">{{ row.customer }}</span>
                <span v-if="row.job && row.kind !== 'job' && row.kind !== 'pending'" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">{{ row.job }}</span>
              </td>
              <td class="py-1 pr-2 text-xs">{{ statusLabel(row) }}<span v-if="!row.sure"> ({{ t('dash_certainty_unsure') }})</span></td>
              <td :class="['whitespace-nowrap py-1 pr-2 text-xs', row.overdue ? 'text-red-600 dark:text-red-400' : '']">{{ row.date ? formatDate(row.date) : t('dash_no_date') }}</td>
              <td class="py-1 pr-2 text-xs">{{ (row.people ?? []).map((p) => p.name).join(', ') }}</td>
              <td class="whitespace-nowrap py-1 text-right tabular-nums">{{ formatCurrency(row.amount) }}</td>
            </tr>
            <tr v-if="!filtered.length"><td colspan="5" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</td></tr>
          </tbody>
          <tfoot>
            <tr class="border-t border-[hsl(var(--border))] font-semibold">
              <td colspan="4" class="py-1">{{ t('total') }}</td>
              <td class="py-1 text-right tabular-nums">{{ formatCurrency(total) }}</td>
            </tr>
            <tr v-if="unsure" class="text-xs text-[hsl(var(--muted-foreground))]">
              <td colspan="4" class="py-1">{{ t('dash_unsure_apart') }}</td>
              <td class="py-1 text-right tabular-nums">{{ formatCurrency(unsure) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </CardContent>
  </Card>
</template>
