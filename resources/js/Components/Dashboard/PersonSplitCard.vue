<script setup>
import { computed, nextTick, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import Card from '@/Components/UI/Card.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'

/**
 * One card of the person page: a total, a bar split into what is shared
 * and what each person has alone, and a table with a column per person.
 * Each row opens to show its items (jobs or receipts).
 *
 * groups: [{ key, label, desc, color, items: [{ key, label, href, badge, badgeClass, note, total, parts }] }]
 */
const props = defineProps({
  title: { type: String, required: true },
  period: { type: String, required: true },
  totalLabel: { type: String, required: true },
  groups: { type: Array, required: true },
  people: { type: Array, required: true },
  current: { type: String, required: true },
  hint: { type: String, default: '' },
})

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

function num(value) {
  const n = Number(value)
  return Number.isFinite(n) ? n : 0
}

const open = ref(new Set([props.current]))
function toggle(key) {
  const next = new Set(open.value)
  next.has(key) ? next.delete(key) : next.add(key)
  open.value = next
}

/** Opens a row and scrolls to it: the firm card on top jumps here. */
const rowEls = new Map()
async function reveal(key) {
  open.value = new Set([...open.value, key])
  await nextTick()
  rowEls.get(key)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}
defineExpose({ reveal })

const rows = computed(() => props.groups.map((g) => {
  const parts = {}
  for (const p of props.people) parts[p.employee_id] = g.items.reduce((s, i) => s + num(i.parts[p.employee_id]), 0)
  return { ...g, parts, total: g.items.reduce((s, i) => s + num(i.total), 0) }
}))

const total = computed(() => rows.value.reduce((s, r) => s + r.total, 0))
const totalParts = computed(() => Object.fromEntries(props.people.map((p) => [p.employee_id, rows.value.reduce((s, r) => s + r.parts[p.employee_id], 0)])))

const bar = computed(() => rows.value
  .filter((r) => r.total > 0)
  .map((r) => ({ key: r.key, color: r.color, short: r.short, pct: total.value > 0 ? (r.total / total.value) * 100 : 0 })))

const columns = computed(() => `minmax(0,1fr) repeat(${props.people.length + 1}, 110px)`)
const minWidth = computed(() => `${280 + (props.people.length + 1) * 110}px`)

function amount(value) {
  return num(value) === 0 ? '–' : formatCurrency(value)
}
function colClass(id) {
  return id === props.current ? 'bg-blue-50 dark:bg-blue-950/40' : ''
}
</script>

<template>
  <Card>
    <CardContent class="pt-6">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="text-[17px] font-semibold">{{ title }}</h2>
        <span class="text-xs text-[hsl(var(--muted-foreground))]">{{ period }}</span>
      </div>

      <div class="mt-3">
        <slot name="filters" />
      </div>

      <div class="mt-3 flex items-baseline justify-between">
        <span>{{ totalLabel }}</span>
        <strong class="text-xl tabular-nums">{{ formatCurrency(total) }}</strong>
      </div>
      <div role="img" :aria-label="title" class="mb-1 mt-2 flex h-3.5 overflow-hidden rounded-full bg-[hsl(var(--muted))]">
        <div v-for="b in bar" :key="b.key" :style="{ width: `${b.pct}%`, background: b.color }" />
      </div>
      <div class="mb-2.5 flex flex-wrap justify-between gap-x-3 text-[11px] text-[hsl(var(--muted-foreground))]">
        <span v-for="b in bar" :key="b.key">{{ Math.round(b.pct) }} % {{ b.short }}</span>
      </div>

      <div class="overflow-x-auto">
        <div class="text-[13px]" :style="{ minWidth }">
          <div class="grid items-stretch font-semibold text-[hsl(var(--muted-foreground))]" :style="{ gridTemplateColumns: columns }">
            <div class="border-b border-[hsl(var(--border))] px-2 py-1.5" />
            <div class="flex items-end justify-end whitespace-nowrap border-b border-[hsl(var(--border))] px-2 py-1.5 text-right">{{ t('total') }}</div>
            <div
              v-for="p in people"
              :key="p.employee_id"
              :class="['flex items-end justify-end whitespace-nowrap border-b border-[hsl(var(--border))] px-2 py-1.5 text-right', colClass(p.employee_id), p.employee_id === current ? 'text-blue-700 dark:text-blue-300' : '']"
            >{{ p.name }}</div>
          </div>

          <template v-for="r in rows" :key="r.key">
            <button
              :ref="(el) => (el ? rowEls.set(r.key, el) : rowEls.delete(r.key))"
              type="button"
              class="grid w-full items-stretch border-b border-[hsl(var(--muted))] text-left"
              :style="{ gridTemplateColumns: columns }"
              :aria-expanded="open.has(r.key)"
              @click="toggle(r.key)"
            >
              <div class="flex gap-1.5 px-2 py-1.5">
                <span aria-hidden="true" class="w-3 text-[hsl(var(--muted-foreground))]">{{ open.has(r.key) ? '▾' : '▸' }}</span>
                <div>
                  <span aria-hidden="true" class="mr-2 inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: r.color }" />
                  <strong class="font-semibold">{{ r.label }}</strong>
                  <div class="ml-[18px] text-[11px] text-[hsl(var(--muted-foreground))]">{{ r.desc }}</div>
                </div>
              </div>
              <div class="flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums">{{ amount(r.total) }}</div>
              <div v-for="p in people" :key="p.employee_id" :class="['flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums', colClass(p.employee_id)]">{{ amount(r.parts[p.employee_id]) }}</div>
            </button>
            <div v-if="open.has(r.key)" class="border-b border-[hsl(var(--muted))] bg-[hsl(var(--muted)/0.4)]">
              <div
                v-for="item in r.items"
                :key="item.key"
                class="grid items-stretch text-xs"
                :style="{ gridTemplateColumns: columns }"
              >
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 py-1.5 pl-11 pr-2">
                  <Link v-if="item.href" :href="item.href" class="hover:underline">{{ item.label }}</Link>
                  <span v-else>{{ item.label }}</span>
                  <span v-if="item.badge" :class="['whitespace-nowrap rounded-full px-2 py-px text-[10px] font-semibold', item.badgeClass]">{{ item.badge }}</span>
                  <span v-if="item.note" class="text-[11px] text-[hsl(var(--muted-foreground))]">{{ item.note }}</span>
                </div>
                <div class="flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums">{{ amount(item.total) }}</div>
                <div v-for="p in people" :key="p.employee_id" :class="['flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums', colClass(p.employee_id)]">{{ amount(item.parts[p.employee_id]) }}</div>
              </div>
              <div v-if="!r.items.length" class="py-1.5 pl-11 text-xs text-[hsl(var(--muted-foreground))]">{{ t('dash_none') }}</div>
            </div>
          </template>

          <div class="grid items-stretch border-t border-[hsl(var(--border))] font-bold" :style="{ gridTemplateColumns: columns }">
            <div class="flex items-center px-2 py-1.5">{{ totalLabel }}</div>
            <div class="flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums">{{ formatCurrency(total) }}</div>
            <div v-for="p in people" :key="p.employee_id" :class="['flex items-center justify-end whitespace-nowrap px-2 py-1.5 text-right tabular-nums', colClass(p.employee_id)]">{{ formatCurrency(totalParts[p.employee_id]) }}</div>
          </div>
        </div>
      </div>
      <p v-if="hint" class="mt-2 text-xs text-[hsl(var(--muted-foreground))]">{{ hint }}</p>
    </CardContent>
  </Card>
</template>
