<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import SetupStepCard from '@/Components/Projects/SetupStepCard.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'

// Projects v2, step 1: what lives in other modules and the steering reads.
// Shown together and checked here; changed where it lives.
const props = defineProps({
  year: Number,
  status: Object,
  people: Array,
  bankAccounts: Array,
  recurring: Array,
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const step = key => props.status.steps.find(s => s.key === key)
const today = new Date().toISOString().slice(0, 10)
const th = 'border-b border-[hsl(var(--border))] px-3 py-2 text-left font-semibold text-[hsl(var(--muted-foreground))]'
const td = 'border-b border-[hsl(var(--border))] px-3 py-2'
const missing = 'bg-amber-50 font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200'
const hasPeople = computed(() => props.people.length > 0)
</script>

<template>
  <AppLayout :title="t('setup_phase_basics')">
    <Breadcrumb :items="[{ label: t('projects_v2'), href: `/projects/v2?year=${year}` }, { label: t('setup_phase_basics') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="basics" />
    <h1 class="text-2xl font-bold">1. {{ t('setup_phase_basics') }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_phase_basics_desc') }}</p>

    <div class="mt-6 space-y-4">
      <SetupStepCard :step="step('people')">
        <template #actions><Link href="/payroll/employees" class="text-sm font-medium underline">{{ t('setup_edit_in_payroll') }}</Link></template>
        <div v-if="hasPeople" class="overflow-x-auto">
          <table class="w-full min-w-[32rem] text-sm">
            <thead><tr><th :class="th">{{ t('name') }}</th><th :class="th">{{ t('setup_role') }}</th><th :class="[th, 'text-right']">{{ t('setup_monthly_salary') }}</th></tr></thead>
            <tbody>
              <tr v-for="p in people" :key="p.id">
                <td :class="td">{{ p.name }}</td>
                <td :class="td">{{ p.owner ? t('setup_role_owner') : t('setup_role_staff') }}</td>
                <td :class="[td, 'text-right tabular-nums', Number(p.gross_salary) > 0 ? '' : missing]">{{ Number(p.gross_salary) > 0 ? formatCurrency(p.gross_salary) : t('setup_missing') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('bank')">
        <template #actions><Link href="/banking" class="text-sm font-medium underline">{{ t('setup_edit_bank') }}</Link></template>
        <div v-if="bankAccounts.length" class="overflow-x-auto">
          <table class="w-full min-w-[32rem] text-sm">
            <thead><tr><th :class="th">{{ t('name') }}</th><th :class="[th, 'text-right']">{{ t('setup_balance_today') }}</th><th :class="[th, 'text-right']">{{ t('setup_balance_opening', { year }) }}</th></tr></thead>
            <tbody>
              <tr v-for="a in bankAccounts" :key="a.id">
                <td :class="td">{{ a.name }}</td>
                <td v-if="a.linked" :class="[td, 'text-right tabular-nums']">{{ formatCurrency(a.balance_today) }}</td>
                <td v-if="a.linked" :class="[td, 'text-right tabular-nums']">{{ formatCurrency(a.balance_opening) }}</td>
                <td v-if="!a.linked" colspan="2" :class="[td, missing]">{{ t('setup_bank_unlinked') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('recurring')">
        <template #actions><Link href="/expenses/recurring" class="text-sm font-medium underline">{{ t('setup_edit_recurring') }}</Link></template>
        <div v-if="recurring.length" class="overflow-x-auto">
          <table class="w-full min-w-[36rem] text-sm">
            <thead><tr><th :class="th">{{ t('description') }}</th><th :class="th">{{ t('account') }}</th><th :class="[th, 'text-right']">{{ t('amount') }}</th><th :class="th">{{ t('setup_next_due') }}</th></tr></thead>
            <tbody>
              <tr v-for="r in recurring" :key="r.id">
                <td :class="td"><Link :href="`/expenses/recurring/${r.uuid}/edit`" class="underline">{{ r.label }}</Link></td>
                <td :class="td">{{ r.account || '' }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(r.amount) }}</td>
                <td :class="[td, r.next_due_date && r.next_due_date < today ? missing : '']">{{ r.next_due_date ? formatDate(r.next_due_date) : '' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>
    </div>

    <Link :href="`/projects/v2/plan?year=${year}`" class="mt-6 inline-flex rounded-md bg-[hsl(var(--foreground))] px-4 py-2.5 text-sm font-semibold text-[hsl(var(--background))]">{{ t('setup_continue', { step: '2 ' + t('setup_phase_plan') }) }}</Link>
  </AppLayout>
</template>
