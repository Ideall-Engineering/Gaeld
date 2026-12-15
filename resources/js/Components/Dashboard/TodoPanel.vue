<script setup>
import { Link } from '@inertiajs/vue3'
import { ChevronRight, HandCoins, ScanLine, Users, CalendarClock } from 'lucide-vue-next'
import { useFormatters } from '@/lib/useFormatters'
import { useTranslations } from '@/lib/useTranslations'

defineProps({
  todos: { type: Array, default: () => [] },
})

const { t } = useTranslations()
const { formatCurrency } = useFormatters()

const icons = { collect: HandCoins, receipts: ScanLine, steering: Users, closing: CalendarClock }
const tones = {
  collect: 'border-red-200 dark:border-red-900',
  receipts: 'border-blue-200 dark:border-blue-900',
  steering: 'border-violet-200 dark:border-violet-900',
  closing: 'border-amber-200 dark:border-amber-900',
}
const iconTones = {
  collect: 'text-red-600 dark:text-red-400',
  receipts: 'text-blue-600 dark:text-blue-400',
  steering: 'text-violet-600 dark:text-violet-400',
  closing: 'text-amber-600 dark:text-amber-400',
}
</script>

<template>
  <section v-if="todos.length" class="mb-6">
    <h2 class="mb-2 text-sm font-semibold text-[hsl(var(--muted-foreground))]">{{ t('dash_todo_title') }}</h2>
    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
      <div
        v-for="group in todos"
        :key="group.key"
        :class="['flex flex-col rounded-lg border bg-[hsl(var(--card))] p-3', tones[group.key]]"
      >
        <div class="mb-2 flex items-center gap-2">
          <component :is="icons[group.key]" :class="['h-4 w-4', iconTones[group.key]]" />
          <span class="text-sm font-semibold">{{ t('dash_todo_group_' + group.key) }}</span>
          <span class="ml-auto rounded-full bg-[hsl(var(--muted))] px-2 text-xs tabular-nums">{{ group.items.length }}</span>
        </div>
        <ul class="flex-1 space-y-1">
          <li v-for="item in group.items" :key="item.key">
            <Link
              :href="item.href"
              class="flex items-center gap-2 rounded px-1 py-0.5 text-sm hover:bg-[hsl(var(--muted))]"
            >
              <span class="flex-1 truncate">{{ t('dash_todo_' + item.key, item.params) }}</span>
              <span v-if="item.amount !== null" class="shrink-0 text-xs tabular-nums text-[hsl(var(--muted-foreground))]">{{ formatCurrency(item.amount) }}</span>
              <ChevronRight class="h-3.5 w-3.5 shrink-0 text-[hsl(var(--muted-foreground))]" />
            </Link>
          </li>
        </ul>
        <p class="mt-2 border-t border-[hsl(var(--border))] pt-1.5 text-xs text-[hsl(var(--muted-foreground))]">
          {{ t('dash_todo_affects') }}: {{ t('dash_todo_affects_' + group.affects) }}
        </p>
      </div>
    </div>
  </section>
</template>
