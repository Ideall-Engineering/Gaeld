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
 * Revenue and expenses by month over a window the reader picks, each
 * stacked by category: booked in full colour, still expected light with a
 * dashed border. The legend hides a category; a click on a month selects
 * it for the month view below.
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

// The window: a preset fills from and to; both can be set freely.
const preset = ref('year')
const from = ref(`${props.year}-01`)
const to = ref(`${props.year}-12`)
const showForecast = ref(true)

function key(y, m) {
  return `${y}-${String(m).padStart(2, '0')}`
}
function addMonths(k, n) {
  const [y, m] = k.split('-').map(Number)
  const d = new Date(y, m - 1 + n, 1)
  return key(d.getFullYear(), d.getMonth() + 1)
}

function applyPreset(value) {
  preset.value = value
  if (value === 'year') { from.value = key(props.year, 1); to.value = key(props.year, 12) }
  if (value === 'previous') { from.value = key(props.year - 1, 1); to.value = key(props.year - 1, 12) }
  if (value === 'last12') {
    const end = props.year === props.currentYear ? currentKey : key(props.year, 12)
    from.value = addMonths(end, -11)
    to.value = end
  }
}
function changeRange() {
  preset.value = 'custom'
}

watch(() => props.year, () => applyPreset(preset.value === 'custom' ? 'year' : preset.value))

const span = computed(() => (from.value <= to.value ? [from.value, to.value] : [to.value, from.value]))

const forecastByKey = computed(() => Object.fromEntries(props.forecast.map((f) => [f.key, f])))
const available = computed(() => {
  const keys = new Set(props.months.map((m) => m.key))
  props.forecast.forEach((f) => keys.add(f.key))
  return [...keys].sort()
})

// The categories each bar is stacked by; a click in the legend hides one.
const categories = [
  { key: 'jobs', side: 'revenue', color: '#166534', light: 'rgba(22,101,52,0.18)' },
  { key: 'material', side: 'revenue', color: '#22c55e', light: 'rgba(34,197,94,0.18)' },
  { key: 'other', side: 'revenue', color: '#86efac', light: 'rgba(134,239,172,0.25)' },
  { key: 'wages', side: 'expenses', color: '#991b1b', light: 'rgba(153,27,27,0.18)' },
  { key: 'rent', side: 'expenses', color: '#ea580c', light: 'rgba(234,88,12,0.18)' },
  { key: 'it', side: 'expenses', color: '#7c3aed', light: 'rgba(124,58,237,0.18)' },
  { key: 'office', side: 'expenses', color: '#ca8a04', light: 'rgba(202,138,4,0.18)' },
  { key: 'other', side: 'expenses', color: '#f87171', light: 'rgba(248,113,113,0.22)' },
]
const hidden = ref(new Set())
function id(c) {
  return `${c.side}:${c.key}`
}
function toggle(c) {
  const next = new Set(hidden.value)
  next.has(id(c)) ? next.delete(id(c)) : next.add(id(c))
  hidden.value = next
}
function categoryLabel(c) {
  return t(`dash_cat_${c.side}_${c.key}`)
}

function part(byCategory, total, c, isFirst) {
  // Older payloads without categories put the whole amount in the first one.
  if (!byCategory) return isFirst ? Number(total ?? 0) : 0
  return Number(byCategory[c.key] ?? 0)
}

const rows = computed(() => {
  const [start, end] = span.value
  const booked = Object.fromEntries(props.months.map((m) => [m.key, m]))
  return available.value
    .filter((k) => k >= start && k <= end)
    .map((k) => {
      const b = booked[k]
      const f = forecastByKey.value[k]
      const row = { key: k, booked: {}, expected: {} }
      categories.forEach((c) => {
        const first = c.key === (c.side === 'revenue' ? 'jobs' : 'wages')
        row.booked[id(c)] = part(b?.[`${c.side}_by`], b?.[c.side], c, first)
        const fSide = c.side === 'revenue' ? 'income' : 'expenses'
        row.expected[id(c)] = showForecast.value ? part(f?.[`${fSide}_by`], f?.[fSide], c, first) : 0
      })
      return row
    })
})

const labels = computed(() => rows.value.map((r) => {
  const [y, m] = r.key.split('-').map(Number)
  const name = new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'short' }).format(new Date(2000, m - 1, 1))
  return y === props.year ? name : `${name} ${String(y).slice(2)}`
}))

const visible = computed(() => categories.filter((c) => !hidden.value.has(id(c))))

const chartData = computed(() => ({
  labels: labels.value,
  datasets: [
    ...visible.value.map((c) => ({
      label: categoryLabel(c),
      data: rows.value.map((r) => r.booked[id(c)]),
      backgroundColor: c.color,
      stack: c.side,
    })),
    ...(showForecast.value ? visible.value.map((c) => ({
      label: `${categoryLabel(c)} (${t('dash_chart_expected')})`,
      data: rows.value.map((r) => r.expected[id(c)]),
      backgroundColor: c.light,
      borderColor: c.color,
      borderWidth: 1.5,
      stack: c.side,
    })) : []),
  ],
}))

const hasData = computed(() => rows.value.some((r) => Object.values(r.booked).some(Boolean) || Object.values(r.expected).some(Boolean)))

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
      legend: { display: false },
      tooltip: {
        filter: (item) => Number(item.raw) !== 0,
        callbacks: {
          label: (item) => ` ${item.dataset.label}: ${formatCurrency(item.raw)}`,
          footer: (items) => {
            const r = rows.value[items[0]?.dataIndex]
            if (!r) return ''
            const net = visible.value.reduce((sum, c) => {
              const v = r.booked[id(c)] + r.expected[id(c)]
              return sum + (c.side === 'revenue' ? v : -v)
            }, 0)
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

const selectClass = 'rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs'
</script>

<template>
  <Card>
    <CardHeader>
      <CardTitle>{{ t('revenue_vs_expenses') }}</CardTitle>
      <CardDescription>{{ t('dash_chart_desc') }}</CardDescription>
      <div class="mt-2 flex flex-wrap items-center gap-3 text-sm">
        <select :value="preset" :class="selectClass" @change="applyPreset($event.target.value)">
          <option value="year">{{ t('dash_range_year_n', { year }) }}</option>
          <option value="previous">{{ t('dash_range_year_n', { year: year - 1 }) }}</option>
          <option value="last12">{{ t('dash_range_last12') }}</option>
          <option value="custom" disabled>{{ t('dash_range_custom') }}</option>
        </select>
        <span class="inline-flex items-center gap-1.5 text-[hsl(var(--muted-foreground))]">
          {{ t('dash_from') }}
          <select v-model="from" :class="selectClass" @change="changeRange"><option v-for="k in available" :key="k" :value="k">{{ k }}</option></select>
          {{ t('dash_to') }}
          <select v-model="to" :class="selectClass" @change="changeRange"><option v-for="k in available" :key="k" :value="k">{{ k }}</option></select>
        </span>
        <label class="inline-flex cursor-pointer items-center gap-1.5">
          <input v-model="showForecast" type="checkbox" class="rounded border-[hsl(var(--border))]" />
          {{ t('dash_show_forecast') }}
        </label>
      </div>
    </CardHeader>
    <CardContent>
      <div class="h-80">
        <Bar v-if="hasData" :data="chartData" :options="options" :plugins="[highlight]" />
        <div v-else class="flex h-full items-center justify-center">
          <p class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('no_data') }}</p>
        </div>
      </div>
      <div class="mt-3 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-xs">
        <template v-for="(c, i) in categories" :key="id(c)">
          <span v-if="i === 3" class="h-3.5 w-px bg-[hsl(var(--border))]" aria-hidden="true" />
          <button
            type="button"
            :class="['inline-flex items-center gap-1.5', hidden.has(id(c)) ? 'text-[hsl(var(--muted-foreground))] line-through opacity-60' : '']"
            :aria-pressed="!hidden.has(id(c))"
            @click="toggle(c)"
          >
            <span class="inline-block h-2.5 w-2.5 rounded-full" :style="{ background: hidden.has(id(c)) ? '#d4d4d8' : c.color }" />
            {{ categoryLabel(c) }}
          </button>
        </template>
        <span class="text-[hsl(var(--muted-foreground))]">{{ t('dash_legend_click_hides') }}</span>
      </div>
      <p class="mt-1 text-center text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_chart_hint') }}</p>
    </CardContent>
  </Card>
</template>
