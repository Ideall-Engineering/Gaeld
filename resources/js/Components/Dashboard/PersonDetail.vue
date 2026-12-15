<script setup>
import { computed, ref } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { Link } from '@inertiajs/vue3'
import { X } from 'lucide-vue-next'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'

/**
 * One person's year: the jobs that make up what they earn, and how the net
 * comes down to what is left to pay out.
 */
const props = defineProps({
  people: { type: Array, default: () => [] },
  employeeId: { type: String, required: true },
})

const emit = defineEmits(['select', 'close'])
const { t } = useTranslations()
const { formatCurrency } = useFormatters()

const person = computed(() => props.people.find((p) => p.employee_id === props.employeeId) ?? props.people[0] ?? null)

const status = ref('')
const month = ref('')

const statuses = computed(() => [...new Set((person.value?.jobs ?? []).map((j) => j.status))])
const months = computed(() => [...new Set((person.value?.jobs ?? []).map((j) => j.billing).filter(Boolean))].sort())

const jobs = computed(() => (person.value?.jobs ?? []).filter((j) =>
  (!status.value || j.status === status.value) && (!month.value || j.billing === month.value)
))
const jobsTotal = computed(() => jobs.value.reduce((sum, j) => sum + Number(j.part), 0))

function num(value) {
  const n = Number(value)
  return Number.isFinite(n) ? n : 0
}

const lines = computed(() => {
  const p = person.value
  if (!p) return []
  return [
    { key: 'contribution', label: t('dash_person_contribution'), amount: p.contribution },
    { key: 'general', label: t('dash_person_general'), amount: p.general },
    { key: 'value', label: t('dash_person_value'), amount: p.value, strong: true },
    { key: 'planned', label: t('dash_person_planned'), amount: -num(p.planned_items) },
    { key: 'acquisitions', label: t('dash_person_acquisitions'), amount: -num(p.acquisitions) },
    { key: 'assigned', label: t('dash_person_assigned'), amount: -num(p.assigned_costs) },
    { key: 'play', label: t('dash_people_play'), amount: p.play, strong: true },
  ]
})
</script>

<template>
  <Card v-if="person">
    <CardHeader>
      <div class="flex flex-wrap items-center gap-2">
        <CardTitle>{{ t('dash_person_title', { name: person.name }) }}</CardTitle>
        <div class="flex gap-1">
          <button
            v-for="p in people"
            :key="p.employee_id"
            type="button"
            :class="['rounded-md px-2 py-0.5 text-xs', p.employee_id === person.employee_id ? 'bg-[hsl(var(--primary))] text-[hsl(var(--primary-foreground))]' : 'bg-[hsl(var(--muted))]']"
            @click="emit('select', p.employee_id)"
          >{{ p.name }}</button>
        </div>
        <button type="button" class="ml-auto rounded p-1 hover:bg-[hsl(var(--muted))]" :aria-label="t('close')" @click="emit('close')"><X class="h-4 w-4" /></button>
      </div>
    </CardHeader>
    <CardContent>
      <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
          <div class="mb-2 flex flex-wrap gap-2 text-xs">
            <select v-model="status" class="rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1">
              <option value="">{{ t('dash_filter_all_status') }}</option>
              <option v-for="s in statuses" :key="s" :value="s">{{ t('project_status_' + s) }}</option>
            </select>
            <select v-model="month" class="rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1">
              <option value="">{{ t('dash_filter_all_months') }}</option>
              <option v-for="m in months" :key="m" :value="m">{{ m }}</option>
            </select>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="text-left text-xs text-[hsl(var(--muted-foreground))]">
                <tr>
                  <th class="py-1 pr-2">{{ t('dash_col_job') }}</th>
                  <th class="py-1 pr-2">{{ t('status') }}</th>
                  <th class="py-1 pr-2">{{ t('dash_col_month') }}</th>
                  <th class="py-1 pr-2 text-right">{{ t('dash_col_share') }}</th>
                  <th class="py-1 text-right">{{ t('dash_col_part') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="job in jobs" :key="job.id" class="border-t border-[hsl(var(--border))]">
                  <td class="py-1 pr-2">
                    <Link :href="`/projects/${job.id}/report`" class="hover:underline">{{ job.code }} {{ job.name }}</Link>
                    <span v-if="job.group" class="ml-1 text-xs text-[hsl(var(--muted-foreground))]">{{ job.group }}</span>
                  </td>
                  <td class="py-1 pr-2 text-xs">{{ t('project_status_' + job.status) }}<span v-if="job.booked" class="ml-1 text-green-700 dark:text-green-400">✓</span></td>
                  <td class="py-1 pr-2 text-xs">{{ job.billing ?? '' }}</td>
                  <td class="py-1 pr-2 text-right text-xs tabular-nums">{{ Number(job.share) }} %</td>
                  <td :class="['py-1 text-right tabular-nums', num(job.part) < 0 ? 'text-red-600 dark:text-red-400' : '']">{{ formatCurrency(job.part) }}</td>
                </tr>
                <tr v-if="!jobs.length"><td colspan="5" class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</td></tr>
              </tbody>
              <tfoot>
                <tr class="border-t border-[hsl(var(--border))] font-semibold">
                  <td colspan="4" class="py-1">{{ t('total') }}</td>
                  <td class="py-1 text-right tabular-nums">{{ formatCurrency(jobsTotal) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
        <div>
          <dl class="space-y-1 text-sm">
            <div
              v-for="line in lines"
              :key="line.key"
              :class="['flex justify-between gap-2', line.strong ? 'border-t border-[hsl(var(--border))] pt-1 font-semibold' : '']"
            >
              <dt>{{ line.label }}</dt>
              <dd :class="['tabular-nums', num(line.amount) < 0 ? 'text-red-600 dark:text-red-400' : '']">{{ formatCurrency(line.amount) }}</dd>
            </div>
          </dl>
          <p class="mt-2 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_person_salary', { amount: formatCurrency(person.booked_salary) }) }}</p>
          <p v-if="person.payout" class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_person_payout', { amount: formatCurrency(person.payout.net ?? person.payout.gross ?? 0) }) }}</p>
        </div>
      </div>
    </CardContent>
  </Card>
</template>
