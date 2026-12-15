<script setup>
import { computed } from 'vue'
import { useTranslations } from '@/lib/useTranslations'

// Projects v2: one step with its state chip, what is missing and the
// steering figures it feeds. The slot holds the step's own content.
const props = defineProps({
  step: { type: Object, required: true },
  // Show the step's description under its title.
  describe: { type: Boolean, default: true },
})

const { t } = useTranslations()

const chip = computed(() => {
  const gaps = props.step.gaps.filter(g => g.severity === 'gap').reduce((sum, g) => sum + g.count, 0)
  if (props.step.state === 'gaps') return { label: t('setup_state_gaps', { count: gaps }), cls: 'bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100' }
  if (props.step.state === 'optional') return { label: t('setup_state_optional'), cls: 'border border-[hsl(var(--border))] text-[hsl(var(--muted-foreground))]' }
  return { label: t('setup_state_done'), cls: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100' }
})
</script>

<template>
  <section class="rounded-lg border bg-[hsl(var(--card))] p-4" :class="step.state === 'gaps' ? 'border-amber-400 dark:border-amber-700' : 'border-[hsl(var(--border))]'">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0 flex-1">
        <div class="flex items-center gap-2">
          <span class="text-xs font-semibold text-[hsl(var(--muted-foreground))]">{{ t('setup_step') }} {{ step.number }}</span>
          <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="chip.cls">{{ chip.label }}</span>
          <span v-if="!step.required" class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('setup_optional_hint') }}</span>
        </div>
        <h2 class="mt-1 text-base font-semibold">{{ t('setup_step_' + step.key) }}</h2>
        <p v-if="describe" class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('setup_step_' + step.key + '_desc') }}</p>
      </div>
      <div class="flex flex-wrap gap-2"><slot name="actions" /></div>
    </div>
    <ol v-if="step.gaps.length" class="mt-2 list-decimal space-y-0.5 pl-5 text-sm">
      <li v-for="gap in step.gaps" :key="gap.key" :class="gap.severity === 'gap' ? 'font-medium text-amber-800 dark:text-amber-300' : 'text-[hsl(var(--muted-foreground))]'">
        {{ t('setup_gap_' + gap.key, { count: gap.count }) }}
      </li>
    </ol>
    <div v-if="$slots.default" class="mt-3"><slot /></div>
  </section>
</template>
