<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'

// Projects v2, step 5: the steering in short, every figure with whether
// the steps it reads from are complete. The full steering stays on its
// own page.
const props = defineProps({
  year: Number,
  status: Object,
  result: Object,
  expectedIncome: String,
  expectedExpenses: String,
  months: Array,
  bankToday: String,
  people: Array,
  unshared: String,
})

const { t } = useTranslations()
const { formatCurrency } = useFormatters()
const th = 'border-b border-[hsl(var(--border))] px-3 py-2 text-left font-semibold text-[hsl(var(--muted-foreground))]'
const td = 'border-b border-[hsl(var(--border))] px-3 py-2'
const pages = { basics: 'basics', plan: 'plan', jobs: 'jobs', reconcile: 'reconcile' }

const figure = key => props.status.figures.find(f => f.key === key)
const gapSteps = computed(() => props.status.steps.filter(s => s.state === 'gaps'))

const tiles = computed(() => [
  { key: 'year_result', value: props.result?.profit_before ?? null, sub: props.result ? t('setup_tile_result_sub', { booked: formatCurrency(props.result.booked_result) }) : '' },
  { key: 'bank_outlook', value: props.result?.bank_end ?? null, sub: props.bankToday !== null ? t('setup_tile_bank_sub', { today: formatCurrency(props.bankToday) }) : '' },
  { key: 'expected_income', value: props.expectedIncome, sub: '' },
  { key: 'expected_expenses', value: props.expectedExpenses, sub: '' },
  { key: 'play', value: props.result?.play ?? null, sub: '' },
].map(tile => ({ ...tile, figure: figure(tile.key) })))

const monthLabel = key => `${key.slice(5, 7)}.${key.slice(0, 4)}`
</script>

<template>
  <AppLayout :title="t('steering')">
    <Breadcrumb :items="[{ label: t('projects_v2'), href: `/projects/v2?year=${year}` }, { label: t('steering') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="steering" />
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold">5. {{ t('steering') }} {{ year }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_steering_desc') }}</p>
      </div>
      <Link :href="`/projects/steering?year=${year}`" class="text-sm font-medium underline">{{ t('setup_steering_full') }}</Link>
    </div>

    <section v-if="gapSteps.length" role="status" class="mt-5 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
      <strong>{{ t('setup_data_state', { percent: status.percent }) }}</strong>
      {{ t('setup_data_gaps') }}
      <template v-for="(s, i) in gapSteps" :key="s.key">
        <Link :href="`/projects/v2/${pages[s.phase]}?year=${year}`" class="font-semibold underline">{{ s.number }} {{ t('setup_step_' + s.key) }}</Link><span v-if="i < gapSteps.length - 1">, </span>
      </template>
    </section>

    <div class="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
      <div v-for="tile in tiles" :key="tile.key" class="rounded-lg border bg-[hsl(var(--card))] p-4" :class="tile.figure.complete ? 'border-[hsl(var(--border))]' : 'border-amber-400 dark:border-amber-700'">
        <div class="flex items-center justify-between gap-2">
          <span class="text-sm font-semibold text-[hsl(var(--muted-foreground))]">{{ t('setup_figure_' + tile.key) }}</span>
          <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="tile.figure.complete ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100' : 'bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100'">
            {{ tile.figure.complete ? t('setup_complete') : t('setup_incomplete_short') }}
          </span>
        </div>
        <div class="mt-1 text-2xl font-bold tabular-nums">{{ tile.value !== null ? formatCurrency(tile.value) : '' }}</div>
        <div v-if="tile.sub" class="text-xs text-[hsl(var(--muted-foreground))]">{{ tile.sub }}</div>
        <div v-if="!tile.figure.complete" class="mt-1 text-xs font-medium text-amber-800 dark:text-amber-300">{{ t('setup_missing_steps', { steps: tile.figure.missing.join(', ') }) }}</div>
      </div>
    </div>

    <section class="mt-6 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--card))] p-4">
      <h2 class="text-base font-semibold">{{ t('setup_people') }}</h2>
      <p class="mb-2 text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_people_desc') }}</p>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[40rem] text-sm">
          <thead><tr><th :class="th">{{ t('name') }}</th><th :class="[th, 'text-right']">{{ t('steering_contribution') }}</th><th :class="[th, 'text-right']">{{ t('setup_general_share') }}</th><th :class="[th, 'text-right']">{{ t('steering_drawn') }}</th><th :class="[th, 'text-right']">{{ t('steering_play') }}</th></tr></thead>
          <tbody>
            <tr v-for="p in people" :key="p.employee_id">
              <td :class="td">{{ p.name }}</td>
              <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(p.contribution) }}</td>
              <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(p.effect) }}</td>
              <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(p.drawn) }}</td>
              <td :class="[td, 'text-right font-semibold tabular-nums']">{{ formatCurrency(p.play) }}</td>
            </tr>
            <tr v-if="Number(unshared) !== 0">
              <td :class="[td, 'bg-amber-50 font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200']">{{ t('setup_unshared') }}</td>
              <td :class="[td, 'bg-amber-50 text-right font-semibold tabular-nums text-amber-900 dark:bg-amber-950 dark:text-amber-200']">{{ formatCurrency(unshared) }}</td>
              <td colspan="3" :class="td" />
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="months.length" class="mt-6 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--card))] p-4">
      <h2 class="mb-2 text-base font-semibold">{{ t('steering_outlook_months') }}</h2>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[32rem] text-sm">
          <thead><tr><th :class="th">{{ t('setup_month') }}</th><th :class="[th, 'text-right']">{{ t('steering_outlook_cash_in') }}</th><th :class="[th, 'text-right']">{{ t('steering_outlook_cash_out') }}</th><th :class="[th, 'text-right']">{{ t('steering_outlook_bank') }}</th></tr></thead>
          <tbody>
            <tr v-for="m in months" :key="m.key">
              <td :class="td">{{ monthLabel(m.key) }}</td>
              <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(m.cash_in) }}</td>
              <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(m.cash_out) }}</td>
              <td :class="[td, 'text-right font-semibold tabular-nums']">{{ formatCurrency(m.bank) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </AppLayout>
</template>
