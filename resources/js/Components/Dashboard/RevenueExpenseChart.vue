<script setup>
import { computed, ref, watch } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { useTheme } from '@/lib/useTheme'
import { intlLocale } from '@/lib/utils'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip, Legend } from 'chart.js'

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip, Legend)

/**
 * Revenue and expenses by month over a window the reader picks, booked in
 * full colour and still expected in light colour with a border. A click on
 * a month selects it for the month view below.
 */
const props = defineProps({
  months: { type: Array, default: () => [] },
  forecast: { type: Array, default: () => [] },
  year: { type: Number, required: true },
  currentYear: { type: Number, required: true },
  selected: { type: String, default: null },
})

const emit = defineEmits(['select'])
const { t } = useTranslations()
const { formatCurrency, locale } = useFormatters()
const { isDark } = useTheme()

const today = new Date()
const currentKey = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}`

const range = ref('year')
const view = ref('both')
const quarter = ref(Math.floor(today.getMonth() / 3) + 1)
const month = ref(today.getMonth() + 1)
const from = ref(`${props.year}-01`)
const to = ref(`${props.year}-12`)

function key(y, m) {
  return `${y}-${String(m).padStart(2, '0')}`
}
function addMonths(k, n) {
  const [y, m] = k.split('-').map(Number)
  const d = new Date(y, m - 1 + n, 1)
  return key(d.getFullYear(), d.getMonth() + 1)
}

const span = computed(() => {
  const y = props.year
  switch (range.value) {
    case 'last12': return [addMonths(props.year === props.currentYear ? currentKey : key(y, 12), -11), props.year === props.currentYear ? currentKey : key(y, 12)]
    case 'next12': return [props.year === props.currentYear ? currentKey : key(y, 1), addMonths(props.year === props.currentYear ? currentKey : key(y, 1), 11)]
    case 'quarter': return [key(y, (quarter.value - 1) * 3 + 1), key(y, quarter.value * 3)]
    case 'month': return [key(y, month.value), key(y, month.value)]
    case 'custom': return from.value <= to.value ? [from.value, to.value] : [to.value, from.value]
    default: return [key(y, 1), key(y, 12)]
  }
})

watch(() => props.year, (y) => {
  from.value = `${y}-01`
  to.value = `${y}-12`
})

const forecastByKey = computed(() => Object.fromEntries(props.forecast.map((f) => [f.key, f])))
const available = computed(() => {
  const keys = new Set(props.months.map((m) => m.key))
  props.forecast.forEach((f) => keys.add(f.key))
  return [...keys].sort()
})

const rows = computed(() => {
  const [start, end] = span.value
  const booked = Object.fromEntries(props.months.map((m) => [m.key, m]))
  return available.value
    .filter((k) => k >= start && k <= end)
    .map((k) => ({
      key: k,
      revenue: Number(booked[k]?.revenue ?? 0),
      expenses: Number(booked[k]?.expenses ?? 0),
      expectedIncome: Number(forecastByKey.value[k]?.income ?? 0),
      expectedExpenses: Number(forecastByKey.value[k]?.expenses ?? 0),
    }))
})

const labels = computed(() => rows.value.map((r) => {
  const [y, m] = r.key.split('-').map(Number)
  const name = new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'short' }).format(new Date(2000, m - 1, 1))
  return y === props.year ? name : `${name} ${String(y).slice(2)}`
}))

const showBooked = computed(() => view.value !== 'forecast')
const showExpected = computed(() => view.value !== 'actual')

const chartData = computed(() => ({
  labels: labels.value,
  datasets: [
    showBooked.value && { label: t('dash_chart_revenue_booked'), data: rows.value.map((r) => r.revenue), backgroundColor: 'hsl(142 71% 40%)', stack: 'revenue', borderRadius: 3 },
    showExpected.value && { label: t('dash_chart_revenue_expected'), data: rows.value.map((r) => r.expectedIncome), backgroundColor: 'hsl(142 71% 45% / 0.2)', borderColor: 'hsl(142 71% 40%)', borderWidth: 1.5, stack: 'revenue', borderRadius: 3 },
    showBooked.value && { label: t('dash_chart_expenses_booked'), data: rows.value.map((r) => r.expenses), backgroundColor: 'hsl(0 72% 51%)', stack: 'expenses', borderRadius: 3 },
    showExpected.value && { label: t('dash_chart_expenses_expected'), data: rows.value.map((r) => r.expectedExpenses), backgroundColor: 'hsl(0 72% 51% / 0.2)', borderColor: 'hsl(0 72% 51%)', borderWidth: 1.5, stack: 'expenses', borderRadius: 3 },
  ].filter(Boolean),
}))

const hasData = computed(() => rows.value.some((r) => r.revenue || r.expenses || r.expectedIncome || r.expectedExpenses))

// Shades the selected month behind its bars.
const highlight = {
  id: 'dashboardMonthHighlight',
  beforeDatasetsDraw(chart) {
    const index = rows.value.findIndex((r) => r.key === props.selected)
    if (index < 0) return
    const x = chart.scales.x
    const width = x.width / Math.max(1, rows.value.length)
    const { ctx, chartArea } = chart
    ctx.save()
    ctx.fillStyle = isDark.value ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)'
    ctx.fillRect(x.getPixelForValue(index) - width / 2, chartArea.top, width, chartArea.bottom - chartArea.top)
    ctx.restore()
  },
}

const options = computed(() => {
  const tickColor = isDark.value ? 'rgba(237,237,237,0.7)' : 'rgba(20,20,20,0.6)'
  const gridColor = isDark.value ? 'rgba(255,255,255,0.07)' : 'rgba(0,0,0,0.07)'
  return {
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    onClick: (_event, elements, chart) => {
      const index = elements.length ? elements[0].index : chart.scales.x.getValueForPixel(_event.x)
      const row = rows.value[index]
      if (row) emit('select', row.key === props.selected ? null : row.key)
    },
    plugins: {
      // Read by the highlight; also makes a new selection redraw the chart.
      dashboardMonthHighlight: { selected: props.selected },
      legend: { position: 'bottom', labels: { color: tickColor } },
      tooltip: {
        callbacks: {
          label: (item) => ` ${item.dataset.label}: ${formatCurrency(item.raw)}`,
          footer: (items) => {
            const r = rows.value[items[0]?.dataIndex]
            if (!r) return ''
            const net = (showBooked.value ? r.revenue - r.expenses : 0) + (showExpected.value ? r.expectedIncome - r.expectedExpenses : 0)
            return `${t('dash_chart_result')}: ${formatCurrency(net)}`
          },
        },
      },
    },
    scales: {
      x: { stacked: true, ticks: { color: tickColor }, grid: { color: gridColor } },
      y: {
        stacked: true,
        beginAtZero: true,
        ticks: {
          color: tickColor,
          callback: (value) => 'CHF ' + new Intl.NumberFormat(intlLocale(locale.value), { notation: 'compact', maximumFractionDigits: 1 }).format(value),
        },
        grid: { color: gridColor },
      },
    },
  }
})

const quarters = [1, 2, 3, 4]
const monthNames = computed(() => Array.from({ length: 12 }, (_, i) =>
  new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long' }).format(new Date(2000, i, 1))
))
const selectClass = 'rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs'
</script>

<template>
  <Card>
    <CardHeader>
      <CardTitle>{{ t('revenue_vs_expenses') }}</CardTitle>
      <CardDescription>{{ t('dash_chart_desc') }}</CardDescription>
      <div class="mt-2 flex flex-wrap items-center gap-2">
        <div class="inline-flex overflow-hidden rounded-md border border-[hsl(var(--border))] text-xs">
          <button
            v-for="r in ['year', 'last12', 'next12', 'quarter', 'month', 'custom']"
            :key="r"
            type="button"
            :class="['px-2 py-1', range === r ? 'bg-[hsl(var(--primary))] text-[hsl(var(--primary-foreground))]' : 'hover:bg-[hsl(var(--muted))]']"
            @click="range = r"
          >{{ t('dash_range_' + r) }}</button>
        </div>
        <select v-if="range === 'quarter'" v-model.number="quarter" :class="selectClass">
          <option v-for="q in quarters" :key="q" :value="q">Q{{ q }} {{ year }}</option>
        </select>
        <select v-if="range === 'month'" v-model.number="month" :class="selectClass">
          <option v-for="(name, i) in monthNames" :key="i" :value="i + 1">{{ name }} {{ year }}</option>
        </select>
        <template v-if="range === 'custom'">
          <span class="text-xs">{{ t('dash_from') }}</span>
          <select v-model="from" :class="selectClass"><option v-for="k in available" :key="k" :value="k">{{ k }}</option></select>
          <span class="text-xs">{{ t('dash_to') }}</span>
          <select v-model="to" :class="selectClass"><option v-for="k in available" :key="k" :value="k">{{ k }}</option></select>
        </template>
        <select v-model="view" :class="[selectClass, 'ml-auto']">
          <option value="both">{{ t('dash_view_both') }}</option>
          <option value="actual">{{ t('dash_view_actual') }}</option>
          <option value="forecast">{{ t('dash_view_forecast') }}</option>
        </select>
      </div>
    </CardHeader>
    <CardContent>
      <div class="h-80">
        <Bar v-if="hasData" :data="chartData" :options="options" :plugins="[highlight]" />
        <div v-else class="flex h-full items-center justify-center">
          <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('no_data') }}</p>
        </div>
      </div>
      <p class="mt-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_chart_hint') }}</p>
    </CardContent>
  </Card>
</template>
