<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { JsonNum, formatPath } from '../lib/dataTools'
import { timestampHint } from '../lib/dataConverters'
import { highlightSegments } from '../lib/jsonSearch'

const props = defineProps({
  value: { default: null },
  name: { type: [String, Number], default: null },
  parts: { type: Array, default: () => [] },
  depth: { type: Number, default: 0 },
  filtered: { type: Object, default: null },
  query: { type: String, default: '' },
})
const emit = defineEmits(['pick'])
const { t } = useI18n()

// Big arrays render in pages so a 50k-row paste does not freeze the tab.
const PAGE = 200

const effectiveValue = computed(() => (props.filtered ? props.filtered.value : props.value))
const effectiveName = computed(() => (props.filtered ? props.filtered.key : props.name))
const effectiveParts = computed(() => (props.filtered ? props.filtered.parts : props.parts))
const hasFilteredChildren = computed(() => Boolean(props.filtered && Array.isArray(props.filtered.children)))

const isArray = computed(() => (props.filtered ? props.filtered.isArray : Array.isArray(effectiveValue.value)))
const isBranch = computed(() =>
  props.filtered
    ? props.filtered.isBranch
    : effectiveValue.value !== null && typeof effectiveValue.value === 'object' && !(effectiveValue.value instanceof JsonNum),
)
const open = ref(props.filtered ? props.filtered.hasMatchingDescendant : props.depth < 2)
const limit = ref(PAGE)

watch(
  () => props.filtered,
  (next) => {
    limit.value = PAGE
    open.value = next ? next.hasMatchingDescendant : props.depth < 2
  },
)

const entries = computed(() => {
  if (!isBranch.value || hasFilteredChildren.value) return []
  const v = effectiveValue.value
  const keys = isArray.value ? v.map((_, i) => i) : Object.keys(v)
  return keys.map((key) => ({ key, value: v[key] }))
})
const filteredChildren = computed(() => (hasFilteredChildren.value ? props.filtered.children : []))
const totalVisibleChildren = computed(() => (hasFilteredChildren.value ? filteredChildren.value.length : entries.value.length))

const scalar = computed(() => {
  const v = effectiveValue.value
  if (v instanceof JsonNum) return { text: v.raw, kind: 'number' }
  if (v === null) return { text: 'null', kind: 'literal' }
  if (typeof v === 'string') return { text: JSON.stringify(v), kind: 'string' }
  return { text: String(v), kind: typeof v === 'boolean' ? 'literal' : 'number' }
})
const summary = computed(() => {
  if (hasFilteredChildren.value) {
    const shown = filteredChildren.value.length
    const total = props.filtered.totalChildren
    const count = shown < total ? `${shown}/${total}` : String(total)
    return isArray.value ? `[${count}]` : `{${count}}`
  }
  const total = props.filtered ? props.filtered.totalChildren : entries.value.length
  return isArray.value ? `[${total}]` : `{${total}}`
})

const keyText = computed(() => (typeof effectiveName.value === 'number' ? String(effectiveName.value) : JSON.stringify(effectiveName.value)))
const keySegments = computed(() =>
  props.filtered?.matchedKey ? highlightSegments(keyText.value, props.query) : [{ text: keyText.value, match: false }],
)
const valueSegments = computed(() =>
  props.filtered?.matchedValue ? highlightSegments(scalar.value.text, props.query) : [{ text: scalar.value.text, match: false }],
)

function pick() {
  emit('pick', formatPath(effectiveParts.value))
}
</script>

<template>
  <div class="json-tree-node">
    <div class="json-tree-row" :class="{ 'is-path-match': filtered?.matchedPath }">
      <button
        v-if="isBranch"
        type="button"
        class="json-tree-toggle"
        :aria-expanded="open"
        :aria-label="open ? t('data_tools.tree_collapse') : t('data_tools.tree_expand')"
        @click="open = !open"
      >
        <i :class="open ? 'pi pi-chevron-down' : 'pi pi-chevron-right'" aria-hidden="true"></i>
      </button>
      <span v-else class="json-tree-toggle-spacer" />
      <button v-if="effectiveName !== null" type="button" class="json-tree-key" :title="t('data_tools.tree_copy_path')" @click="pick">
        <template v-for="(seg, idx) in keySegments" :key="idx">
          <mark v-if="seg.match" class="json-tree-mark">{{ seg.text }}</mark>
          <template v-else>{{ seg.text }}</template>
        </template>
      </button>
      <span v-if="effectiveName !== null" class="json-tree-colon">:</span>
      <span v-if="isBranch" class="json-tree-summary" @click="open = !open">{{ summary }}</span>
      <span v-else class="json-tree-value" :class="`is-${scalar.kind}`" :title="timestampHint(effectiveValue) || undefined">
        <template v-for="(seg, idx) in valueSegments" :key="idx">
          <mark v-if="seg.match" class="json-tree-mark">{{ seg.text }}</mark>
          <template v-else>{{ seg.text }}</template>
        </template>
      </span>
    </div>
    <div v-if="isBranch && open" class="json-tree-children">
      <template v-if="hasFilteredChildren">
        <JsonTree
          v-for="child in filteredChildren.slice(0, limit)"
          :key="child.key"
          :filtered="child"
          :query="query"
          :depth="depth + 1"
          @pick="(path) => emit('pick', path)"
        />
      </template>
      <template v-else>
        <JsonTree
          v-for="entry in entries.slice(0, limit)"
          :key="entry.key"
          :value="entry.value"
          :name="entry.key"
          :parts="[...effectiveParts, entry.key]"
          :depth="depth + 1"
          @pick="(path) => emit('pick', path)"
        />
      </template>
      <button v-if="totalVisibleChildren > limit" type="button" class="json-tree-more" @click="limit += PAGE">
        {{ t('data_tools.tree_more', { count: totalVisibleChildren - limit }) }}
      </button>
    </div>
  </div>
</template>
