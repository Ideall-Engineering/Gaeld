<script setup>
// Spec 014: who bears each purchase. Open purchases with a suggestion to
// take over or a carrier to choose; below, every decided purchase by its
// carrier, to move with the same choice, and a control that it adds up.
// Spec 015: every row is one purchase line; the lines of a receipt with
// several of them sit under a header that assigns them all at once.
import Button from '@/Components/UI/Button.vue'
import ConfirmDialog from '@/Components/UI/ConfirmDialog.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Check, ChevronDown, ChevronRight, ExternalLink, Inbox, Undo2 } from 'lucide-vue-next'

const props = defineProps({
  purchases: { type: Object, required: true },
  projects: { type: Array, default: () => [] },
  employees: { type: Array, default: () => [] },
  can: { type: Object, default: () => ({}) },
  year: { type: Number, required: true },
})

const { t } = useTranslations()
const { formatCurrency, formatDate } = useFormatters()
const page = usePage()
const num = v => Number(v ?? 0)

// The choice: everyone, a person, a job (not for equipment), or open again.
const generalOption = computed(() => ({ value: 'general', label: t('purchase_carrier_general'), group: t('purchase_carrier_everyone') }))
const personOptions = computed(() => props.employees.map(e => ({ value: `person:${e.id}`, label: e.name, group: t('purchase_carrier_people') })))
const jobOptions = computed(() => [
  ...props.projects.filter(p => p.kind !== 'area').map(p => ({ value: `job:${p.id}`, label: `${p.name} (${p.code})`, group: p.group ?? t('project_no_area') })),
  ...props.projects.filter(p => p.kind === 'area').map(p => ({ value: `job:${p.id}`, label: `${p.name} (${p.code})`, group: t('project_kind_area') })),
])
function optionsFor(row, withOpen = false) {
  const reopen = { value: 'open', label: t('purchase_reopen'), group: t('purchase_carrier_everyone') }
  // A reversed receipt still charging someone can only be released.
  if (row?.reversed) return [reopen]
  return [
    generalOption.value,
    ...(props.can.manage ? personOptions.value : []),
    ...(row?.has_assets ? [] : jobOptions.value),
    ...(withOpen ? [reopen] : []),
  ]
}

const open = computed(() => props.purchases.open ?? [])
const toClarify = computed(() => open.value.filter(r => !r.suggestion || r.suggestion.carrier !== 'general'))
const generalSuggested = computed(() => open.value.filter(r => r.suggestion?.carrier === 'general'))
const generalSum = computed(() => generalSuggested.value.reduce((s, r) => s + num(r.net), 0))
const showGeneral = ref(false)

const sending = ref(false)
const chosen = ref({})
// One purchase line: its receipt and its line.
const keyOf = row => `${row.journal_entry_id}#${row.transaction_line_id}`
const item = (row, carrier) => ({ journal_entry_id: row.journal_entry_id, line_id: row.transaction_line_id, carrier })
function send(items, after = () => {}) {
  if (!items.length) return
  sending.value = true
  const keys = items.map(i => `${i.journal_entry_id}#${i.line_id ?? ''}`)
  router.post('/projects/purchases/carriers', { items }, {
    preserveScroll: true,
    onSuccess: () => { after(); picked.value = picked.value.filter(k => !keys.includes(k) && !items.some(i => i.line_id === null && k.startsWith(`${i.journal_entry_id}#`))) },
    onFinish: () => { sending.value = false; keys.forEach(k => { delete chosen.value[k] }) },
  })
}
const accept = row => send([item(row, row.suggestion.carrier)])
// Each line of a receipt takes its own suggestion.
const acceptReceipt = receipt => send(receipt.suggested.map(r => item(r, r.suggestion.carrier)))
const choose = (row, value) => value && send([item(row, value)])
// A whole receipt: the lines its header shows, each by its line (a line
// suggested as general sits in the section below and stays there).
const chooseReceipt = (receipt, value) => value && send(
  receipt.rows.filter(r => !(value.startsWith('job:') && r.has_assets)).map(r => item(r, value)),
  () => { delete chosen.value[`${receipt.journal_entry_id}#`] },
)

// Several at once.
const picked = ref([])
const pickedRows = computed(() => open.value.filter(r => picked.value.includes(keyOf(r))))
const pickedWithSuggestion = computed(() => pickedRows.value.filter(r => r.suggestion))
const bulkChoice = ref(null)
function assignPicked(value) {
  if (!value) return
  // A job takes no equipment: those stay picked.
  const rows = pickedRows.value.filter(r => !(value.startsWith('job:') && r.has_assets))
  send(rows.map(r => item(r, value)), () => { bulkChoice.value = null })
}
const bulkOptions = computed(() => optionsFor(null))
function togglePicked(rows, on) {
  const keys = rows.map(keyOf)
  picked.value = on ? [...new Set([...picked.value, ...keys])] : picked.value.filter(k => !keys.includes(k))
}

// Everyone for all the general suggestions, after a question.
const confirmingAll = ref(false)
function confirmAll() {
  send(generalSuggested.value.map(r => item(r, 'general')), () => { confirmingAll.value = false })
}

// Undo the last change: the carriers it replaced, line by line.
const undo = computed(() => page.props.flash?.purchase_undo ?? null)
const undoCount = computed(() => (Array.isArray(undo.value) ? undo.value.length : 0))
function undoLast() {
  send(Array.isArray(undo.value) ? undo.value : [])
}

// The lines to clarify by receipt: a receipt with several open lines shows a
// header with all of them, collapsed until opened.
const receipts = computed(() => {
  const byEntry = new Map()
  toClarify.value.forEach(row => {
    if (!byEntry.has(row.journal_entry_id)) byEntry.set(row.journal_entry_id, { ...row, rows: [] })
    byEntry.get(row.journal_entry_id).rows.push(row)
  })
  return [...byEntry.values()].map(r => {
    const suggested = r.rows.filter(x => x.suggestion)
    // One suggestion for every line: the header shows it.
    const common = suggested.length === r.rows.length && new Set(suggested.map(x => x.suggestion.carrier)).size === 1 ? suggested[0].suggestion : null
    return { ...r, hasAssets: r.rows.some(x => x.has_assets), openNet: r.rows.reduce((s, x) => s + num(x.net), 0), suggested, common }
  })
})
const openReceipts = ref({})
// A line is known by its own text, else its receipt's.
const textOf = row => row.line_text || row.description || row.reference
const errors = computed(() => {
  const e = page.props.errors ?? {}
  return Object.entries(e).filter(([k]) => k === 'carriers' || k.startsWith('items')).map(([, v]) => v)
})

// What a suggestion is based on.
function sourceText(suggestion) {
  if (suggestion.source === 'stored') return [suggestion.author, suggestion.reason].filter(Boolean).join(': ')
  return t('purchase_source_' + suggestion.source)
}

// The overview below, grouped by carrier, with a search.
const search = ref('')
const expanded = ref({})
const matches = row => {
  const q = search.value.trim().toLowerCase()
  if (!q) return true
  return [row.line_text, row.description, row.reference, String(row.net), formatCurrency(row.net), row.account, row.account_name].some(v => (v ?? '').toLowerCase().includes(q))
}
const groups = computed(() => (props.purchases.groups ?? [])
  .map(g => ({
    ...g,
    shownAccounts: (g.accounts ?? [])
      .map(a => ({ ...a, shown: a.rows.filter(matches) }))
      .filter(a => a.shown.length),
  }))
  .filter(g => g.shownAccounts.length))
const isOpen = g => !!search.value.trim() || !!expanded.value[g.carrier]
// Each carrier by account; a carrier with only one account shows it open.
const accountKey = (g, a) => `${g.carrier}|${a.code}`
const isAccountOpen = (g, a) => !!search.value.trim() || (g.accounts ?? []).length === 1 || !!expanded.value[accountKey(g, a)]
const control = computed(() => props.purchases.control ?? {})
const balanced = computed(() => num(control.value.difference) === 0)
const lockText = row => t('purchase_locked_' + (row.lock ?? 'split'))
const lockHref = row => (row.lock === 'legacy' || (row.lock && row.acquisition_id === null) ? `/projects/acquisitions?year=${props.year}` : `/accounting/journal-entries/${row.journal_entry_id}`)
</script>

<template>
  <div class="mb-4 rounded-md border border-[hsl(var(--border))] text-sm">
    <div class="flex flex-wrap items-center gap-2 px-4 py-3">
      <Inbox class="h-4 w-4 shrink-0 text-[hsl(var(--muted-foreground))]" />
      <span class="font-medium">{{ t('purchase_carriers_title') }}</span>
      <span class="text-[hsl(var(--muted-foreground))]">· {{ t('purchase_carriers_desc') }}</span>
    </div>

    <div v-if="errors.length" class="mx-4 mb-3 rounded-md border border-[hsl(var(--destructive))] p-2 text-xs text-[hsl(var(--destructive))]">
      <div v-for="(e, i) in errors" :key="i">{{ Array.isArray(e) ? e.join(' ') : e }}</div>
    </div>
    <div v-if="undoCount" class="mx-4 mb-3 flex flex-wrap items-center gap-3 rounded-md bg-[hsl(var(--muted)/0.5)] px-3 py-2 text-xs">
      <span>{{ t('purchase_carriers_done', { count: undoCount }) }}</span>
      <Button size="sm" variant="outline" :disabled="sending" @click="undoLast"><Undo2 class="mr-1 h-3 w-3" /> {{ t('purchase_undo') }}</Button>
    </div>

    <!-- To clarify: no suggestion, or a job or a person -->
    <div class="border-t border-[hsl(var(--border))] px-4 pb-3">
      <div class="flex flex-wrap items-center gap-3 py-2 text-xs">
        <span class="font-medium">{{ t('purchase_to_clarify') }} ({{ toClarify.length }})</span>
        <template v-if="can.allocate && toClarify.length">
          <label class="flex items-center gap-2">
            <input type="checkbox" class="h-4 w-4" :checked="toClarify.every(r => picked.includes(keyOf(r)))" @change="togglePicked(toClarify, $event.target.checked)" />
            {{ t('select_all') }}
          </label>
          <Button size="sm" variant="outline" :disabled="!pickedWithSuggestion.length || sending" @click="send(pickedWithSuggestion.map(r => item(r, r.suggestion.carrier)))">
            {{ t('purchase_accept_picked', { count: pickedWithSuggestion.length }) }}
          </Button>
          <SearchableSelect
            id="purchase_bulk"
            v-model="bulkChoice"
            :options="bulkOptions"
            group-key="group"
            :placeholder="t('purchase_assign_picked', { count: pickedRows.length })"
            :disabled="!pickedRows.length || sending"
            force-searchable
            class="w-full sm:w-72"
            @update:model-value="assignPicked"
          />
        </template>
      </div>
      <p v-if="!open.length" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('purchase_all_done') }}</p>
      <div class="divide-y divide-[hsl(var(--border))]">
        <template v-for="receipt in receipts" :key="receipt.journal_entry_id">
        <!-- A receipt with several open lines: one header for all of them -->
        <div v-if="receipt.rows.length > 1" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-xs">
          <button type="button" class="flex h-4 w-4 items-center justify-center" :aria-expanded="!!openReceipts[receipt.journal_entry_id]" :aria-label="t('purchase_positions', { count: receipt.rows.length })" @click="openReceipts[receipt.journal_entry_id] = !openReceipts[receipt.journal_entry_id]">
            <component :is="openReceipts[receipt.journal_entry_id] ? ChevronDown : ChevronRight" class="h-4 w-4" />
          </button>
          <span class="w-20 shrink-0 tabular-nums text-[hsl(var(--muted-foreground))]">{{ formatDate(receipt.date) }}</span>
          <span class="min-w-0 flex-1 basis-60">
            <Link :href="`/accounting/journal-entries/${receipt.journal_entry_id}`" class="hover:underline">{{ receipt.description || receipt.reference }}</Link>
            <span class="text-[hsl(var(--muted-foreground))]"> · {{ receipt.reference }} · </span>
            <button type="button" class="font-medium hover:underline" @click="openReceipts[receipt.journal_entry_id] = !openReceipts[receipt.journal_entry_id]">{{ t('purchase_positions', { count: receipt.rows.length }) }}</button>
            <a v-if="receipt.document_url" :href="receipt.document_url" target="_blank" rel="noopener" class="ml-1 inline-flex align-middle text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))]" :aria-label="t('acquisition_receipt_link')"><ExternalLink class="h-3 w-3" /></a>
          </span>
          <span class="w-24 text-right tabular-nums">{{ formatCurrency(receipt.openNet) }}</span>
          <span class="w-56 min-w-0">
            <template v-if="receipt.common">
              <span class="font-medium">{{ receipt.common.label }}</span>
              <span class="block truncate text-[hsl(var(--muted-foreground))]">{{ t('purchase_suggestion_all') }}</span>
            </template>
            <span v-else class="text-[hsl(var(--muted-foreground))]">{{ t('purchase_positions_hint') }}</span>
          </span>
          <span v-if="can.allocate" class="flex items-center gap-2">
            <Button size="sm" variant="outline" :disabled="!receipt.suggested.length || sending" :aria-label="t('purchase_accept_receipt')" :title="t('purchase_accept_receipt')" @click="acceptReceipt(receipt)"><Check class="h-4 w-4" /></Button>
            <SearchableSelect
              :id="`carrier_receipt_${receipt.journal_entry_id}`"
              v-model="chosen[`${receipt.journal_entry_id}#`]"
              :options="optionsFor({ has_assets: receipt.hasAssets, reversed: receipt.reversed })"
              group-key="group"
              :placeholder="t('purchase_choose_all')"
              :disabled="sending"
              force-searchable
              class="w-56"
              @update:model-value="chooseReceipt(receipt, $event)"
            />
          </span>
        </div>
        <template v-if="receipt.rows.length === 1 || openReceipts[receipt.journal_entry_id]">
        <div v-for="row in receipt.rows" :key="keyOf(row)" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-xs" :class="receipt.rows.length > 1 ? 'pl-6' : ''">
          <input v-if="can.allocate" v-model="picked" type="checkbox" :value="keyOf(row)" class="h-4 w-4" :aria-label="textOf(row)" />
          <span class="w-20 shrink-0 tabular-nums text-[hsl(var(--muted-foreground))]">{{ formatDate(row.date) }}</span>
          <span class="min-w-0 flex-1 basis-60">
            <Link :href="`/accounting/journal-entries/${row.journal_entry_id}`" class="hover:underline">{{ textOf(row) }}</Link>
            <span class="text-[hsl(var(--muted-foreground))]"> · {{ row.reference }} · {{ row.account }}</span>
            <span v-if="row.has_assets" class="ml-1 rounded bg-[hsl(var(--muted))] px-1">{{ t('purchase_equipment') }}</span>
            <span v-if="row.lines > 1 && receipt.rows.length === 1" class="text-[hsl(var(--muted-foreground))]"> · {{ t('purchase_part_of', { amount: formatCurrency(row.receipt_net) }) }}</span>
            <a v-if="row.document_url && receipt.rows.length === 1" :href="row.document_url" target="_blank" rel="noopener" class="ml-1 inline-flex align-middle text-[hsl(var(--muted-foreground))] hover:text-[hsl(var(--foreground))]" :aria-label="t('acquisition_receipt_link')"><ExternalLink class="h-3 w-3" /></a>
          </span>
          <span class="w-24 text-right tabular-nums">{{ formatCurrency(row.net) }}</span>
          <span class="w-56 min-w-0">
            <template v-if="row.suggestion">
              <span class="font-medium">{{ row.suggestion.label }}</span>
              <span class="block truncate text-[hsl(var(--muted-foreground))]" :title="sourceText(row.suggestion)">{{ sourceText(row.suggestion) }}</span>
            </template>
            <span v-else class="text-[hsl(var(--muted-foreground))]">{{ t('purchase_no_suggestion') }}</span>
          </span>
          <span v-if="can.allocate" class="flex items-center gap-2">
            <Button size="sm" variant="outline" :disabled="!row.suggestion || sending" :aria-label="t('purchase_accept')" :title="t('purchase_accept')" @click="accept(row)"><Check class="h-4 w-4" /></Button>
            <SearchableSelect
              :id="`carrier_${keyOf(row)}`"
              v-model="chosen[keyOf(row)]"
              :options="optionsFor(row)"
              group-key="group"
              :placeholder="t('purchase_choose')"
              :disabled="sending"
              force-searchable
              class="w-56"
              @update:model-value="choose(row, $event)"
            />
          </span>
        </div>
        </template>
        </template>
      </div>
    </div>

    <!-- Probably general: collapsed, confirmed all at once -->
    <div v-if="generalSuggested.length" class="border-t border-[hsl(var(--border))] px-4 py-2">
      <div class="flex flex-wrap items-center gap-3 text-xs">
        <button type="button" class="flex items-center gap-1 font-medium hover:underline" :aria-expanded="showGeneral" @click="showGeneral = !showGeneral">
          <component :is="showGeneral ? ChevronDown : ChevronRight" class="h-4 w-4" />
          {{ t('purchase_general_suggested') }} ({{ generalSuggested.length }} · {{ formatCurrency(generalSum) }})
        </button>
        <Button v-if="can.allocate" size="sm" variant="outline" :disabled="sending" @click="confirmingAll = true">{{ t('purchase_confirm_all') }}</Button>
      </div>
      <div v-if="showGeneral" class="mt-1 divide-y divide-[hsl(var(--border))]">
        <div v-for="row in generalSuggested" :key="keyOf(row)" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-xs">
          <span class="w-20 shrink-0 tabular-nums text-[hsl(var(--muted-foreground))]">{{ formatDate(row.date) }}</span>
          <span class="min-w-0 flex-1 basis-60">
            <Link :href="`/accounting/journal-entries/${row.journal_entry_id}`" class="hover:underline">{{ textOf(row) }}</Link>
            <span class="text-[hsl(var(--muted-foreground))]"> · {{ row.reference }} · {{ row.account }} · {{ sourceText(row.suggestion) }}</span>
          </span>
          <span class="w-24 text-right tabular-nums">{{ formatCurrency(row.net) }}</span>
          <span v-if="can.allocate" class="flex items-center gap-2">
            <Button size="sm" variant="outline" :disabled="sending" :aria-label="t('purchase_accept')" :title="t('purchase_accept')" @click="accept(row)"><Check class="h-4 w-4" /></Button>
            <SearchableSelect
              :id="`carrier_${keyOf(row)}`"
              v-model="chosen[keyOf(row)]"
              :options="optionsFor(row)"
              group-key="group"
              :placeholder="t('purchase_choose')"
              :disabled="sending"
              force-searchable
              class="w-56"
              @update:model-value="choose(row, $event)"
            />
          </span>
        </div>
      </div>
    </div>

    <!-- Everything decided, by carrier, to move when wrong -->
    <div class="border-t border-[hsl(var(--border))] px-4 py-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="font-medium">{{ t('purchase_assigned', { year }) }}</span>
        <input v-model="search" type="search" :placeholder="t('purchase_search')" class="h-8 w-full rounded-md border border-[hsl(var(--border))] bg-transparent px-2 text-xs sm:w-56" />
      </div>
      <p class="mt-2 text-xs" :class="balanced ? 'text-[hsl(var(--muted-foreground))]' : 'font-medium text-[hsl(var(--destructive))]'">
        {{ t('purchase_control_line', {
          total: formatCurrency(control.total), job: formatCurrency(control.job), person: formatCurrency(control.person),
          general: formatCurrency(control.general), open: formatCurrency(control.open), split: formatCurrency(control.split),
        }) }}
        <span v-if="balanced"> ✔</span>
        <span v-else> · {{ t('purchase_control_difference', { amount: formatCurrency(control.difference) }) }}</span>
      </p>
      <div v-for="group in groups" :key="group.carrier" class="mt-2 rounded-md border border-[hsl(var(--border))]">
        <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-left text-xs hover:bg-[hsl(var(--muted)/0.4)]" :aria-expanded="isOpen(group)" @click="expanded[group.carrier] = !expanded[group.carrier]">
          <component :is="isOpen(group) ? ChevronDown : ChevronRight" class="h-4 w-4 shrink-0" />
          <span class="flex-1 font-medium">{{ group.label }}</span>
          <span class="text-[hsl(var(--muted-foreground))]">{{ group.count }}</span>
          <span class="w-24 text-right tabular-nums">{{ formatCurrency(group.total) }}</span>
        </button>
        <div v-if="isOpen(group)" class="space-y-1 border-t border-[hsl(var(--border))] px-3 py-2">
          <div v-for="account in group.shownAccounts" :key="account.code" class="rounded-md border border-[hsl(var(--border))]">
            <button type="button" class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-xs hover:bg-[hsl(var(--muted)/0.4)]" :aria-expanded="isAccountOpen(group, account)" @click="expanded[accountKey(group, account)] = !expanded[accountKey(group, account)]">
              <component :is="isAccountOpen(group, account) ? ChevronDown : ChevronRight" class="h-3.5 w-3.5 shrink-0" />
              <span class="flex-1"><span class="tabular-nums">{{ account.code }}</span> {{ account.name }}</span>
              <span class="text-[hsl(var(--muted-foreground))]">{{ account.count }}</span>
              <span class="w-24 text-right tabular-nums">{{ formatCurrency(account.total) }}</span>
            </button>
            <div v-if="isAccountOpen(group, account)" class="divide-y divide-[hsl(var(--border))] border-t border-[hsl(var(--border))] px-3">
              <div v-for="row in account.shown" :key="keyOf(row)" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-xs">
                <span class="w-20 shrink-0 tabular-nums text-[hsl(var(--muted-foreground))]">{{ formatDate(row.date) }}</span>
                <span class="min-w-0 flex-1 basis-60">
                  <Link :href="`/accounting/journal-entries/${row.journal_entry_id}`" class="hover:underline">{{ textOf(row) }}</Link>
                  <span class="text-[hsl(var(--muted-foreground))]"> · {{ row.reference }}<template v-if="row.line_text && row.description"> · {{ row.description }}</template></span>
                  <span v-if="row.reversed" class="ml-1 rounded bg-[hsl(var(--destructive)/0.15)] px-1 text-[hsl(var(--destructive))]">{{ t('purchase_reversed') }}</span>
                </span>
                <span class="w-24 text-right tabular-nums">
                  {{ formatCurrency(row.part) }}
                  <span v-if="row.partial" class="block text-[hsl(var(--muted-foreground))]">{{ t('purchase_part_of', { amount: formatCurrency(row.receipt_net) }) }}</span>
                </span>
                <span class="w-56">
                  <Link v-if="row.lock || (row.carrier === 'split' && row.acquisition_id === null)" :href="lockHref(row)" class="text-[hsl(var(--muted-foreground))] underline hover:no-underline">{{ lockText(row) }}</Link>
                  <SearchableSelect
                    v-else-if="can.allocate"
                    :id="`move_${keyOf(row)}`"
                    v-model="chosen[keyOf(row)]"
                    :options="optionsFor(row, true).filter(o => o.value !== row.carrier)"
                    group-key="group"
                    :placeholder="t('purchase_move')"
                    :disabled="sending"
                    force-searchable
                    class="w-56"
                    @update:model-value="choose(row, $event)"
                  />
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <ConfirmDialog
      :open="confirmingAll"
      :title="t('purchase_confirm_all_title')"
      :message="t('purchase_confirm_all_message', { count: generalSuggested.length, sum: formatCurrency(generalSum) })"
      :confirm-label="t('purchase_confirm_all')"
      confirm-variant="default"
      :processing="sending"
      @confirm="confirmAll"
      @cancel="confirmingAll = false"
    />
  </div>
</template>
