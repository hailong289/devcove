<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ensureMonacoEnvironment, monacoThemeFromDocument, registerManagerMonacoThemes } from '../lib/monaco'

// Both sides stay editable: text is pasted straight into the left and right panes.
const props = defineProps({
  original: { type: String, default: '' },
  modified: { type: String, default: '' },
  options: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:original', 'update:modified', 'changes'])

const host = ref(null)
let monaco = null
let editor = null
let models = null
let themeObserver = null

onMounted(async () => {
  ensureMonacoEnvironment()
  monaco = await import('monaco-editor/esm/vs/editor/editor.api')
  if (!host.value) return
  registerManagerMonacoThemes(monaco)
  editor = monaco.editor.createDiffEditor(host.value, {
    theme: monacoThemeFromDocument(),
    automaticLayout: true,
    originalEditable: true,
    minimap: { enabled: false },
    scrollBeyondLastLine: false,
    wordWrap: 'on',
    fontSize: 13,
    lineHeight: 20,
    renderOverviewRuler: false,
    ...props.options,
  })
  models = { original: monaco.editor.createModel(props.original, 'plaintext'), modified: monaco.editor.createModel(props.modified, 'plaintext') }
  editor.setModel(models)
  for (const side of ['original', 'modified']) {
    models[side].onDidChangeContent(() => {
      if (models[side].getValue() !== props[side]) emit(`update:${side}`, models[side].getValue())
    })
  }
  editor.onDidUpdateDiff(() => emit('changes', editor.getLineChanges()?.length ?? 0))
  themeObserver = new MutationObserver(() => monaco.editor.setTheme(monacoThemeFromDocument()))
  themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
})

for (const side of ['original', 'modified']) {
  watch(
    () => props[side],
    (value) => {
      if (models && models[side].getValue() !== value) models[side].setValue(value ?? '')
    },
  )
}
watch(
  () => props.options,
  (options) => editor?.updateOptions(options),
  { deep: true },
)

onBeforeUnmount(() => {
  themeObserver?.disconnect()
  editor?.dispose()
  models?.original.dispose()
  models?.modified.dispose()
  editor = null
  models = null
})
</script>

<template>
  <div ref="host" class="monaco-diff-host"></div>
</template>
