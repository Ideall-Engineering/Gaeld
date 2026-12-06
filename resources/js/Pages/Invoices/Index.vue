<script setup>
import { Link, router } from '@inertiajs/vue3'
import AppLayout from '@/Components/AppLayout.vue'
import Button from '@/Components/UI/Button.vue'
import Badge from '@/Components/UI/Badge.vue'
import DataTable from '@/Components/UI/DataTable.vue'
import ConfirmDialog from '@/Components/UI/ConfirmDialog.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { Plus, Pencil, Trash2, Copy, Eye, FileText, Download } from 'lucide-vue-next'
import HelpText from '@/Components/HelpText.vue'
import EmptyState from '@/Components/UI/EmptyState.vue'
import { ref, computed } from 'vue'
import { usePermissions } from '@/lib/usePermissions'
import StatusMenu from '@/Components/Invoices/StatusMenu.vue'
import InlineDate from '@/Components/Invoices/InlineDate.vue'
import InvoiceTabs from '@/Components/Invoices/InvoiceTabs.vue'
import StatusColumn from '@/Components/UI/StatusColumn.vue'

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const { can } = usePermissions()

function daysOverdue(dueDate) {
  if (!dueDate) return 0
  const diff = new Date() - new Date(dueDate)
  return Math.floor(diff / (1000 * 60 * 60 * 24))
}

function isInvoiceOverdue(row) {
  return row.status === 'sent' && row.due_date && new Date(row.due_date) < new Date()
}

const props = defineProps({
  invoices: Object,
  // Drafts whose empty job Gäld made: invoice id => job code.
  ownJobs: { type: Object, default: () => ({}) },
  states: { type: Array, default: () => [] },
  query: {
    type: Object,
    default: () => ({ sort: 'issue_date', direction: 'desc', search: '', filter: { type: 'invoice' } }),
  },
})

const deleteTarget = ref(null)
const deleting = ref(false)
const deleteWithJob = ref(true)
const targetJob = computed(() => (deleteTarget.value ? props.ownJobs?.[deleteTarget.value.id] : null))

function confirmDelete(invoice) {
  deleteWithJob.value = true
  deleteTarget.value = invoice
}

function executeDelete() {
  if (!deleteTarget.value) return
  deleting.value = true
  router.delete(`/invoices/${deleteTarget.value.id}`, {
    data: { with_job: !!targetJob.value && deleteWithJob.value },
    onFinish: () => {
      deleting.value = false
      deleteTarget.value = null
    },
  })
}

function duplicate(invoice) {
  router.post(`/invoices/${invoice.id}/duplicate`)
}

function applyQuery(params) {
  router.get('/invoices', {
    ...props.query,
    ...params,
    page: 1,
  }, { preserveState: true, replace: true })
}

function handleSort({ sort, direction }) {
  applyQuery({ sort, direction })
}

function handleSearch(search) {
  applyQuery({ search })
}

function handleFilter({ key, value }) {
  applyQuery({ filter: { ...props.query.filter, [key]: value } })
}

// Changes right in the list: dates of a draft, and the next status step.
function setDate(invoice, field, value) {
  if (field === 'issue_date' && !value) return
  router.patch(`/invoices/${invoice.id}/dates`, { [field]: value || null }, { preserveScroll: true, preserveState: true })
}

const isDraftEditable = row => row.status === 'draft' && !row.archived_at && can('invoicing.edit')
const totalLink = row => (isDraftEditable(row) ? `/invoices/${row.id}/edit#lines` : `/invoices/${row.id}`)

function statusOptions(row) {
  if (row.archived_at) return []
  const options = []
  if (row.status === 'draft' && can('invoicing.finalize')) {
    options.push({ key: 'finalize', label: t('finalize') })
  }
  if (row.status === 'sent' || row.status === 'overdue') {
    if (can('invoicing.record-payment')) options.push({ key: 'payment', label: t('record_payment') })
    // With payments an invoice neither goes back to draft nor is cancelled.
    const unpaid = !Number(row.payments_sum_amount ?? 0)
    if (can('invoicing.edit') && unpaid) options.push({ key: 'revert', label: t('revert_to_draft') })
    if (can('invoicing.edit') && unpaid) options.push({ key: 'cancel', label: t('cancel_invoice'), destructive: true })
  }
  return options
}

const pendingStep = ref(null)
const stepping = ref(false)

const stepConfirm = computed(() => {
  const step = pendingStep.value
  if (!step) return {}
  const number = step.invoice.number
  return {
    finalize: { title: t('finalize'), message: t('invoice_finalize_confirm', { number }), label: t('finalize'), variant: 'default' },
    revert: { title: t('revert_to_draft'), message: t('revert_to_draft_confirm', { number }), label: t('revert_to_draft'), variant: 'default' },
    cancel: { title: t('cancel_invoice'), message: t('cancel_invoice_confirm', { number }), label: t('cancel_invoice'), variant: 'destructive' },
  }[step.key] ?? {}
})

function chooseStep(invoice, option) {
  if (option.key === 'payment') {
    router.visit(`/invoices/${invoice.id}?payment=1`)
    return
  }
  pendingStep.value = { invoice, key: option.key }
}

function runStep() {
  const step = pendingStep.value
  if (!step) return
  const path = { finalize: 'finalize', revert: 'revert-to-draft', cancel: 'cancel' }[step.key]
  stepping.value = true
  router.post(`/invoices/${step.invoice.id}/${path}`, { stay: true }, {
    preserveScroll: true,
    onFinish: () => {
      stepping.value = false
      pendingStep.value = null
    },
  })
}

const columns = computed(() => [
  { key: 'number', label: t('number'), class: 'whitespace-nowrap', sortable: true },
  { key: 'customer', label: t('client'), format: (v) => v?.name ?? '—' },
  { key: 'issue_date', label: t('date'), format: (v) => formatDate(v), sortable: true },
  { key: 'due_date', label: t('due'), format: (v) => formatDate(v), sortable: true },
  { key: 'total', label: t('total'), class: 'text-right', format: (v, row) => formatCurrency(v, row.currency || 'CHF'), sortable: true },
  { key: 'status', label: t('status'), sortable: true },
  { key: 'actions', label: '', class: 'text-right w-auto' },
])

const statusVariant = {
  draft: 'secondary',
  sent: 'default',
  paid: 'success',
  overdue: 'destructive',
  cancelled: 'outline',
}

const statusFilters = computed(() => [
  {
    key: 'type',
    label: t('all_types'),
    value: props.query.filter?.type ?? '',
    options: [
      { value: 'invoice', label: t('invoice') },
      { value: 'credit_note', label: t('credit_note') },
    ],
  },
])

// Documents exist, only the chosen statuses or the search hide them.
const hiddenByStatus = computed(() => props.states.some(s => s.count > 0))
</script>

<template>
  <AppLayout :title="t('invoices')" help-page="invoices">
    <HelpText :title="t('help_invoices_title')" class="mb-6">
      <p>{{ t('help_invoices_text') }}</p>
    </HelpText>

    <InvoiceTabs current="invoices" />

    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <p class="text-sm text-[hsl(var(--muted-foreground))]">
        {{ t('manage_invoices') }}
      </p>
      <Button as="a" href="/invoices/create">
        <Plus class="mr-2 h-4 w-4" />
        {{ t('new_invoice') }}
      </Button>
    </div>

    <div class="flex flex-col gap-4 2xl:flex-row">
      <StatusColumn
        :states="states"
        :selected="query.filter?.state ?? ''"
        @change="state => handleFilter({ key: 'state', value: state })"
      />
      <DataTable
        class="min-w-0 flex-1"
        :columns="columns"
        :rows="invoices?.data ?? []"
        :pagination="invoices"
        :row-link="(row) => `/invoices/${row.id}`"
        :sort="query.sort"
        :direction="query.direction"
        searchable
        :search-value="query.search"
        :filters="statusFilters"
        @sort="handleSort"
        @search="handleSearch"
        @filter="handleFilter"
      >
        <template #cell-number="{ value, row, mobile }">
          <span class="flex items-center gap-1.5">
            <span v-if="mobile">{{ value }}</span>
            <Link v-else :href="`/invoices/${row.id}`" class="font-medium hover:underline">{{ value }}</Link>
            <Badge v-if="row.type === 'credit_note'" variant="destructive" class="text-xs">
              {{ t('credit_note') }}
            </Badge>
          </span>
        </template>
        <template #cell-customer="{ value, mobile }">
          <Link v-if="value?.uuid && !mobile" :href="`/contacts/${value.uuid}`" class="hover:underline" :title="t('open_contact')">{{ value.name }}</Link>
          <span v-else>{{ value?.name ?? '—' }}</span>
        </template>
        <template #cell-issue_date="{ value, row, mobile }">
          <InlineDate :model-value="value" :editable="!mobile && isDraftEditable(row)" :label="t('issue_date')" @change="date => setDate(row, 'issue_date', date)" />
        </template>
        <template #cell-due_date="{ value, row, mobile }">
          <span class="flex flex-wrap items-center gap-1.5">
            <InlineDate :model-value="value" :editable="!mobile && isDraftEditable(row)" :label="t('due_date')" @change="date => setDate(row, 'due_date', date)" />
            <Badge v-if="isInvoiceOverdue(row)" variant="destructive" class="text-xs">
              {{ t('overdue_days', { days: daysOverdue(value) }) }}
            </Badge>
          </span>
        </template>
        <template #cell-total="{ value, row, mobile }">
          <span v-if="mobile">{{ formatCurrency(value) }}</span>
          <Link v-else :href="totalLink(row)" class="tabular-nums hover:underline" :title="isDraftEditable(row) ? t('edit_lines') : t('view')">{{ formatCurrency(value) }}</Link>
        </template>
        <template #cell-status="{ value, row, mobile }">
          <Badge v-if="mobile" :variant="statusVariant[value] ?? 'secondary'">{{ t(`invoice_status_${value}`) }}</Badge>
          <StatusMenu
            v-else
            :label="t(`invoice_status_${value}`)"
            :variant="statusVariant[value] ?? 'secondary'"
            :options="statusOptions(row)"
            :aria-label="t('change_status')"
            @select="option => chooseStep(row, option)"
          />
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1">
            <Button
              as="a"
              :href="`/invoices/${row.id}`"
              variant="ghost"
              size="icon"
              :aria-label="t('view') + ' ' + row.number"
              :title="t('view')"
              @click.stop
            >
              <Eye class="h-4 w-4" />
            </Button>
            <Button
              v-if="row.status === 'draft'"
              as="a"
              :href="`/invoices/${row.id}/pdf-preview`"
              target="_blank"
              variant="ghost"
              size="icon"
              :aria-label="t('preview_draft')"
              :title="t('preview_draft')"
              @click.stop
            >
              <FileText class="h-4 w-4" />
            </Button>
            <Button
              v-if="row.status !== 'draft' && row.status !== 'cancelled'"
              as="a"
              :href="`/invoices/${row.id}/qr-pdf`"
              variant="ghost"
              size="icon"
              :aria-label="t('download_qr_invoice') + ' ' + row.number"
              :title="t('download_qr_invoice')"
              @click.stop
            >
              <Download class="h-4 w-4" />
            </Button>
            <Button
              v-if="row.status === 'draft'"
              as="a"
              :href="`/invoices/${row.id}/edit`"
              variant="ghost"
              size="icon"
              :aria-label="t('edit') + ' ' + row.number"
              :title="t('edit')"
              @click.stop
            >
              <Pencil class="h-4 w-4" />
            </Button>
            <Button
              variant="ghost"
              size="icon"
              :aria-label="t('duplicate') + ' ' + row.number"
              :title="t('duplicate')"
              @click.stop="duplicate(row)"
            >
              <Copy class="h-4 w-4" />
            </Button>
            <Button
              v-if="row.status === 'draft'"
              variant="ghost"
              size="icon"
              :aria-label="t('delete') + ' ' + row.number"
              :title="t('delete')"
              @click.stop="confirmDelete(row)"
            >
              <Trash2 class="h-4 w-4 text-[hsl(var(--destructive))]" />
            </Button>
          </div>
        </template>
        <template #empty>
          <EmptyState v-if="hiddenByStatus" :icon="FileText" :title="t('list_state_empty')" :description="t('list_state_empty_desc')" />
          <EmptyState v-else :icon="FileText" :title="t('no_invoices_yet')" :description="t('no_invoices_yet_desc')" :action-label="t('new_invoice')" action-href="/invoices/create" />
        </template>
      </DataTable>
    </div>

    <ConfirmDialog
      :open="!!deleteTarget"
      :title="t('delete_invoice')"
      :message="t('delete_invoice_confirm', { number: deleteTarget?.number })"
      :confirm-label="t('delete')"
      :processing="deleting"
      @confirm="executeDelete"
      @cancel="deleteTarget = null"
    >
      <label v-if="targetJob" class="mb-6 -mt-3 flex items-start gap-2 text-sm">
        <input v-model="deleteWithJob" type="checkbox" class="mt-0.5 h-4 w-4" />
        <span>{{ t('invoice_delete_with_job', { code: targetJob }) }}</span>
      </label>
    </ConfirmDialog>

    <ConfirmDialog
      :open="!!pendingStep"
      :title="stepConfirm.title"
      :message="stepConfirm.message"
      :confirm-label="stepConfirm.label"
      :confirm-variant="stepConfirm.variant"
      :processing="stepping"
      @confirm="runStep"
      @cancel="pendingStep = null"
    />
  </AppLayout>
</template>
