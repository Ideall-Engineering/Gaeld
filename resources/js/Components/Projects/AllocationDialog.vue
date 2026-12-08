<script setup>
import { ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import Modal from '@/Components/UI/Modal.vue'
import Button from '@/Components/UI/Button.vue'
import LineAllocationEditor, { allocationsFromLine, serializeAllocations } from '@/Components/Projects/LineAllocationEditor.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'
import { FolderKanban, Package } from 'lucide-vue-next'

// Changes only the projects and people of an entry's lines (spec 009). The
// entry itself stays as it is, which is why this works for every entry,
// also in settled, closed or archived periods.
const props = defineProps({
  open: { type: Boolean, default: false },
  entry: { type: Object, default: null },
  options: { type: Object, required: true },
})

const emit = defineEmits(['close'])

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

const form = useForm({ lines: [] })

// Which lines count for jobs and people (revenue and expense, not bank,
// VAT or fixed assets) and which articles decide the receipt. Until the
// answer is there, or if it fails, every line stays editable; the server
// refuses an allocation that would count nowhere.
const context = ref(null)
async function loadContext(id) {
  context.value = null
  try {
    const response = await fetch(`/accounting/journal-entries/${id}/allocations`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    if (!response.ok) return
    const data = (await response.json()).data
    if (props.entry?.id === id) context.value = data
  } catch {
    // Without it the dialog works as before.
  }
}
const counts = line => !context.value || context.value.counted.includes(line.id)

watch(() => [props.open, props.entry?.id], ([open]) => {
  if (!open || !props.entry) return
  form.clearErrors()
  loadContext(props.entry.id)
  form.lines = (props.entry.lines || []).map(line => ({
    id: line.id,
    label: `${line.account?.code ?? ''} ${line.account?.name ?? ''}`.trim(),
    debit: line.debit,
    credit: line.credit,
    description: line.description,
    allocations: allocationsFromLine(line) ?? [],
  }))
}, { immediate: true })

function submit() {
  form.transform(data => ({
    // A line that counts nowhere loses what it carried.
    lines: data.lines.map(line => ({ id: line.id, allocations: counts(line) ? serializeAllocations(line.allocations) : [] })),
  })).put(`/accounting/journal-entries/${props.entry.id}/allocations`, {
    preserveScroll: true,
    onSuccess: () => emit('close'),
  })
}
</script>

<template>
  <Modal :open="open" :title="t('allocation_dialog_title')" size="xl" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <p class="flex items-start gap-2 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--muted)/0.4)] p-3 text-sm text-[hsl(var(--muted-foreground))]">
        <FolderKanban class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ t('allocation_dialog_hint') }}</span>
      </p>
      <div v-if="entry" class="text-sm font-medium">
        {{ entry.reference || t('journal_entry') }} · {{ entry.description }}
      </div>
      <div v-if="context?.articles.length" class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
        <Package class="mt-0.5 h-4 w-4 shrink-0" />
        <span>
          {{ t('allocation_articles_hint', { count: context.articles.length, items: context.articles.join(', ') }) }}
          <Link :href="context.acquisitions_url" class="underline hover:no-underline">{{ t('allocation_articles_link') }}</Link>
        </span>
      </div>
      <div v-for="(line, index) in form.lines" :key="line.id" class="rounded-md border border-[hsl(var(--border))] p-2">
        <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2 text-sm">
          <span>{{ line.label }}<span v-if="line.description" class="text-[hsl(var(--muted-foreground))]"> · {{ line.description }}</span></span>
          <span class="tabular-nums">
            <template v-if="Number(line.debit) > 0">{{ t('debit') }} {{ formatCurrency(line.debit) }}</template>
            <template v-else>{{ t('credit') }} {{ formatCurrency(line.credit) }}</template>
          </span>
        </div>
        <p v-if="!counts(line)" class="text-xs text-[hsl(var(--muted-foreground))]">
          {{ t('allocation_line_not_counted_hint') }}
          <span v-if="line.allocations.length" class="block text-amber-700 dark:text-amber-300">{{ t('allocation_line_stray') }}</span>
        </p>
        <LineAllocationEditor
          v-else
          v-model="line.allocations"
          :options="options"
          :errors="form.errors"
          :error-prefix="`lines.${index}.allocations`"
          :id-prefix="`allocation_${index}`"
        />
      </div>
      <div v-if="form.errors.lines" class="text-sm text-[hsl(var(--destructive))]">{{ form.errors.lines }}</div>
      <div class="flex justify-end gap-2">
        <Button type="button" variant="outline" @click="emit('close')">{{ t('cancel') }}</Button>
        <Button type="submit" :disabled="form.processing" :loading="form.processing">{{ t('save') }}</Button>
      </div>
    </form>
  </Modal>
</template>
