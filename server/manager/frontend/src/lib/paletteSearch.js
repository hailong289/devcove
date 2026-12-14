/**
 * Quick-search ranking for the command palette. Every query word must appear in the label or
 * hint (case-insensitive, accents ignored); label-prefix matches come first, then label matches.
 * An empty query returns the items in their given order.
 */
export function filterPalette(items, query, limit = 30) {
  const words = fold(query).split(/\s+/).filter(Boolean)
  if (!words.length) return items.slice(0, limit)
  const ranked = []
  items.forEach((item, index) => {
    const label = fold(item.label)
    const haystack = `${label} ${fold(item.hint)}`
    if (!words.every((word) => haystack.includes(word))) return
    const rank = label.startsWith(words[0]) ? 0 : words.every((word) => label.includes(word)) ? 1 : 2
    ranked.push({ item, rank, index })
  })
  ranked.sort((a, b) => a.rank - b.rank || a.index - b.index)
  return ranked.slice(0, limit).map((entry) => entry.item)
}

// "Dịch vụ" must match "dich vu": strip diacritics, đ has no decomposition.
function fold(text) {
  return String(text || '')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
}
