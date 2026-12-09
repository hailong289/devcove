<script setup>
import { computed } from 'vue'
import Select from 'primevue/select'
import { useManager } from '../composables/useManager'

defineProps({
  inputId: { type: String, default: undefined },
  invalid: { type: Boolean, default: false },
  placeholder: { type: String, default: '' },
})

const model = defineModel({ type: String, default: '' })
const { domainEntries } = useManager()

const options = computed(() => {
  const names = []
  const seen = new Set()
  for (const item of domainEntries.value) {
    const name = String(item.domain_name || '').trim().toLowerCase()
    if (!name || seen.has(name)) continue
    seen.add(name)
    names.push(name)
  }
  return names
})
</script>

<template>
  <Select
    v-model="model"
    :input-id="inputId"
    :options="options"
    :invalid="invalid"
    editable
    fluid
    :placeholder="placeholder || $t('form.server_domain_placeholder')"
    :aria-label="$t('form.domain')"
    autocomplete="off"
    spellcheck="false"
  />
</template>
