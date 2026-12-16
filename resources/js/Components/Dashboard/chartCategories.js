/**
 * The categories the dashboard chart stacks its bars by, with their colours.
 * The chart and the month view's filter read them from here, so a category
 * looks the same in both.
 */
export const chartCategories = [
  { key: 'jobs', side: 'revenue', color: '#166534', light: 'rgba(22,101,52,0.18)' },
  { key: 'material', side: 'revenue', color: '#22c55e', light: 'rgba(34,197,94,0.18)' },
  { key: 'other', side: 'revenue', color: '#86efac', light: 'rgba(134,239,172,0.25)' },
  { key: 'wages', side: 'expenses', color: '#991b1b', light: 'rgba(153,27,27,0.18)' },
  { key: 'rent', side: 'expenses', color: '#ea580c', light: 'rgba(234,88,12,0.18)' },
  { key: 'it', side: 'expenses', color: '#7c3aed', light: 'rgba(124,58,237,0.18)' },
  { key: 'office', side: 'expenses', color: '#ca8a04', light: 'rgba(202,138,4,0.18)' },
  { key: 'other', side: 'expenses', color: '#f87171', light: 'rgba(248,113,113,0.22)' },
]

const fallback = { revenue: '#86efac', expenses: '#f87171' }

/** The bar colour of a category; an unknown one takes the colour of its side's "other". */
export function categoryColor(side, key) {
  return chartCategories.find((c) => c.side === side && c.key === key)?.color ?? fallback[side]
}

/** Dark or light text, whichever reads on the given background. */
export function textOn(hex) {
  const n = parseInt(hex.slice(1), 16)
  const [r, g, b] = [(n >> 16) & 255, (n >> 8) & 255, n & 255]
  return (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? '#14532d' : '#ffffff'
}
