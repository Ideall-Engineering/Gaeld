<script setup>
import { computed } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Breadcrumb from '@/Components/UI/Breadcrumb.vue'
import Button from '@/Components/UI/Button.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import SetupSteps from '@/Components/Projects/SetupSteps.vue'
import SetupStepCard from '@/Components/Projects/SetupStepCard.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { Copy, Plus, Trash2 } from 'lucide-vue-next'

// Projects v2, step 2: what the year costs without jobs and what the people
// draw. Drawings and single expenses are entered here; cost blocks are
// edited on the general costs page, as before.
const props = defineProps({
  year: Number,
  status: Object,
  blocks: Array,
  drawings: Object,
  planned: Array,
  employees: Array,
  blockOptions: Object,
  canCopyPrevious: Boolean,
  can: Object,
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const step = key => props.status.steps.find(s => s.key === key)
const th = 'border-b border-[hsl(var(--border))] px-3 py-2 text-left font-semibold text-[hsl(var(--muted-foreground))]'
const td = 'border-b border-[hsl(var(--border))] px-3 py-2'
const missing = 'bg-amber-50 font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200'

function copyPrevious() {
  router.post('/projects/plan/copy-previous', { year: props.year }, { preserveScroll: true })
}

const employeeOptions = computed(() => props.employees.map(e => ({ value: e.id, label: e.name })))
const itemForm = useForm({ year: props.year, employee_id: props.drawings.owners_without[0]?.id ?? props.employees[0]?.id ?? '', label: '', amount: '' })
function addItem() {
  itemForm.post('/projects/steering/items', { preserveScroll: true, onSuccess: () => { itemForm.label = ''; itemForm.amount = '' } })
}
function removeItem(item) {
  router.delete(`/projects/steering/items/${item.id}`, { preserveScroll: true })
}

const accountOptions = computed(() => [{ value: '', label: '' }, ...(props.blockOptions.accounts ?? []).map(a => ({ value: a.code, label: `${a.code} ${a.name}` }))])
const plannedForm = useForm({ date: '', label: '', amount: '', vat_amount: '', account_code: '' })
function addPlanned() {
  plannedForm.post('/projects/steering/planned-expenses', { preserveScroll: true, onSuccess: () => plannedForm.reset() })
}
function removePlanned(row) {
  router.delete(`/projects/steering/planned-expenses/${row.id}`, { preserveScroll: true })
}
</script>

<template>
  <AppLayout :title="t('setup_phase_plan')">
    <Breadcrumb :items="[{ label: t('projects_v2'), href: `/projects/v2?year=${year}` }, { label: t('setup_phase_plan') }]" class="mb-4" />
    <SetupSteps :status="status" :year="year" current="plan" />
    <h1 class="text-2xl font-bold">2. {{ t('setup_phase_plan') }} {{ year }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_phase_plan_desc') }}</p>

    <div class="mt-6 space-y-4">
      <SetupStepCard :step="step('blocks')">
        <template #actions>
          <Button v-if="can.manage && canCopyPrevious" size="sm" variant="outline" @click="copyPrevious"><Copy class="mr-1 h-4 w-4" /> {{ t('budget_groups_copy_previous') }}</Button>
          <Link :href="`/projects/general-costs?year=${year}`" class="text-sm font-medium underline">{{ t('setup_edit_blocks') }}</Link>
        </template>
        <div v-if="blocks.length" class="overflow-x-auto">
          <table class="w-full min-w-[40rem] text-sm">
            <thead><tr><th :class="th">{{ t('name') }}</th><th :class="th">{{ t('budget_group_accounts') }}</th><th :class="[th, 'text-right']">{{ t('budget_group_plan') }}</th><th :class="th">{{ t('setup_carried_by') }}</th></tr></thead>
            <tbody>
              <tr v-for="b in blocks" :key="b.id">
                <td :class="td">{{ b.name }}</td>
                <td :class="[td, b.accounts.length ? '' : missing]">{{ b.accounts.length ? b.accounts.join(', ') : t('setup_missing') }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ b.plan_amount !== null ? formatCurrency(b.plan_amount) : t('setup_plan_from_budget') }}</td>
                <td :class="[td, b.people.length ? '' : 'text-[hsl(var(--muted-foreground))]']">{{ b.people.length ? b.people.map(p => `${p.name} ${p.carry_share} %`).join(', ') : t('setup_carry_equal') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </SetupStepCard>

      <SetupStepCard :step="step('drawings')">
        <div class="overflow-x-auto">
          <table class="w-full min-w-[32rem] text-sm">
            <thead><tr><th :class="th">{{ t('acquisition_person') }}</th><th :class="th">{{ t('steering_item_label') }}</th><th :class="[th, 'text-right']">{{ t('amount') }}</th><th v-if="can.steer" :class="th"><span class="sr-only">{{ t('delete') }}</span></th></tr></thead>
            <tbody>
              <tr v-for="item in drawings.items" :key="item.id">
                <td :class="td">{{ item.name }}</td>
                <td :class="td">{{ item.label }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(item.amount) }}</td>
                <td v-if="can.steer" :class="[td, 'text-right']"><Button size="sm" variant="ghost" :aria-label="t('delete')" @click="removeItem(item)"><Trash2 class="h-4 w-4" /></Button></td>
              </tr>
              <tr v-for="p in drawings.owners_without" :key="'missing-' + p.id">
                <td :class="td">{{ p.name }}</td>
                <td :colspan="can.steer ? 3 : 2" :class="[td, missing]">{{ t('setup_drawings_none') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <form v-if="can.steer" class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="addItem">
          <FormSelect id="drawing_person" v-model="itemForm.employee_id" :label="t('acquisition_person')" :options="employeeOptions" :error="itemForm.errors.employee_id" class="w-48" />
          <FormInput id="drawing_label" v-model="itemForm.label" :label="t('steering_item_label')" :placeholder="t('steering_item_placeholder')" :error="itemForm.errors.label" class="min-w-[12rem] flex-1" />
          <FormInput id="drawing_amount" v-model="itemForm.amount" type="number" step="0.01" :label="t('amount')" :error="itemForm.errors.amount" class="w-36" />
          <Button type="submit" size="sm" :disabled="itemForm.processing"><Plus class="mr-1 h-4 w-4" /> {{ t('add') }}</Button>
        </form>
      </SetupStepCard>

      <SetupStepCard :step="step('planned')">
        <div v-if="planned.length" class="overflow-x-auto">
          <table class="w-full min-w-[32rem] text-sm">
            <thead><tr><th :class="th">{{ t('date') }}</th><th :class="th">{{ t('description') }}</th><th :class="th">{{ t('account') }}</th><th :class="[th, 'text-right']">{{ t('amount') }}</th><th v-if="can.steer" :class="th"><span class="sr-only">{{ t('delete') }}</span></th></tr></thead>
            <tbody>
              <tr v-for="row in planned" :key="row.id">
                <td :class="td">{{ formatDate(row.date) }}</td>
                <td :class="td">{{ row.label }}</td>
                <td :class="td">{{ row.account_code || '' }}</td>
                <td :class="[td, 'text-right tabular-nums']">{{ formatCurrency(row.amount) }}</td>
                <td v-if="can.steer" :class="[td, 'text-right']"><Button size="sm" variant="ghost" :aria-label="t('delete')" @click="removePlanned(row)"><Trash2 class="h-4 w-4" /></Button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <form v-if="can.steer" class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="addPlanned">
          <FormInput id="planned_date" v-model="plannedForm.date" type="date" :label="t('date')" :error="plannedForm.errors.date" class="w-40" />
          <FormInput id="planned_label" v-model="plannedForm.label" :label="t('description')" :placeholder="t('steering_planned_placeholder')" :error="plannedForm.errors.label" class="min-w-[12rem] flex-1" />
          <FormSelect id="planned_account" v-model="plannedForm.account_code" :label="t('account')" :options="accountOptions" :error="plannedForm.errors.account_code" class="w-56" />
          <FormInput id="planned_amount" v-model="plannedForm.amount" type="number" step="0.01" :label="t('steering_planned_amount_net')" :error="plannedForm.errors.amount" class="w-32" />
          <FormInput id="planned_vat" v-model="plannedForm.vat_amount" type="number" step="0.01" min="0" :label="t('steering_planned_vat')" :error="plannedForm.errors.vat_amount" class="w-28" />
          <Button type="submit" size="sm" :disabled="plannedForm.processing"><Plus class="mr-1 h-4 w-4" /> {{ t('add') }}</Button>
        </form>
      </SetupStepCard>
    </div>

    <Link :href="`/projects/v2/jobs?year=${year}`" class="mt-6 inline-flex rounded-md bg-[hsl(var(--foreground))] px-4 py-2.5 text-sm font-semibold text-[hsl(var(--background))]">{{ t('setup_continue', { step: '3 ' + t('setup_phase_jobs') }) }}</Link>
  </AppLayout>
</template>
