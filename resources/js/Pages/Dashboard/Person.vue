<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { ArrowLeft } from 'lucide-vue-next'

/**
 * One person on a page of their own: what they worked on and how much of it
 * is invoiced and paid, what they drew as salary or otherwise, and their
 * jobs with dates and filters.
 */
const props = defineProps({
  year: { type: Number, required: true },
  currentYear: { type: Number, required: true },
  person: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  month: { type: String, default: null },
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()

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

// ── Worked on, split by how far it got ───────────────────────────────

const worked = computed(() => num(props.person.worked))
const workedParts = computed(() => [
  { key: 'paid', label: t('dash_pp_paid'), amount: num(props.person.paid), color: 'bg-green-600' },
  { key: 'invoiced', label: t('dash_pp_invoiced_open'), amount: num(props.person.invoiced_open), color: 'bg-amber-500' },
  { key: 'open', label: t('dash_pp_not_invoiced'), amount: num(props.person.not_invoiced), color: 'bg-zinc-300 dark:bg-zinc-600' },
])
function width(amount) {
  return worked.value > 0 ? `${Math.max(0, (amount / worked.value) * 100)}%` : '0%'
}

// ── Jobs ─────────────────────────────────────────────────────────────

const state = ref('all')
const period = ref(props.month ? 'month' : 'year')
const monthPicked = ref(props.month ?? `${props.year}-${String(new Date().getMonth() + 1).padStart(2, '0')}`)
const dateBy = ref(props.month ? 'paid' : 'invoiced')
const customer = ref('')
const search = ref('')
const overdueOnly = ref(false)

const customers = computed(() => [...new Set((props.person.jobs ?? []).map((j) => j.customer).filter(Boolean))].sort())
const months = computed(() => Array.from({ length: 12 }, (_, i) => `${props.year}-${String(i + 1).padStart(2, '0')}`))

function dateOf(job) {
  return dateBy.value === 'paid' ? job.paid_on : job.invoiced_on
}

const today = new Date().toISOString().slice(0, 10)
function isOverdue(job) {
  return job.state === 'invoiced' && num(job.invoiced) > num(job.paid) && job.invoiced_on && job.invoiced_on < addDays(today, -30)
}
function addDays(day, n) {
  const d = new Date(day)
  d.setDate(d.getDate() + n)
  return d.toISOString().slice(0, 10)
}

const jobs = computed(() => {
  const q = search.value.trim().toLowerCase()
  return (props.person.jobs ?? [])
    .filter((j) => state.value === 'all' || j.state === state.value)
    .filter((j) => period.value !== 'month' || (dateOf(j) ?? '').startsWith(monthPicked.value))
    .filter((j) => !customer.value || j.customer === customer.value)
    .filter((j) => !overdueOnly.value || isOverdue(j))
    .filter((j) => !q || [j.code, j.name, j.customer].filter(Boolean).join(' ').toLowerCase().includes(q))
    .slice()
    .sort((a, b) => (dateOf(b) ?? '9999').localeCompare(dateOf(a) ?? '9999'))
})

const totals = computed(() => ['part', 'invoiced', 'paid', 'open'].reduce((sum, field) => {
  sum[field] = jobs.value.reduce((s, j) => s + num(j[field]), 0)
  return sum
}, {}))

const stateClass = {
  paid: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
  invoiced: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
  working: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
}

const selectClass = 'rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs'
</script>

<template>
  <AppLayout :title="person.name">
    <div class="mb-6 flex flex-wrap items-center gap-3">
      <Link :href="`/dashboard?year=${year}`" class="inline-flex items-center gap-1 text-sm text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))]">
        <ArrowLeft class="h-4 w-4" /> {{ t('dashboard') }}
      </Link>
      <h1 class="text-2xl font-bold">{{ person.name }}</h1>
      <div v-if="people.length > 1" class="inline-flex rounded-lg bg-[hsl(var(--muted))] p-0.5 text-xs font-semibold">
        <Link
          v-for="p in people"
          :key="p.employee_id"
          :href="url(p.employee_id)"
          :class="['rounded-md px-3 py-1', p.employee_id === person.employee_id ? 'bg-[hsl(var(--foreground))] text-[hsl(var(--background))]' : '']"
        >{{ p.name }}</Link>
      </div>
      <select :value="year" :class="[selectClass, 'ml-auto text-sm']" :aria-label="t('dash_year')" @change="changeYear">
        <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
      </select>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <Card>
        <CardHeader>
          <CardTitle>{{ t('dash_pp_worked_title') }}</CardTitle>
          <CardDescription>{{ t('dash_pp_worked_desc') }}</CardDescription>
        </CardHeader>
        <CardContent>
          <div class="flex items-baseline justify-between">
            <span>{{ t('dash_pp_worked') }}</span>
            <strong class="text-xl tabular-nums">{{ formatCurrency(person.worked) }}</strong>
          </div>
          <div class="my-3 flex h-2.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]">
            <div v-for="p in workedParts" :key="p.key" :class="p.color" :style="{ width: width(p.amount) }" />
          </div>
          <dl class="space-y-1 text-sm">
            <div v-for="p in workedParts" :key="p.key" class="flex justify-between gap-2">
              <dt class="inline-flex items-center gap-2"><span :class="['inline-block h-2.5 w-2.5 rounded-sm', p.color]" />{{ p.label }}</dt>
              <dd class="tabular-nums">{{ formatCurrency(p.amount) }}</dd>
            </div>
          </dl>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{{ t('dash_pp_drawn_title') }}</CardTitle>
          <CardDescription>{{ t('dash_pp_drawn_desc', { name: person.name }) }}</CardDescription>
        </CardHeader>
        <CardContent>
          <div class="flex items-baseline justify-between">
            <span>{{ t('dash_pp_drawn') }}</span>
            <strong class="text-xl tabular-nums">{{ formatCurrency(person.drawn) }}</strong>
          </div>
          <dl class="mt-3 space-y-1 text-sm">
            <div class="flex justify-between gap-2">
              <dt class="inline-flex items-center gap-2"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-blue-600" />{{ t('dash_pp_salary') }}</dt>
              <dd class="tabular-nums">{{ formatCurrency(person.planned_items) }}</dd>
            </div>
            <div class="flex justify-between gap-2 pl-5 text-xs text-[hsl(var(--muted-foreground))]">
              <dt>{{ t('dash_pp_salary_paid') }}</dt>
              <dd class="tabular-nums">{{ formatCurrency(person.booked_salary) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="inline-flex items-center gap-2"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-blue-300" />{{ t('dash_pp_other') }}</dt>
              <dd class="tabular-nums">{{ formatCurrency(person.other_drawn) }}</dd>
            </div>
          </dl>
        </CardContent>
      </Card>
    </div>

    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 dark:border-green-900 dark:bg-green-950/40">
      <div>
        <div class="font-semibold">{{ t('dash_people_play') }}</div>
        <div class="text-xs text-[hsl(var(--muted-foreground))]">
          {{ t('dash_pp_play_desc') }}
          <template v-if="person.payout">{{ t('dash_person_payout', { amount: formatCurrency(person.payout.net ?? person.payout.gross ?? 0) }) }}</template>
        </div>
      </div>
      <strong :class="['text-xl tabular-nums', num(person.play) < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400']">{{ formatCurrency(person.play) }}</strong>
    </div>

    <Card class="mt-4">
      <CardHeader>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <CardTitle>{{ t('dash_pp_jobs') }}</CardTitle>
          <div class="inline-flex rounded-lg bg-[hsl(var(--muted))] p-0.5 text-xs font-semibold">
            <button
              v-for="s in ['all', 'working', 'invoiced', 'paid']"
              :key="s"
              type="button"
              :class="['rounded-md px-3 py-1', state === s ? 'bg-[hsl(var(--foreground))] text-[hsl(var(--background))]' : '']"
              @click="state = s"
            >{{ t('dash_pp_state_' + s) }}</button>
          </div>
        </div>
        <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
          <select v-model="period" :class="selectClass">
            <option value="year">{{ t('dash_range_year_n', { year }) }}</option>
            <option value="month">{{ t('dash_range_month') }}</option>
          </select>
          <select v-if="period === 'month'" v-model="monthPicked" :class="selectClass">
            <option v-for="m in months" :key="m" :value="m">{{ m }}</option>
          </select>
          <select v-model="dateBy" :class="selectClass" :aria-label="t('dash_pp_date_by')">
            <option value="invoiced">{{ t('dash_pp_date_by_invoice') }}</option>
            <option value="paid">{{ t('dash_pp_date_by_payment') }}</option>
          </select>
          <select v-if="customers.length" v-model="customer" :class="selectClass">
            <option value="">{{ t('dash_pp_all_customers') }}</option>
            <option v-for="c in customers" :key="c" :value="c">{{ c }}</option>
          </select>
          <input v-model="search" type="search" :placeholder="t('dash_pp_search')" :class="[selectClass, 'min-w-40']" />
          <label class="inline-flex items-center gap-1.5"><input v-model="overdueOnly" type="checkbox" class="rounded border-[hsl(var(--border))]" />{{ t('dash_overdue_only') }}</label>
        </div>
      </CardHeader>
      <CardContent>
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="text-left text-xs text-[hsl(var(--muted-foreground))]">
              <tr>
                <th class="py-1 pr-2">{{ t('dash_col_job') }}</th>
                <th class="py-1 pr-2">{{ t('dash_pp_col_state') }}</th>
                <th class="py-1 pr-2">{{ t('dash_pp_col_invoiced_on') }}</th>
                <th class="py-1 pr-2">{{ t('dash_pp_col_paid_on') }}</th>
                <th class="py-1 pr-2 text-right">{{ t('dash_col_part') }}</th>
                <th class="py-1 pr-2 text-right">{{ t('dash_pp_col_invoiced') }}</th>
                <th class="py-1 pr-2 text-right">{{ t('dash_pp_col_paid') }}</th>
                <th class="py-1 text-right">{{ t('dash_pp_col_open') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="job in jobs" :key="job.id" class="border-t border-[hsl(var(--border))]">
                <td class="py-1.5 pr-2">
                  <Link :href="`/projects/${job.id}/report`" class="hover:underline">{{ job.code }} {{ job.name }}</Link>
                  <span v-if="job.customer" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">{{ job.customer }}</span>
                  <span v-if="num(job.share) !== 100" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">{{ num(job.share) }} %</span>
                </td>
                <td class="py-1.5 pr-2"><span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-semibold', stateClass[job.state]]">{{ t('dash_pp_state_' + job.state) }}</span></td>
                <td class="whitespace-nowrap py-1.5 pr-2 text-xs">{{ job.invoiced_on ? formatDate(job.invoiced_on) : '–' }}</td>
                <td class="whitespace-nowrap py-1.5 pr-2 text-xs">{{ job.paid_on ? formatDate(job.paid_on) : '–' }}</td>
                <td class="whitespace-nowrap py-1.5 pr-2 text-right tabular-nums">{{ formatCurrency(job.part) }}</td>
                <td class="whitespace-nowrap py-1.5 pr-2 text-right tabular-nums">{{ num(job.invoiced) ? formatCurrency(job.invoiced) : '–' }}</td>
                <td class="whitespace-nowrap py-1.5 pr-2 text-right tabular-nums">{{ num(job.paid) ? formatCurrency(job.paid) : '–' }}</td>
                <td class="whitespace-nowrap py-1.5 text-right tabular-nums">{{ num(job.open) ? formatCurrency(job.open) : '–' }}</td>
              </tr>
              <tr v-if="!jobs.length"><td colspan="8" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</td></tr>
            </tbody>
            <tfoot>
              <tr class="border-t border-[hsl(var(--border))] font-semibold">
                <td colspan="4" class="py-1.5">{{ t('total') }}</td>
                <td class="py-1.5 pr-2 text-right tabular-nums">{{ formatCurrency(totals.part) }}</td>
                <td class="py-1.5 pr-2 text-right tabular-nums">{{ formatCurrency(totals.invoiced) }}</td>
                <td class="py-1.5 pr-2 text-right tabular-nums">{{ formatCurrency(totals.paid) }}</td>
                <td class="py-1.5 text-right tabular-nums">{{ formatCurrency(totals.open) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
        <p class="mt-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_pp_jobs_hint', { name: person.name }) }}</p>
      </CardContent>
    </Card>
  </AppLayout>
</template>
