<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import SetupStepCard from '@/Components/Projects/SetupStepCard.vue'
import { useTranslations } from '@/lib/useTranslations'

// Projects v2: every step towards the steering on one page, from top to
// bottom, with what is still missing and which figure it affects.
const props = defineProps({
  year: Number,
  status: Object,
})

const { t } = useTranslations()

const pages = { basics: 'basics', plan: 'plan', jobs: 'jobs', reconcile: 'reconcile' }

const phases = computed(() => props.status.phases.map(p => ({
  ...p,
  steps: props.status.steps.filter(s => s.phase === p.key),
})))

// For each step the figures that read from it.
const feeds = computed(() => {
  const out = {}
  for (const f of props.status.figures) {
    for (const number of f.steps) (out[number] ??= []).push(t('setup_figure_' + f.key))
  }
  return out
})

const firstGap = computed(() => props.status.steps.find(s => s.state === 'gaps'))
</script>

<template>
  <AppLayout :title="t('projects_v2')">
    <Breadcrumb :items="[{ label: t('projects'), href: '/projects' }, { label: t('projects_v2') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="overview" />

    <h1 class="text-2xl font-bold">{{ t('setup_title', { year }) }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_desc') }}</p>

    <section class="mt-6 flex flex-wrap items-center gap-6 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--card))] p-5" :aria-label="t('setup_ready')">
      <div class="min-w-[18rem] flex-1">
        <div class="flex justify-between font-semibold">
          <span>{{ t('setup_ready') }}</span>
          <span>{{ t('setup_ready_count', { ready: status.ready, required: status.required }) }}</span>
        </div>
        <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]" role="progressbar" :aria-valuenow="status.percent" aria-valuemin="0" aria-valuemax="100">
          <div class="h-full bg-emerald-600" :style="{ width: status.percent + '%' }" />
        </div>
      </div>
      <Link
        v-if="firstGap"
        :href="`/projects/v2/${pages[firstGap.phase]}?year=${year}`"
        class="rounded-md bg-[hsl(var(--foreground))] px-4 py-2.5 text-sm font-semibold text-[hsl(var(--background))]"
      >{{ t('setup_next_gap', { step: firstGap.number }) }}</Link>
      <span v-else class="text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ t('setup_all_done') }}</span>
    </section>

    <section v-for="phase in phases" :key="phase.key" class="mt-8">
      <div class="flex flex-wrap items-baseline justify-between gap-3">
        <h2 class="text-lg font-bold">{{ phase.number }}. {{ t('setup_phase_' + phase.key) }}
          <span class="ml-2 text-sm font-normal text-[hsl(var(--muted-foreground))]">{{ t('setup_phase_' + phase.key + '_when') }}</span>
        </h2>
        <Link :href="`/projects/v2/${pages[phase.key]}?year=${year}`" class="text-sm font-medium underline">{{ t('setup_open_phase') }}</Link>
      </div>
      <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        <SetupStepCard v-for="step in phase.steps" :key="step.key" :step="step">
          <p class="border-t border-[hsl(var(--border))] pt-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('setup_feeds') }}: {{ (feeds[step.number] ?? []).join(', ') }}</p>
        </SetupStepCard>
      </div>
    </section>

    <section class="mt-10 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--card))] p-5">
      <h2 class="text-lg font-bold">{{ t('setup_figures_title') }}</h2>
      <p class="mb-3 text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_figures_desc') }}</p>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[36rem] text-sm">
          <thead>
            <tr class="text-left text-[hsl(var(--muted-foreground))]">
              <th class="border-b border-[hsl(var(--border))] px-2 py-2 font-semibold">{{ t('setup_figure') }}</th>
              <th class="border-b border-[hsl(var(--border))] px-2 py-2 font-semibold">{{ t('setup_figure_steps') }}</th>
              <th class="border-b border-[hsl(var(--border))] px-2 py-2 font-semibold">{{ t('status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="f in status.figures" :key="f.key">
              <td class="border-b border-[hsl(var(--border))] px-2 py-2 font-medium">{{ t('setup_figure_' + f.key) }}</td>
              <td class="border-b border-[hsl(var(--border))] px-2 py-2">{{ f.steps.join(', ') }}</td>
              <td class="border-b border-[hsl(var(--border))] px-2 py-2">
                <span v-if="f.complete" class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100">{{ t('setup_complete') }}</span>
                <span v-else class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-900 dark:text-amber-100">{{ t('setup_incomplete', { steps: f.missing.join(', ') }) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </AppLayout>
</template>
