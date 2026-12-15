<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import SetupStepCard from '@/Components/Projects/SetupStepCard.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'

// Projects v2, step 4: how far the receipts of the year are allocated, the
// first open ones, and the review list. Allocating happens in the inbox.
const props = defineProps({
  year: Number,
  status: Object,
  coverage: Object,
  openLines: Array,
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const step = key => props.status.steps.find(s => s.key === key)
const th = 'border-b border-[hsl(var(--border))] px-3 py-2 text-left font-semibold text-[hsl(var(--muted-foreground))]'
const td = 'border-b border-[hsl(var(--border))] px-3 py-2'
const percent = computed(() => props.coverage.total ? Math.floor(props.coverage.done * 100 / props.coverage.total) : 100)
const linkClass = 'rounded-md bg-[hsl(var(--foreground))] px-3 py-2 text-sm font-semibold text-[hsl(var(--background))]'
</script>

<template>
  <AppLayout :title="t('setup_phase_reconcile')">
    <Breadcrumb :items="[{ label: t('projects_v2'), href: `/projects/v2?year=${year}` }, { label: t('setup_phase_reconcile') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="reconcile" />
    <h1 class="text-2xl font-bold">4. {{ t('setup_phase_reconcile') }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_phase_reconcile_desc') }}</p>

    <section class="mt-6 rounded-lg border border-[hsl(var(--border))] bg-[hsl(var(--card))] p-5">
      <div class="flex flex-wrap justify-between gap-2 font-semibold">
        <span>{{ t('setup_allocated', { done: coverage.done, total: coverage.total }) }}</span><span>{{ percent }} %</span>
      </div>
      <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100">
        <div class="h-full bg-emerald-600" :style="{ width: percent + '%' }" />
      </div>
      <p class="mt-2 text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_allocated_hidden', { count: coverage.corrections }) }}</p>
    </section>

    <div class="mt-4 space-y-4">
      <SetupStepCard :step="step('allocate')">
        <template #actions><Link :href="`/projects/unallocated?year=${year}`" :class="linkClass">{{ t('setup_open_inbox') }}</Link></template>
        <div v-if="openLines.length" class="overflow-x-auto">
          <table class="w-full min-w-[40rem] text-sm">
            <thead><tr><th :class="th">{{ t('date') }}</th><th :class="th">{{ t('description') }}</th><th :class="th">{{ t('account') }}</th><th :class="[th, 'text-right']">{{ t('amount') }}</th></tr></thead>
            <tbody>
              <tr v-for="line in openLines" :key="line.id">
                <td :class="td">{{ formatDate(line.date) }}</td>
                <td :class="td">{{ line.text }}</td>
                <td :class="td">{{ line.account }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(line.amount) }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="coverage.open > openLines.length" class="mt-2 text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_more_open', { count: coverage.open - openLines.length }) }}</p>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('reviews')">
        <template #actions><Link href="/projects/allocation-reviews" class="text-sm font-medium underline">{{ t('setup_open_reviews') }}</Link></template>
      </SetupStepCard>
    </div>

    <Link :href="`/projects/v2/steering?year=${year}`" class="mt-6 inline-flex rounded-md bg-[hsl(var(--foreground))] px-4 py-2.5 text-sm font-semibold text-[hsl(var(--background))]">{{ t('setup_continue', { step: '5 ' + t('steering') }) }}</Link>
  </AppLayout>
</template>
