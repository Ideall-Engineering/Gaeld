<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import Button from '@/Components/UI/Button.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import SetupStepCard from '@/Components/Projects/SetupStepCard.vue'
import ProjectFormModal from '@/Components/Projects/ProjectFormModal.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { Pencil, Plus } from 'lucide-vue-next'

// Projects v2, step 3: every job that matters for the year with the four
// things the steering needs, the missing ones marked; then acquisitions
// and internal settlements.
const props = defineProps({
  year: Number,
  status: Object,
  projects: Array,
  gaps: Object,
  acquisitions: Array,
  settlements: Number,
  contacts: Array,
  employees: Array,
  kinds: Array,
  statuses: Array,
  can: Object,
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const step = key => props.status.steps.find(s => s.key === key)
const th = 'border-b border-[hsl(var(--border))] px-3 py-2 text-left font-semibold text-[hsl(var(--muted-foreground))]'
const td = 'border-b border-[hsl(var(--border))] px-3 py-2'
const missing = 'bg-amber-50 font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200'

const onlyGaps = ref(false)
const byId = computed(() => Object.fromEntries(props.projects.map(p => [p.id, p])))
const names = computed(() => Object.fromEntries(props.employees.map(e => [e.id, e.name])))
const statusLabel = value => props.statuses.find(s => s.value === value)?.label ?? value

function groupOf(job) {
  let group = ''
  let cursor = job.parent_id ? byId.value[job.parent_id] : null
  for (let depth = 0; cursor && depth < 32; depth++) {
    if (cursor.kind === 'area') group = cursor.name
    cursor = cursor.parent_id ? byId.value[cursor.parent_id] : null
  }
  return group
}

function people(job) {
  let cursor = job
  for (let depth = 0; cursor && depth < 32; depth++) {
    if (cursor.shares?.length) {
      const text = cursor.shares.map(s => `${names.value[s.employee_id] ?? ''} ${s.share} %`).join(', ')
      return cursor === job ? text : `${text} (${t('setup_inherited')})`
    }
    cursor = cursor.parent_id ? byId.value[cursor.parent_id] : null
  }
  return ''
}

function money(job) {
  if (job.payment_expected_on) return `${t('setup_money_payment')} ${formatDate(job.payment_expected_on)}`
  if (job.billing_month) return `${t('setup_money_billing')} ${job.billing_month.slice(5, 7)}.${job.billing_month.slice(0, 4)}`
  if (job.target_date) return `${t('setup_money_target')} ${formatDate(job.target_date)}`
  return ''
}

const groups = computed(() => {
  const out = []
  const index = {}
  for (const p of props.projects) {
    const jobGaps = props.gaps[p.id]
    if (!jobGaps || (onlyGaps.value && jobGaps.length === 0)) continue
    const name = groupOf(p) || t('setup_no_project')
    if (!index[name]) { index[name] = { name, jobs: [] }; out.push(index[name]) }
    index[name].jobs.push({ ...p, gapKeys: jobGaps, people: people(p), money: money(p) })
  }
  return out
})

const gapCount = computed(() => Object.values(props.gaps).filter(g => g.length).length)

const showForm = ref(false)
const editing = ref(null)
const formOptions = computed(() => ({ projects: props.projects, contacts: props.contacts, employees: props.employees, kinds: props.kinds, statuses: props.statuses }))
function openEdit(job) { editing.value = job; showForm.value = true }
function openCreate() { editing.value = null; showForm.value = true }

const withoutCarrier = computed(() => props.acquisitions.filter(a => a.people === 0))
</script>

<template>
  <AppLayout :title="t('setup_phase_jobs')">
    <Breadcrumb :items="[{ label: t('projects_v2'), href: `/projects/v2?year=${year}` }, { label: t('setup_phase_jobs') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="jobs" />
    <h1 class="text-2xl font-bold">3. {{ t('setup_phase_jobs') }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_phase_jobs_desc') }}</p>

    <div class="mt-6 space-y-4">
      <SetupStepCard :step="step('jobs')">
        <template #actions>
          <Button size="sm" :variant="onlyGaps ? 'default' : 'outline'" :aria-pressed="onlyGaps" @click="onlyGaps = !onlyGaps">{{ t('setup_only_gaps', { count: gapCount }) }}</Button>
          <Button v-if="can.manage" size="sm" @click="openCreate"><Plus class="mr-1 h-4 w-4" /> {{ t('job_new') }}</Button>
        </template>
        <ol class="mb-3 list-decimal space-y-0.5 pl-5 text-sm text-[hsl(var(--muted-foreground))]">
          <li>{{ t('setup_job_needs_status') }}</li>
          <li>{{ t('setup_job_needs_amount') }}</li>
          <li>{{ t('setup_job_needs_date') }}</li>
          <li>{{ t('setup_job_needs_people') }}</li>
        </ol>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[52rem] text-sm">
            <thead><tr>
              <th :class="th">{{ t('jobs') }}</th><th :class="th">{{ t('status') }}</th>
              <th :class="[th, 'text-right']">{{ t('setup_expected') }}</th><th :class="th">{{ t('setup_money_when') }}</th>
              <th :class="th">{{ t('setup_people') }}</th><th :class="th">{{ t('setup_state') }}</th>
              <th v-if="can.manage" :class="th"><span class="sr-only">{{ t('edit') }}</span></th>
            </tr></thead>
            <tbody>
              <template v-for="g in groups" :key="g.name">
                <tr><td :colspan="can.manage ? 7 : 6" class="border-b border-[hsl(var(--border))] px-3 pb-1 pt-3 text-xs font-bold uppercase tracking-wide text-[hsl(var(--muted-foreground))]">{{ g.name }}</td></tr>
                <tr v-for="job in g.jobs" :key="job.id">
                  <td :class="td"><Link :href="`/projects/${job.id}/report`" class="underline"><span class="text-[hsl(var(--muted-foreground))]">{{ job.code }}</span> {{ job.name }}</Link></td>
                  <td :class="td">{{ statusLabel(job.status) }}</td>
                  <td :class="[td, 'text-right tabular-nums', job.gapKeys.includes('no_amount') ? missing : '']">{{ job.expected_amount !== null ? formatCurrency(job.expected_amount) : (job.gapKeys.includes('no_amount') ? t('setup_missing') : '') }}</td>
                  <td :class="[td, job.gapKeys.includes('no_date') ? missing : '']">{{ job.money || (job.gapKeys.includes('no_date') ? t('setup_missing') : '') }}</td>
                  <td :class="[td, job.gapKeys.includes('no_people') ? missing : '']">{{ job.gapKeys.includes('no_people') ? t('setup_missing') : job.people }}</td>
                  <td :class="td">
                    <span v-if="job.gapKeys.length === 0" class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100">{{ t('setup_complete') }}</span>
                    <span v-else class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-900 dark:text-amber-100">{{ job.gapKeys.map(k => t('setup_job_gap_' + k)).join(', ') }}</span>
                  </td>
                  <td v-if="can.manage" :class="[td, 'text-right']"><Button size="sm" variant="ghost" :aria-label="t('job_edit')" @click="openEdit(job)"><Pencil class="h-4 w-4" /></Button></td>
                </tr>
              </template>
              <tr v-if="groups.length === 0"><td :colspan="can.manage ? 7 : 6" :class="[td, 'text-[hsl(var(--muted-foreground))]']">{{ t('setup_no_jobs') }}</td></tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('acquisitions')">
        <template #actions><Link :href="`/projects/acquisitions?year=${year}`" class="text-sm font-medium underline">{{ t('setup_edit_acquisitions') }}</Link></template>
        <div v-if="withoutCarrier.length" class="overflow-x-auto">
          <table class="w-full min-w-[32rem] text-sm">
            <thead><tr><th :class="th">{{ t('date') }}</th><th :class="th">{{ t('description') }}</th><th :class="[th, 'text-right']">{{ t('amount') }}</th><th :class="th">{{ t('setup_carried_by') }}</th></tr></thead>
            <tbody>
              <tr v-for="a in withoutCarrier" :key="a.id">
                <td :class="td">{{ formatDate(a.purchased_on) }}</td>
                <td :class="td">{{ a.item }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(a.gross_amount) }}</td>
                <td :class="[td, missing]">{{ t('setup_missing') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('settlements')">
        <template #actions><Link :href="`/projects/general-costs?year=${year}`" class="text-sm font-medium underline">{{ t('setup_edit_settlements') }}</Link></template>
        <p class="text-sm">{{ t('setup_settlements_count', { count: settlements }) }}</p>
      </SetupStepCard>
    </div>

    <Link :href="`/projects/v2/reconcile?year=${year}`" class="mt-6 inline-flex rounded-md bg-[hsl(var(--foreground))] px-4 py-2.5 text-sm font-semibold text-[hsl(var(--background))]">{{ t('setup_continue', { step: '4 ' + t('setup_phase_reconcile') }) }}</Link>

    <ProjectFormModal :open="showForm" :project="editing" :preset="{ kind: 'project' }" :options="formOptions" :can-steer="can.steer" :can-delete="can.manage" :can-invoice="can.allocate" @close="showForm = false" />
  </AppLayout>
</template>
