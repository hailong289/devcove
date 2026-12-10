<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'

// Add IPs one at a time, listed below with a remove button. The server validates again (AccessConfig::normalizeIps).
const model = defineModel({ type: Array, default: () => [] })
defineProps({ inputId: { type: String, default: '' } })

const { t } = useI18n()
const draft = ref('')
const error = ref('')

const IPV4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}(\/(3[0-2]|[12]?\d))?$/
const IPV6 = /^[0-9a-f:]*:[0-9a-f:.]*(\/(12[0-8]|1[01]\d|[1-9]?\d))?$/i

function add() {
  const value = draft.value.trim().toLowerCase()
  if (!value) return
  if (!IPV4.test(value) && !IPV6.test(value)) {
    error.value = t('validation.blocked_ips', { ips: value })
    return
  }
  if (!model.value.includes(value)) model.value = [...model.value, value]
  draft.value = ''
  error.value = ''
}

function remove(ip) {
  model.value = model.value.filter((item) => item !== ip)
}
</script>

<template>
  <div class="ip-list-input">
    <div class="ip-list-input-row">
      <InputText
        :id="inputId || undefined"
        v-model="draft"
        :placeholder="t('ip_list.placeholder')"
        :invalid="!!error"
        fluid
        @keydown.enter.prevent="add"
      />
      <Button type="button" icon="pi pi-plus" :label="t('ip_list.add')" :disabled="!draft.trim()" @click="add" />
    </div>
    <small v-if="error" class="p-error">{{ error }}</small>
    <ul v-if="model.length" class="ip-list-input-items">
      <li v-for="ip in model" :key="ip">
        <code>{{ ip }}</code>
        <Button
          type="button"
          icon="pi pi-trash"
          severity="danger"
          text
          rounded
          size="small"
          :aria-label="t('ip_list.remove', { ip })"
          @click="remove(ip)"
        />
      </li>
    </ul>
    <p v-else class="empty">{{ t('ip_list.empty') }}</p>
  </div>
</template>
