<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { usePage, Link, router } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import BreakdownTile from '@/Components/Dashboard/BreakdownTile.vue'
import TodoPanel from '@/Components/Dashboard/TodoPanel.vue'
import PeopleEarnings from '@/Components/Dashboard/PeopleEarnings.vue'
import PersonDetail from '@/Components/Dashboard/PersonDetail.vue'
import RevenueExpenseChart from '@/Components/Dashboard/RevenueExpenseChart.vue'
import MonthDetail from '@/Components/Dashboard/MonthDetail.vue'
import ExpectedIncomeDetail from '@/Components/Dashboard/ExpectedIncomeDetail.vue'
import ExpectedExpensesDetail from '@/Components/Dashboard/ExpectedExpensesDetail.vue'
import QuickReceiptButton from '@/Components/QuickReceiptButton.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { Rocket } from 'lucide-vue-next'

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

const props = defineProps({
  revenue: { type: [Number, String], default: 0 },
  expenses: { type: [Number, String], default: 0 },
  balance: { type: [Number, String], default: 0 },
  cashBalance: { type: [Number, String], default: 0 },
  cashAccounts: { type: Array, default: () => [] },
  displayYear: { type: Number, default: () => new Date().getFullYear() },
  currentYear: { type: Number, default: () => new Date().getFullYear() },
  chartMonths: { type: Array, default: () => [] },
  steering: { type: Object, default: null },
  todos: { type: Array, default: () => [] },
  isEmptyState: { type: Boolean, default: false },
  hasExportModule: { type: Boolean, default: false },
})

const showOnboardingBanner = computed(() => !usePage().props.auth?.user?.onboarding_completed_at)

function num(value) {
  const n = Number(value)
  return Number.isFinite(n) ? n : 0
}

// ── Year ─────────────────────────────────────────────────────────────

const years = computed(() => {
  const list = []
  for (let y = props.currentYear + 1; y >= props.currentYear - 4; y--) list.push(y)
  if (!list.includes(props.displayYear)) list.push(props.displayYear)
  return list
})

function changeYear(event) {
  router.get('/dashboard', { year: event.target.value }, { preserveScroll: true })
}

// ── Details, kept in the URL so a reload or a shared link opens them ─

const detail = ref(null)
const selectedMonth = ref(null)

function writeUrl() {
  const url = new URL(window.location.href)
  detail.value ? url.searchParams.set('detail', detail.value) : url.searchParams.delete('detail')
  selectedMonth.value ? url.searchParams.set('month', selectedMonth.value) : url.searchParams.delete('month')
  window.history.replaceState(window.history.state, '', url)
}

async function open(value) {
  detail.value = value
  writeUrl()
  await nextTick()
  document.getElementById('dashboard-detail-' + value.split(':')[0])?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

function closeDetail() {
  detail.value = null
  writeUrl()
}

function selectMonth(key) {
  selectedMonth.value = key
  writeUrl()
}

onMounted(() => {
  const params = new URLSearchParams(window.location.search)
  if (params.get('detail')) detail.value = params.get('detail')
  if (/^\d{4}-\d{2}$/.test(params.get('month') ?? '')) selectedMonth.value = params.get('month')
})

const detailKind = computed(() => detail.value?.split(':')[0] ?? null)
const detailArg = computed(() => detail.value?.split(':')[1] ?? '')

// ── Tiles ────────────────────────────────────────────────────────────

const cashRows = computed(() => props.cashAccounts.length > 1
  ? props.cashAccounts.map((row) => ({ key: row.code + row.label, label: row.label, amount: row.balance }))
  : [])

const incomeRows = computed(() => (props.steering?.income?.groups ?? [])
  .filter((g) => g.count > 0)
  .map((g) => ({ key: g.key, label: t('dash_income_' + g.key), amount: g.amount, dashed: !g.sure, open: 'income:' + g.key })))

const expenseRows = computed(() => (props.steering?.expenses?.groups ?? [])
  .filter((g) => g.count > 0)
  .map((g) => ({ key: g.key, label: t('dash_expenses_' + g.key), amount: g.amount, open: 'expenses:' + g.key })))

const result = computed(() => props.steering?.result ?? null)
const resultRows = computed(() => {
  const r = result.value
  if (!r) return []
  return [
    { key: 'play', label: t('dash_result_play'), amount: -num(r.play), open: 'people' },
    { key: 'after', label: t('dash_result_after'), amount: r.profit_after, strong: true, open: 'people' },
    { key: 'bank_start', label: t('dash_result_bank_start', { year: props.displayYear }), amount: r.opening_bank },
    { key: 'bank_end', label: t('dash_result_bank_end', { year: props.displayYear }), amount: r.bank_end },
  ].filter((row) => row.amount !== null && row.amount !== undefined)
})

const profit = computed(() => num(props.revenue) - num(props.expenses))

// ── Month view ───────────────────────────────────────────────────────

const today = new Date()
const currentMonthKey = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}`
const monthShown = computed(() => selectedMonth.value
  ?? (props.displayYear === props.currentYear ? currentMonthKey : `${props.displayYear}-12`))
</script>

<template>
  <AppLayout :title="t('dashboard')" help-page="getting-started">
    <div class="mb-4 flex items-center gap-2">
      <label class="text-sm text-[hsl(var(--muted-foreground))]" for="dashboard-year">{{ t('dash_year') }}</label>
      <select
        id="dashboard-year"
        :value="displayYear"
        class="rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-sm"
        :aria-label="t('dash_year')"
        @change="changeYear"
      >
        <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
      </select>
    </div>

    <Link
      v-if="showOnboardingBanner"
      href="/welcome"
      class="mb-6 flex items-center justify-between rounded-lg border border-[hsl(var(--primary)/0.3)] bg-[hsl(var(--primary)/0.08)] p-4 transition-colors hover:bg-[hsl(var(--primary)/0.12)]"
    >
      <div class="flex items-center gap-3">
        <Rocket class="h-5 w-5 text-[hsl(var(--primary))]" />
        <div>
          <p class="text-sm font-semibold">{{ t('onboarding_banner_title') }}</p>
          <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('onboarding_banner_desc') }}</p>
        </div>
      </div>
      <span class="text-sm font-medium text-[hsl(var(--primary))]">{{ t('onboarding_banner_cta') }}</span>
    </Link>

    <div
      v-if="isEmptyState"
      class="mb-6 rounded-lg border-2 border-dashed border-[hsl(var(--border))] p-8 text-center"
    >
      <h3 class="text-lg font-semibold">{{ t('dashboard_empty_state_title') }}</h3>
      <p class="mt-2 text-sm text-[hsl(var(--muted-foreground))]">{{ t('dashboard_empty_state_desc') }}</p>
      <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
        <Link href="/invoices/create" class="inline-flex items-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-sm transition-colors hover:bg-primary/90">
          {{ t('dashboard_create_first_invoice') }}
        </Link>
        <Link v-if="hasExportModule" href="/accounting/export" class="inline-flex items-center rounded-md border border-[hsl(var(--border))] bg-background px-4 py-2 text-sm font-medium transition-colors hover:bg-accent">
          {{ t('dashboard_export_for_accountant') }}
        </Link>
      </div>
    </div>

    <TodoPanel :todos="todos" />

    <!-- Tiles -->
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <BreakdownTile
        :title="t('cash_balance')"
        :total="cashBalance"
        :total-class="num(cashBalance) < 0 ? 'text-red-600 dark:text-red-400' : ''"
        :rows="cashRows"
      />
      <template v-if="steering">
        <BreakdownTile
          :title="t('dash_tile_income')"
          :total="steering.income.total"
          total-class="text-green-700 dark:text-green-400"
          :rows="incomeRows"
          :hint="t('dash_tile_income_hint')"
          @open="open"
        />
        <BreakdownTile
          v-if="steering.expenses"
          :title="t('dash_tile_expenses')"
          :total="steering.expenses.total"
          total-class="text-red-600 dark:text-red-400"
          :rows="expenseRows"
          :hint="t('dash_tile_expenses_hint')"
          @open="open"
        />
        <BreakdownTile
          v-if="result"
          :title="t('dash_tile_result')"
          :total="result.profit_before"
          :total-class="num(result.profit_before) < 0 ? 'text-red-600 dark:text-red-400' : ''"
          :rows="resultRows"
          :hint="t('dash_tile_result_hint')"
          @open="open"
        />
      </template>
      <template v-else>
        <BreakdownTile :title="t('revenue')" :total="revenue" total-class="text-green-700 dark:text-green-400" />
        <BreakdownTile :title="t('expenses')" :total="expenses" total-class="text-red-600 dark:text-red-400" />
        <BreakdownTile :title="t('profit')" :total="profit" :total-class="profit < 0 ? 'text-red-600 dark:text-red-400' : ''" />
      </template>
    </div>

    <!-- Who earns how much and when -->
    <div v-if="steering" id="dashboard-detail-people" class="mt-6 scroll-mt-4">
      <PeopleEarnings :people="steering.people" :result="result" :year="displayYear" @details="(id) => open('person:' + id)" />
    </div>
    <div v-if="steering && detailKind === 'person' && steering.people.length" id="dashboard-detail-person" class="mt-4 scroll-mt-4">
      <PersonDetail
        :people="steering.people"
        :employee-id="detailArg"
        @select="(id) => open('person:' + id)"
        @close="closeDetail"
      />
    </div>

    <!-- Chart and month view -->
    <div class="mt-6">
      <RevenueExpenseChart
        :months="chartMonths"
        :forecast="steering?.forecast ?? []"
        :year="displayYear"
        :current-year="currentYear"
        :selected="selectedMonth"
        @select="selectMonth"
      />
    </div>
    <div class="mt-4">
      <MonthDetail
        :month="monthShown"
        :is-selected="selectedMonth !== null"
        :expected-income="steering?.income?.rows ?? []"
        :expected-expenses="steering?.expenses?.rows ?? []"
        @clear="selectMonth(null)"
      />
    </div>

    <!-- Details of the tiles -->
    <div v-if="steering && detailKind === 'income'" id="dashboard-detail-income" class="mt-6 scroll-mt-4">
      <ExpectedIncomeDetail :income="steering.income" :kind="detailArg" @close="closeDetail" />
    </div>
    <div v-if="steering?.expenses && detailKind === 'expenses'" id="dashboard-detail-expenses" class="mt-6 scroll-mt-4">
      <ExpectedExpensesDetail :expenses="steering.expenses" :group="detailArg" @close="closeDetail" />
    </div>

    <QuickReceiptButton />
  </AppLayout>
</template>
