<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { JsonNum, formatPath } from '../lib/dataTools'
import { timestampHint } from '../lib/dataConverters'

const props = defineProps({
  value: { default: null },
  name: { type: [String, Number], default: null },
  parts: { type: Array, default: () => [] },
  depth: { type: Number, default: 0 },
})
const emit = defineEmits(['pick'])
const { t } = useI18n()

// Big arrays render in pages so a 50k-row paste does not freeze the tab.
const PAGE = 200

const isArray = computed(() => Array.isArray(props.value))
const isBranch = computed(() => props.value !== null && typeof props.value === 'object' && !(props.value instanceof JsonNum))
const open = ref(props.depth < 2)
const limit = ref(PAGE)
const entries = computed(() => {
  if (!isBranch.value) return []
  const keys = isArray.value ? props.value.map((_, i) => i) : Object.keys(props.value)
  return keys.map((key) => ({ key, value: props.value[key] }))
})
const scalar = computed(() => {
  const v = props.value
  if (v instanceof JsonNum) return { text: v.raw, kind: 'number' }
  if (v === null) return { text: 'null', kind: 'literal' }
  if (typeof v === 'string') return { text: JSON.stringify(v), kind: 'string' }
  return { text: String(v), kind: typeof v === 'boolean' ? 'literal' : 'number' }
})
const summary = computed(() => (isArray.value ? `[${entries.value.length}]` : `{${entries.value.length}}`))

function pick() {
  emit('pick', formatPath(props.parts))
}
</script>

<template>
  <div class="json-tree-node">
    <div class="json-tree-row">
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
      <button v-if="name !== null" type="button" class="json-tree-key" :title="t('data_tools.tree_copy_path')" @click="pick">
        {{ typeof name === 'number' ? name : JSON.stringify(name) }}
      </button>
      <span v-if="name !== null" class="json-tree-colon">:</span>
      <span v-if="isBranch" class="json-tree-summary" @click="open = !open">{{ summary }}</span>
      <span v-else class="json-tree-value" :class="`is-${scalar.kind}`" :title="timestampHint(value) || undefined">{{ scalar.text }}</span>
    </div>
    <div v-if="isBranch && open" class="json-tree-children">
      <JsonTree
        v-for="entry in entries.slice(0, limit)"
        :key="entry.key"
        :value="entry.value"
        :name="entry.key"
        :parts="[...parts, entry.key]"
        :depth="depth + 1"
        @pick="(path) => emit('pick', path)"
      />
      <button v-if="entries.length > limit" type="button" class="json-tree-more" @click="limit += PAGE">
        {{ t('data_tools.tree_more', { count: entries.length - limit }) }}
      </button>
    </div>
  </div>
</template>
