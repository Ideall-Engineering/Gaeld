<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Check, ChevronDown } from 'lucide-vue-next'
import { useTranslations } from '@/lib/useTranslations'

/**
 * A small menu to pick several values of one filter, e.g. "Stand: alle".
 * The model is an array of the chosen values; empty means all.
 */
const props = defineProps({
  label: { type: String, required: true },
  options: { type: Array, required: true },
  modelValue: { type: Array, required: true },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useTranslations()

const open = ref(false)
const root = ref(null)

const summary = computed(() => {
  if (!props.modelValue.length) return t('dash_pp_filter_all')
  if (props.modelValue.length === 1) return props.options.find((o) => o.value === props.modelValue[0])?.label ?? ''
  return t('dash_pp_filter_n', { count: props.modelValue.length })
})

function toggle(value) {
  const next = props.modelValue.includes(value)
    ? props.modelValue.filter((v) => v !== value)
    : [...props.modelValue, value]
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
    <button
      type="button"
      :aria-expanded="open"
      class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] px-2.5 py-1 text-xs"
      @click="open = !open"
      @keydown.esc="open = false"
    >
      {{ label }}: {{ summary }}
      <ChevronDown class="h-3.5 w-3.5 text-[hsl(var(--muted-foreground))]" />
    </button>
    <div
      v-if="open"
      class="absolute left-0 z-20 mt-1 min-w-44 rounded-md border border-[hsl(var(--border))] bg-[hsl(var(--background))] p-1 text-xs shadow-lg"
    >
      <button
        v-for="o in options"
        :key="o.value"
        type="button"
        class="flex w-full items-center justify-between gap-3 rounded px-2 py-1 text-left hover:bg-[hsl(var(--muted))]"
        :aria-pressed="modelValue.includes(o.value)"
        @click="toggle(o.value)"
      >
        <span>{{ o.label }}</span>
        <Check v-if="modelValue.includes(o.value)" class="h-3.5 w-3.5" />
      </button>
    </div>
  </div>
</template>
