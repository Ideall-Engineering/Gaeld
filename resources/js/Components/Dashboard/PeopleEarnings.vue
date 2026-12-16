<script setup>
import { computed } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardDescription from '@/Components/UI/CardDescription.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { Link } from '@inertiajs/vue3'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { intlLocale } from '@/lib/utils'

/**
 * Who earns how much and when: one box per person with what came in
 * (by the day of payment) and what is still expected, month by month.
 * "Details" and a month's bar open the person's own page.
 */
const props = defineProps({
  people: { type: Array, default: () => [] },
  result: { type: Object, default: null },
  year: { type: Number, required: true },
})

const { t } = useTranslations()
const { formatCurrency, locale } = useFormatters()

const monthLetters = computed(() => Array.from({ length: 12 }, (_, i) =>
  new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'narrow' }).format(new Date(2000, i, 1))
))

function num(value) {
  const n = Number(value)
  return Number.isFinite(n) ? n : 0
}

// One scale for all boxes, so people can be compared at a glance.
const max = computed(() => Math.max(1, ...props.people.flatMap((p) => p.months.map((m) => num(m.booked) + num(m.expected)))))

function height(value) {
  return `${Math.round((Math.max(0, num(value)) / max.value) * 100)}%`
}

function personUrl(person, month = null) {
  const params = new URLSearchParams({ year: String(props.year) })
  if (month) params.set('month', `${props.year}-${String(month).padStart(2, '0')}`)
  return `/dashboard/people/${encodeURIComponent(person.employee_id)}?${params}`
}

function title(person, m) {
  return `${monthLetters.value[m.month - 1]}: ${t('dash_people_received')} ${formatCurrency(m.booked)}, ${t('dash_people_expected')} ${formatCurrency(m.expected)}`
}
</script>

<template>
  <Card>
    <CardHeader>
      <CardTitle>{{ t('dash_people_title') }}</CardTitle>
      <CardDescription>{{ t('dash_people_desc') }}</CardDescription>
    </CardHeader>
    <CardContent>
      <div v-if="people.length" class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div v-for="person in people" :key="person.employee_id" class="rounded-lg border border-[hsl(var(--border))] p-3">
          <div class="mb-2 flex items-center justify-between">
            <span class="font-semibold">{{ person.name }}</span>
            <Link :href="personUrl(person)" class="text-xs font-medium text-[hsl(var(--primary))] hover:underline">
              {{ t('dash_details') }} ›
            </Link>
          </div>
          <div class="flex gap-4">
            <div class="flex-1">
              <div class="flex h-24 items-end gap-1">
                <Link
                  v-for="m in person.months"
                  :key="m.month"
                  :href="personUrl(person, m.month)"
                  class="flex h-full flex-1 flex-col justify-end hover:opacity-80"
                  :title="title(person, m)"
                >
                  <div
                    v-if="num(m.expected) > 0"
                    class="rounded-t-sm border border-dashed border-green-500 bg-green-500/20"
                    :style="{ height: height(m.expected) }"
                  />
                  <div
                    v-if="num(m.booked) > 0"
                    :class="['bg-green-600', num(m.expected) > 0 ? '' : 'rounded-t-sm']"
                    :style="{ height: height(m.booked) }"
                  />
                </Link>
              </div>
              <div class="mt-1 flex gap-1 text-center text-[10px] text-[hsl(var(--muted-foreground))]">
                <span v-for="(letter, i) in monthLetters" :key="i" class="flex-1">{{ letter }}</span>
              </div>
            </div>
            <dl class="w-40 shrink-0 space-y-1 text-xs">
              <div class="flex justify-between gap-2"><dt>{{ t('dash_people_received') }}</dt><dd class="tabular-nums">{{ formatCurrency(person.received) }}</dd></div>
              <div class="flex justify-between gap-2 text-[hsl(var(--muted-foreground))]"><dt>{{ t('dash_people_expected') }}</dt><dd class="tabular-nums">{{ formatCurrency(person.expected) }}</dd></div>
              <div class="flex justify-between gap-2"><dt>{{ t('dash_people_drawn') }}</dt><dd class="tabular-nums">{{ formatCurrency(person.drawn) }}</dd></div>
              <div class="flex justify-between gap-2 border-t border-[hsl(var(--border))] pt-1 font-semibold">
                <dt>{{ t('dash_people_play') }}</dt>
                <dd :class="['tabular-nums', num(person.play) < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400']">{{ formatCurrency(person.play) }}</dd>
              </div>
            </dl>
          </div>
        </div>
      </div>
      <p v-else class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('dash_people_empty') }}</p>

      <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-[hsl(var(--muted-foreground))]">
        <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 bg-green-600" />{{ t('dash_legend_booked') }}</span>
        <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 border border-dashed border-green-500 bg-green-500/20" />{{ t('dash_legend_expected') }}</span>
      </div>

      <div v-if="result" class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 rounded-md bg-[hsl(var(--muted))] px-3 py-2 text-xs">
        <span class="font-semibold">{{ t('dash_result_line', { year }) }}:</span>
        <span>{{ t('dash_result_booked') }} {{ formatCurrency(result.booked_result) }}</span>
        <span>+ {{ t('dash_result_expected') }} {{ formatCurrency(Number(result.expected_income ?? 0) - Number(result.expected_expenses ?? 0)) }}</span>
        <span>= {{ t('dash_result_before') }} <strong>{{ formatCurrency(result.profit_before) }}</strong></span>
        <span>− {{ t('dash_people_play') }} {{ formatCurrency(result.play) }}</span>
        <span>= {{ t('dash_result_after') }} <strong>{{ formatCurrency(result.profit_after) }}</strong></span>
        <span class="ml-auto">{{ t('dash_result_bank') }} {{ formatCurrency(result.opening_bank) }} → {{ formatCurrency(result.bank_end) }}</span>
        <Link :href="`/projects/v2/steering?year=${year}`" class="text-[hsl(var(--primary))] hover:underline">{{ t('dash_open_steering') }} ›</Link>
      </div>
    </CardContent>
  </Card>
</template>
