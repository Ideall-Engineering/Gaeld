<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Check, ChevronDown, X } from 'lucide-vue-next'
import { useTranslations } from '@/lib/useTranslations'
import { categoryColor, textOn } from '@/Components/Dashboard/chartCategories'

/**
 * A multi-select of chart categories, shown as tags in the colours of the
 * chart's bars: the chosen ones sit in the field, the list opens below it.
 * The model is a Set of "side:key" ids; an empty Set means all categories.
 */
const props = defineProps({
  categories: { type: Array, required: true },
  modelValue: { type: Set, required: true },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useTranslations()

const open = ref(false)
const root = ref(null)

const id = (c) => `${c.side}:${c.key}`
const label = (c) => t(`dash_cat_${c.side}_${c.key}`)
function tagStyle(c) {
  const bg = categoryColor(c.side, c.key)
  return { background: bg, color: textOn(bg) }
}

const chosen = computed(() => props.categories.filter((c) => props.modelValue.has(id(c))))
const sides = computed(() => ['revenue', 'expenses']
  .map((side) => ({ side, items: props.categories.filter((c) => c.side === side) }))
  .filter((group) => group.items.length))

function toggle(c) {
  const next = new Set(props.modelValue)
  next.has(id(c)) ? next.delete(id(c)) : next.add(id(c))
  emit('update:modelValue', next)
}

function onClickOutside(e) {
  if (root.value && !root.value.contains(e.target)) open.value = false
}
onMounted(() => document.addEventListener('mousedown', onClickOutside))
onUnmounted(() => document.removeEventListener('mousedown', onClickOutside))
</script>

<template>
  <div ref="root" class="relative">
    <div
      role="button"
      tabindex="0"
      :aria-expanded="open"
      :aria-label="t('dash_month_categories')"
      class="flex min-h-[30px] w-72 cursor-pointer flex-wrap items-center gap-1 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2 py-1 text-xs"
      @click="open = !open"
      @keydown.enter.prevent="open = !open"
      @keydown.space.prevent="open = !open"
      @keydown.esc="open = false"
    >
      <span v-if="!chosen.length" class="text-[hsl(var(--muted-foreground))]">{{ t('dash_month_categories') }}</span>
      <span v-for="c in chosen" :key="id(c)" class="inline-flex items-center gap-0.5 rounded px-1.5 py-0.5" :style="tagStyle(c)">
        {{ label(c) }}
        <button type="button" class="opacity-70 hover:opacity-100" :aria-label="t('remove')" @click.stop="toggle(c)"><X class="h-3 w-3" /></button>
      </span>
      <ChevronDown class="ml-auto h-3.5 w-3.5 shrink-0 text-[hsl(var(--muted-foreground))]" />
    </div>
    <div
      v-if="open"
      class="absolute left-0 z-20 mt-1 w-72 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] p-1 text-xs shadow-lg"
    >
      <template v-for="group in sides" :key="group.side">
        <p class="px-2 pb-0.5 pt-1.5 text-[hsl(var(--muted-foreground))]">{{ t(group.side === 'revenue' ? 'dash_month_income' : 'dash_month_expenses') }}</p>
        <button
          v-for="c in group.items"
          :key="id(c)"
          type="button"
          class="flex w-full items-center justify-between rounded px-2 py-1 text-left hover:bg-[hsl(var(--muted))]"
          :aria-pressed="modelValue.has(id(c))"
          @click="toggle(c)"
        >
          <span class="rounded px-1.5 py-0.5" :style="tagStyle(c)">{{ label(c) }}</span>
          <Check v-if="modelValue.has(id(c))" class="h-3.5 w-3.5" />
        </button>
      </template>
    </div>
  </div>
</template>
