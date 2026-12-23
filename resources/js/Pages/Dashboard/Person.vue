<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import FirmCompareCard from '@/Components/Dashboard/FirmCompareCard.vue'
import MultiFilter from '@/Components/Dashboard/MultiFilter.vue'
import PersonSplitCard from '@/Components/Dashboard/PersonSplitCard.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { ArrowLeft, X } from 'lucide-vue-next'

/**
 * One person on a page of their own, for the year taken over from the
 * dashboard: the firm's income against its expenses, what everyone worked on, what costs each bears, and an
 * overview of the person with their play.
 */
const props = defineProps({
  year: { type: Number, required: true },
  currentYear: { type: Number, required: true },
  person: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  work: { type: Array, default: () => [] },
  costs: { type: Array, default: () => [] },
})

const { t } = useTranslations()
const { formatCurrency, intlMonthName } = useFormatters()

function num(value) {
  const n = Number(value)
  return Number.isFinite(n) ? n : 0
}

function url(employeeId, year = props.year) {
  return `/dashboard/people/${encodeURIComponent(employeeId)}?year=${year}`
}

const years = computed(() => {
  const list = []
  for (let y = props.currentYear + 1; y >= props.currentYear - 4; y--) list.push(y)
  if (!list.includes(props.year)) list.push(props.year)
  return list
})

function changeYear(event) {
  router.get(url(props.person.employee_id, event.target.value))
}

const period = computed(() => t('dash_pp_year', { year: props.year }))
const current = computed(() => String(props.person.employee_id))

// Colours: light for what is shared, darker per person.
const EARNED = { shared: '#86efac', people: ['#16a34a', '#166534', '#0d9488', '#4d7c0f'] }
const SPENT = { wages: '#450a0a', shared: '#fca5a5', people: ['#dc2626', '#7f1d1d', '#ea580c', '#be123c'] }

function day(date) {
  if (!date) return ''
  const [, m, d] = String(date).slice(0, 10).split('-')
  return `${d}.${m}.`
}

/** "50 / 50": each person's part of an item, in the order of the columns. */
function split(parts) {
  const total = Object.values(parts).reduce((s, v) => s + num(v), 0)
  if (!total) return ''
  return props.people.filter((p) => num(parts[p.employee_id]) !== 0).map((p) => Math.round((num(parts[p.employee_id]) / total) * 100)).join(' / ')
}

function onlyOwner(parts) {
  const ids = Object.keys(parts).filter((id) => num(parts[id]) !== 0)
  return ids.length === 1 ? ids[0] : null
}

const segmentClass = (active) => ['rounded-md px-2.5 py-1', active ? 'bg-[hsl(var(--foreground))] text-[hsl(var(--background))]' : 'text-[hsl(var(--foreground))]']
const inputClass = 'min-w-44 max-w-64 flex-1 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2.5 py-1 text-xs'

// ── Erarbeitet: wer hat was erarbeitet ───────────────────────────────

const workFrom = ref('all')
const workStates = ref([])
const workCustomers = ref([])
const workSearch = ref('')

const stateOptions = computed(() => ['working', 'invoiced', 'paid', 'overdue'].map((v) => ({ value: v, label: t('dash_pp_state_' + v) })))
const customerOptions = computed(() => [...new Set(props.work.map((j) => j.customer).filter(Boolean))].sort().map((c) => ({ value: c, label: c })))

function matchesFrom(parts, shared, from) {
  if (from === 'all') return true
  if (from === 'shared') return shared
  return !shared && onlyOwner(parts) === from
}

const jobs = computed(() => {
  const q = workSearch.value.trim().toLowerCase()
  return props.work
    .filter((j) => matchesFrom(j.parts, j.shared, workFrom.value))
    .filter((j) => !workStates.value.length || workStates.value.some((s) => (s === 'overdue' ? j.overdue : j.state === s)))
    .filter((j) => !workCustomers.value.length || workCustomers.value.includes(j.customer))
    .filter((j) => !q || [j.code, j.name, j.customer].filter(Boolean).join(' ').toLowerCase().includes(q))
})

const badgeClass = {
  paid: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
  invoiced: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
  open: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
  overdue: 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
  working: 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
  expected: 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
}

function jobItem(j) {
  const notes = []
  if (j.shared) notes.push(split(j.parts))
  if (j.state === 'working') notes.push(t('dash_pp_no_invoice'))
  else if (j.invoiced_on) notes.push(t('dash_pp_invoice_on', { date: day(j.invoiced_on) }))
  if (j.state === 'paid' && j.paid_on) notes.push(t('dash_pp_paid_on', { date: day(j.paid_on) }))
  if (j.state === 'invoiced' && j.due_on) notes.push(t('dash_pp_due_on', { date: day(j.due_on) }))
  const state = j.overdue ? 'overdue' : j.state
  return {
    key: `job-${j.id}`,
    label: [j.code, j.name, j.customer].filter(Boolean).join(' '),
    href: `/projects/${j.id}/report`,
    badge: t('dash_pp_badge_' + state),
    badgeClass: badgeClass[state],
    note: notes.filter(Boolean).join(' · '),
    total: j.total,
    parts: j.parts,
  }
}

const groupWork = (list) => [
  {
    key: 'shared',
    label: t('dash_pp_work_shared'),
    short: t('dash_pp_short_shared'),
    desc: t(props.people.length === 2 ? 'dash_pp_work_shared_desc_two' : 'dash_pp_work_shared_desc'),
    color: EARNED.shared,
    items: list.filter((j) => j.shared).map(jobItem),
  },
  ...props.people.map((p, i) => ({
    key: String(p.employee_id),
    label: t('dash_pp_work_by', { name: p.name }),
    short: p.name,
    desc: t('dash_pp_work_by_desc', { name: p.name }),
    color: EARNED.people[i % EARNED.people.length],
    items: list.filter((j) => !j.shared && onlyOwner(j.parts) === String(p.employee_id)).map(jobItem),
  })),
]
const workGroups = computed(() => groupWork(jobs.value))

// ── Ausgaben: wer trägt was ──────────────────────────────────────────

const costBy = ref('all')
const costKinds = ref([])
const costPayments = ref([])
const costSearch = ref('')

const kindOptions = computed(() => ['wages', 'jobs', 'acquisitions', 'running', 'assigned'].map((v) => ({ value: v, label: t('dash_pp_kind_' + v) })))
const paymentOptions = computed(() => ['open', 'paid', 'expected'].map((v) => ({ value: v, label: t('dash_pp_payment_' + v) })))

/** "Januar bis November", or the months one by one when some are missing. */
function monthSpan(months) {
  const first = months[0]
  const last = months[months.length - 1]
  if (months.length > 2 && last - first === months.length - 1) {
    return t('dash_pp_wages_span', { from: intlMonthName(first - 1), to: intlMonthName(last - 1) })
  }
  return months.map((m) => intlMonthName(m - 1)).join(', ')
}

function wageLabel(c) {
  if (c.wage === 'social') return t('dash_pp_wages_social')
  return t(c.thirteenth ? 'dash_pp_wages_salary_13' : 'dash_pp_wages_salary', { months: monthSpan(c.months) })
}

const allCosts = computed(() => props.costs.map((c) => (c.kind === 'wages' ? { ...c, label: wageLabel(c) } : c)))

/** Salaries are each person's own: a person filter leaves only their part. */
function costsBy(list, by) {
  if (by === 'all') return list
  return list.flatMap((c) => {
    if (c.kind !== 'wages') return matchesFrom(c.parts, c.shared, by) ? [c] : []
    return num(c.parts[by]) !== 0 ? [{ ...c, parts: { [by]: c.parts[by] }, total: c.parts[by] }] : []
  })
}

const costItems = computed(() => {
  const q = costSearch.value.trim().toLowerCase()
  return costsBy(allCosts.value, costBy.value)
    .filter((c) => !costKinds.value.length || costKinds.value.includes(c.kind))
    .filter((c) => !costPayments.value.length || costPayments.value.includes(c.payment))
    .filter((c) => !q || [c.label, c.note].filter(Boolean).join(' ').toLowerCase().includes(q))
})

function costItem(c) {
  const notes = [t('dash_pp_kind_one_' + c.kind)]
  if (c.kind === 'wages') {
    if (c.wage === 'social') notes.push(monthSpan(c.months))
    if (c.payment === 'expected' && c.date) notes.push(t('dash_pp_due_on', { date: day(c.date) }))
  }
  if (c.shared) notes.push(split(c.parts))
  if (c.note) notes.push(c.note)
  if (c.date && c.kind !== 'wages') notes.push(t('dash_pp_receipt_on', { date: day(c.date) }))
  if (c.payment === 'expected' && c.kind !== 'wages') notes.push(t('dash_pp_still_expected'))
  return {
    key: c.key,
    label: c.label,
    href: c.href,
    badge: t('dash_pp_badge_' + c.payment),
    badgeClass: badgeClass[c.payment],
    note: notes.join(' · '),
    total: c.total,
    parts: c.parts,
  }
}

const groupCosts = (list) => [
  {
    key: 'wages',
    label: t('dash_pp_cost_wages'),
    short: t('dash_pp_kind_wages'),
    desc: t('dash_pp_cost_wages_desc'),
    color: SPENT.wages,
    items: list.filter((c) => c.kind === 'wages').map(costItem),
  },
  {
    key: 'shared',
    label: t('dash_pp_cost_shared'),
    short: t('dash_pp_short_shared'),
    desc: t('dash_pp_cost_shared_desc'),
    color: SPENT.shared,
    items: list.filter((c) => c.shared).map(costItem),
  },
  ...props.people.map((p, i) => ({
    key: String(p.employee_id),
    label: t('dash_pp_cost_by', { name: p.name }),
    short: p.name,
    desc: t('dash_pp_cost_by_desc', { name: p.name }),
    color: SPENT.people[i % SPENT.people.length],
    items: list.filter((c) => c.kind !== 'wages' && !c.shared && onlyOwner(c.parts) === String(p.employee_id)).map(costItem),
  })),
]
const costGroups = computed(() => groupCosts(costItems.value))

// ── Firma gesamt: the same rows without any filter ───────────────────

const firmIncome = computed(() => groupWork(props.work))
const firmExpenses = computed(() => groupCosts(allCosts.value))
const workCard = ref(null)
const costCard = ref(null)
function jump(side, key) {
  (side === 'income' ? workCard : costCard).value?.reveal(key)
}

// Active filters as tags with × to remove.
function tags(defs) {
  return defs.flatMap(({ model, options }) => model.value.map((v) => ({
    key: `${v}`,
    label: options.find((o) => o.value === v)?.label ?? v,
    remove: () => { model.value = model.value.filter((x) => x !== v) },
  })))
}
const workTags = computed(() => tags([{ model: workStates, options: stateOptions.value }, { model: workCustomers, options: customerOptions.value }]))
const costTags = computed(() => tags([{ model: costKinds, options: kindOptions.value }, { model: costPayments, options: paymentOptions.value }]))

// ── Übersicht ────────────────────────────────────────────────────────

const worked = computed(() => num(props.person.worked))
const workedParts = computed(() => [
  { key: 'paid', label: t('dash_pp_paid'), amount: num(props.person.paid), color: '#16a34a' },
  { key: 'invoiced', label: t('dash_pp_invoiced_open'), amount: num(props.person.invoiced_open), color: '#f59e0b' },
  { key: 'open', label: t('dash_pp_not_invoiced'), amount: num(props.person.not_invoiced), color: '#d4d4d8' },
])
const salary = computed(() => num(props.person.planned_items))
const ownCosts = computed(() => num(props.person.own_costs))
const drawn = computed(() => salary.value + ownCosts.value)
const drawnParts = computed(() => [
  { key: 'salary', amount: salary.value, color: '#2563eb' },
  { key: 'other', amount: ownCosts.value, color: '#93c5fd' },
])
function width(amount, of) {
  return of > 0 ? `${Math.max(0, (amount / of) * 100)}%` : '0%'
}
const initial = computed(() => (props.person.name ?? '?').trim().charAt(0).toUpperCase())
const label = 'text-xs font-semibold uppercase tracking-wide text-[hsl(var(--muted-foreground))]'
</script>

<template>
  <AppLayout :title="person.name">
    <div class="mb-5 flex flex-wrap items-center gap-3">
      <Link :href="`/dashboard?year=${year}`" class="inline-flex items-center gap-1 text-sm text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))]">
        <ArrowLeft class="h-4 w-4" /> {{ t('dashboard') }}
      </Link>
      <select
        :value="year"
        class="rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-3 py-1 text-sm font-semibold"
        :aria-label="t('dash_year')"
        @change="changeYear"
      >
        <option v-for="y in years" :key="y" :value="y">{{ t('dash_pp_year', { year: y }) }}</option>
      </select>
      <span class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_year_hint') }}</span>
    </div>

    <div class="flex flex-col gap-5">
      <FirmCompareCard :period="period" :income="firmIncome" :expenses="firmExpenses" @select="jump" />

      <PersonSplitCard
        ref="workCard"
        :title="t('dash_pp_work_title')"
        :period="period"
        :total-label="t('dash_pp_work_total')"
        :groups="workGroups"
        :people="people"
        :current="current"
        :hint="t('dash_pp_work_hint')"
      >
        <template #filters>
          <div class="flex flex-col gap-1.5">
            <div class="flex flex-wrap items-center gap-2.5 text-xs">
              <div class="flex items-center gap-1.5">
                <span class="text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_from') }}</span>
                <div class="inline-flex gap-0.5 rounded-lg bg-[hsl(var(--muted))] p-0.5 font-semibold">
                  <button type="button" :class="segmentClass(workFrom === 'all')" @click="workFrom = 'all'">{{ t('dash_pp_filter_all_short') }}</button>
                  <button type="button" :class="segmentClass(workFrom === 'shared')" @click="workFrom = 'shared'">{{ t('dash_pp_short_shared_cap') }}</button>
                  <button v-for="p in people" :key="p.employee_id" type="button" :class="segmentClass(workFrom === String(p.employee_id))" @click="workFrom = String(p.employee_id)">{{ p.name }}</button>
                </div>
              </div>
              <MultiFilter v-model="workStates" :label="t('dash_pp_col_state')" :options="stateOptions" />
              <MultiFilter v-if="customerOptions.length" v-model="workCustomers" :label="t('dash_pp_customer')" :options="customerOptions" />
              <input v-model="workSearch" type="search" :placeholder="t('dash_pp_search')" :class="inputClass" />
            </div>
            <div v-if="workTags.length" class="flex flex-wrap gap-1.5 text-xs">
              <span v-for="tag in workTags" :key="tag.key" class="inline-flex items-center gap-1 rounded bg-[hsl(var(--muted))] px-1.5 py-0.5">
                {{ tag.label }}
                <button type="button" :aria-label="t('remove')" @click="tag.remove()"><X class="h-3 w-3" /></button>
              </span>
            </div>
          </div>
        </template>
      </PersonSplitCard>

      <PersonSplitCard
        ref="costCard"
        :title="t('dash_pp_cost_title')"
        :period="period"
        :total-label="t('dash_pp_cost_total')"
        :groups="costGroups"
        :people="people"
        :current="current"
        :hint="t('dash_pp_cost_hint', { name: person.name })"
      >
        <template #filters>
          <div class="flex flex-col gap-1.5">
            <div class="flex flex-wrap items-center gap-2.5 text-xs">
              <div class="flex items-center gap-1.5">
                <span class="text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_borne_by') }}</span>
                <div class="inline-flex gap-0.5 rounded-lg bg-[hsl(var(--muted))] p-0.5 font-semibold">
                  <button type="button" :class="segmentClass(costBy === 'all')" @click="costBy = 'all'">{{ t('dash_pp_filter_all_short') }}</button>
                  <button type="button" :class="segmentClass(costBy === 'shared')" @click="costBy = 'shared'">{{ t('dash_pp_short_shared_cap') }}</button>
                  <button v-for="p in people" :key="p.employee_id" type="button" :class="segmentClass(costBy === String(p.employee_id))" @click="costBy = String(p.employee_id)">{{ p.name }}</button>
                </div>
              </div>
              <MultiFilter v-model="costKinds" :label="t('dash_pp_kind')" :options="kindOptions" />
              <MultiFilter v-model="costPayments" :label="t('dash_pp_payment')" :options="paymentOptions" />
              <input v-model="costSearch" type="search" :placeholder="t('dash_pp_cost_search')" :class="inputClass" />
            </div>
            <div v-if="costTags.length" class="flex flex-wrap gap-1.5 text-xs">
              <span v-for="tag in costTags" :key="tag.key" class="inline-flex items-center gap-1 rounded bg-[hsl(var(--muted))] px-1.5 py-0.5">
                {{ tag.label }}
                <button type="button" :aria-label="t('remove')" @click="tag.remove()"><X class="h-3 w-3" /></button>
              </span>
            </div>
          </div>
        </template>
      </PersonSplitCard>

      <Card>
        <CardContent class="pt-6">
          <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span aria-hidden="true" class="flex h-10 w-10 items-center justify-center rounded-full bg-blue-100 font-bold text-blue-700 dark:bg-blue-950 dark:text-blue-300">{{ initial }}</span>
              <div>
                <h1 class="text-2xl font-bold">{{ person.name }}</h1>
                <div class="text-[13px] text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_overview', { year }) }}</div>
              </div>
            </div>
            <div v-if="people.length > 1" class="inline-flex gap-0.5 rounded-lg bg-[hsl(var(--muted))] p-0.5 text-xs font-semibold">
              <Link
                v-for="p in people"
                :key="p.employee_id"
                :href="url(p.employee_id)"
                :class="['rounded-md px-3 py-1', String(p.employee_id) === current ? 'bg-[hsl(var(--foreground))] text-[hsl(var(--background))]' : '']"
              >{{ p.name }}</Link>
            </div>
          </div>

          <div class="grid grid-cols-1 items-start gap-6 md:grid-cols-3">
            <div class="min-w-0">
              <div :class="label">{{ t('dash_pp_worked_title') }}</div>
              <div class="mb-2 mt-0.5 text-2xl font-bold tabular-nums">{{ formatCurrency(worked) }}</div>
              <div class="mb-2 flex h-2.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]">
                <div v-for="p in workedParts" :key="p.key" :style="{ width: width(p.amount, worked), background: p.color }" />
              </div>
              <div v-for="p in workedParts" :key="p.key" class="flex justify-between gap-2 py-1 text-[13px]">
                <span><span aria-hidden="true" class="mr-2 inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: p.color }" />{{ p.label }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(p.amount) }}</span>
              </div>
            </div>

            <div class="min-w-0">
              <div :class="label">{{ t('dash_pp_drawn_title') }}</div>
              <div class="mb-2 mt-0.5 text-2xl font-bold tabular-nums">{{ formatCurrency(drawn) }}</div>
              <div class="mb-2 flex h-2.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]">
                <div v-for="p in drawnParts" :key="p.key" :style="{ width: width(p.amount, drawn), background: p.color }" />
              </div>
              <div class="flex justify-between gap-2 py-1 text-[13px]">
                <span><span aria-hidden="true" class="mr-2 inline-block h-2.5 w-2.5 rounded-sm" style="background: #2563eb" />{{ t('dash_pp_salary') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(salary) }}</span>
              </div>
              <div class="flex justify-between gap-2 py-1 text-xs text-[hsl(var(--muted-foreground))]">
                <span class="pl-[18px]">{{ t('dash_pp_salary_paid') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(person.booked_salary) }}</span>
              </div>
              <div class="flex justify-between gap-2 py-1 text-[13px]">
                <span><span aria-hidden="true" class="mr-2 inline-block h-2.5 w-2.5 rounded-sm" style="background: #93c5fd" />{{ t('dash_pp_other') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(ownCosts) }}</span>
              </div>
            </div>

            <div class="min-w-0 rounded-lg border border-green-200 bg-green-50 px-3.5 py-3 dark:border-green-900 dark:bg-green-950/40">
              <div :class="label">{{ t('dash_people_play') }}</div>
              <div :class="['mb-2 mt-0.5 text-2xl font-bold tabular-nums', num(person.play) < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400']">{{ formatCurrency(person.play) }}</div>
              <div class="flex justify-between gap-2 py-1 text-[13px]">
                <span>{{ t('dash_pp_worked_title') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(worked) }}</span>
              </div>
              <div class="flex justify-between gap-2 py-1 text-[13px]">
                <span>− {{ t('dash_pp_shared_costs') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(person.shared_costs) }}</span>
              </div>
              <div class="flex justify-between gap-2 py-1 text-[13px]">
                <span>− {{ t('dash_pp_drawn_title') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(drawn) }}</span>
              </div>
              <div v-if="num(person.settlements) !== 0" class="flex justify-between gap-2 py-1 text-[13px]">
                <span>{{ num(person.settlements) < 0 ? '−' : '+' }} {{ t('dash_pp_settlements') }}</span>
                <span class="whitespace-nowrap tabular-nums">{{ formatCurrency(Math.abs(num(person.settlements))) }}</span>
              </div>
              <div class="flex justify-between gap-2 border-t border-green-200 py-1 text-[13px] dark:border-green-900">
                <strong>= {{ t('dash_people_play') }}</strong>
                <strong class="whitespace-nowrap tabular-nums">{{ formatCurrency(person.play) }}</strong>
              </div>
              <div v-if="person.payout" class="mt-1 text-[11px] text-[hsl(var(--muted-foreground))]">
                {{ t('dash_pp_payout', { amount: formatCurrency(person.payout.net ?? person.payout.gross ?? 0) }) }}
              </div>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
