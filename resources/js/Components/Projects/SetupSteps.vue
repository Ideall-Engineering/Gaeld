<script setup>
import { computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useTranslations } from '@/lib/useTranslations'

// Projects v2: the bar of steps on top of every v2 page, each with its
// state, and the year all v2 pages share.
const props = defineProps({
  status: { type: Object, required: true },
  year: { type: Number, required: true },
  // overview, basics, plan, jobs, reconcile or steering
  current: { type: String, required: true },
})

const { t } = useTranslations()

const hrefs = {
  overview: '/projects/v2',
  basics: '/projects/v2/basics',
  plan: '/projects/v2/plan',
  jobs: '/projects/v2/jobs',
  reconcile: '/projects/v2/reconcile',
  steering: '/projects/v2/steering',
}

const items = computed(() => [
  { key: 'overview', label: `${t('setup_overview')} ${props.status.percent} %`, state: props.status.percent === 100 ? 'done' : 'plain' },
  ...props.status.phases.map(p => ({
    key: p.key,
    label: `${p.number} ${t('setup_phase_' + p.key)}${p.gaps ? ' · ' + p.gaps : ''}`,
    state: p.state,
  })),
  { key: 'steering', label: `5 ${t('steering')}`, state: 'plain' },
])

function classes(item) {
  if (item.key === props.current) return 'bg-[hsl(var(--foreground))] text-[hsl(var(--background))] border-transparent'
  if (item.state === 'gaps') return 'bg-amber-50 text-amber-900 border-amber-300 dark:bg-amber-950 dark:text-amber-200 dark:border-amber-800'
  if (item.state === 'done') return 'bg-emerald-50 text-emerald-900 border-emerald-300 dark:bg-emerald-950 dark:text-emerald-200 dark:border-emerald-800'
  return 'border-[hsl(var(--border))]'
}

const yearOptions = computed(() => {
  const now = new Date().getFullYear()
  return [now + 1, now, now - 1, now - 2].map(y => ({ value: String(y), label: String(y) }))
})

function changeYear(value) {
  router.get(hrefs[props.current], { year: value })
}
</script>

<template>
  <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
    <nav :aria-label="t('setup_steps')" class="flex flex-wrap gap-2 text-sm">
      <Link
        v-for="item in items"
        :key="item.key"
        :href="`${hrefs[item.key]}?year=${year}`"
        :aria-current="item.key === current ? 'page' : undefined"
        class="rounded-full border px-3 py-1.5 font-medium"
        :class="classes(item)"
      >{{ item.label }}</Link>
    </nav>
    <FormSelect id="setup_year" :model-value="String(year)" :label="t('year')" :options="yearOptions" class="w-28" @update:model-value="changeYear" />
  </div>
</template>
