<script setup>
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import { apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

// Public link for one site (Cloudflare Quick Tunnel). `tunnel` comes from GET /api/tunnels via the parent.
const props = defineProps({
  serverKey: { type: String, default: '' },
  domain: { type: String, default: '' },
  tunnel: { type: Object, default: () => ({ state: 'off', url: '' }) },
})
const emit = defineEmits(['close', 'refresh'])

const { t } = useI18n()
const { showToast, translateApiError } = useManager()
const pending = ref('')
const copied = ref(false)
// Same choices as SiteTunnel::DURATIONS; 0 = until stopped by hand.
const minutes = ref(60)
const durationOptions = computed(() =>
  [30, 60, 120, 240, 480, 0].map((value) => ({
    value,
    label: !value
      ? t('tunnel.duration_never')
      : value < 60
        ? t('tunnel.duration_minutes', { n: value })
        : t('tunnel.duration_hours', { n: value / 60 }),
  })),
)
const expiresText = computed(() => {
  const at = Number(props.tunnel?.expires_at) || 0
  return at ? new Date(at * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''
})
let timer = null

const state = computed(() => props.tunnel?.state || 'off')

function stopPoll() {
  if (timer) clearInterval(timer)
  timer = null
}

// cloudflared needs a few seconds to get its URL; poll the parent's list until it shows up.
watch(
  () => [props.serverKey, state.value],
  () => {
    stopPoll()
    if (props.serverKey && state.value === 'starting') timer = setInterval(() => emit('refresh'), 2000)
  },
  { immediate: true },
)
onUnmounted(stopPoll)

async function run(method) {
  if (method === 'POST' && !(await confirmDialog(t('tunnel.start_confirm', { domain: props.domain }), { acceptLabel: t('tunnel.start'), rejectLabel: t('action.cancel') }))) return
  pending.value = method
  try {
    const result = await apiSend(method, `/api/servers/${encodeURIComponent(props.serverKey)}/tunnel`, method === 'POST' ? { minutes: minutes.value } : {})
    showToast('success', t(result.message_key))
    emit('refresh')
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function copy() {
  try {
    await navigator.clipboard.writeText(props.tunnel.url)
    copied.value = true
    setTimeout(() => (copied.value = false), 1500)
  } catch {
    showToast('failure', t('tunnel.copy_failed'))
  }
}
</script>

<template>
  <Dialog
    :visible="!!serverKey"
    modal
    :header="t('tunnel.title', { domain })"
    :style="{ width: 'min(560px, 100%)' }"
    dismissable-mask
    @update:visible="(v) => { if (!v) emit('close') }"
  >
    <div class="site-tunnel">
      <p class="create-hint">{{ t('tunnel.hint') }}</p>

      <template v-if="state === 'on'">
        <label for="tunnel-url"><strong>{{ t('tunnel.url') }}</strong></label>
        <div class="ip-list-input-row">
          <InputText id="tunnel-url" :model-value="tunnel.url" readonly fluid @focus="$event.target.select()" />
          <Button type="button" icon="pi pi-copy" :label="copied ? t('tunnel.copied') : t('tunnel.copy')" severity="secondary" @click="copy" />
          <a :href="tunnel.url" target="_blank" rel="noreferrer" class="p-button p-component p-button-secondary p-button-text">
            <i class="pi pi-external-link" aria-hidden="true" />
          </a>
        </div>
        <Message severity="warn" :closable="false">{{ t('tunnel.public_warning') }}</Message>
      </template>
      <p v-if="expiresText && state !== 'off'"><i class="pi pi-clock" aria-hidden="true" /> {{ t('tunnel.expires_at', { time: expiresText }) }}</p>
      <p v-else-if="state === 'starting'"><i class="pi pi-spin pi-spinner" aria-hidden="true" /> {{ t('tunnel.starting') }}</p>
      <Message v-else-if="state === 'error'" severity="error" :closable="false">{{ t('tunnel.error') }}</Message>
      <p v-else>{{ t('tunnel.off') }}</p>

      <template v-if="state === 'off' || state === 'error'">
        <label for="tunnel-duration"><strong>{{ t('tunnel.duration') }}</strong></label>
        <Select
          v-model="minutes"
          input-id="tunnel-duration"
          :options="durationOptions"
          option-label="label"
          option-value="value"
          :disabled="!!pending"
          fluid
        />
      </template>

      <p class="create-hint">{{ t('tunnel.limits') }}</p>
    </div>
    <template #footer>
      <Button
        v-if="state !== 'off'"
        type="button"
        severity="danger"
        outlined
        :label="pending === 'DELETE' ? t('action.working') : t('tunnel.stop')"
        :loading="pending === 'DELETE'"
        :disabled="!!pending"
        @click="run('DELETE')"
      />
      <Button
        v-if="state === 'off' || state === 'error'"
        type="button"
        icon="pi pi-globe"
        :label="pending === 'POST' ? t('tunnel.pulling') : t('tunnel.start')"
        :loading="pending === 'POST'"
        :disabled="!!pending"
        @click="run('POST')"
      />
      <Button type="button" severity="secondary" text :label="t('readiness.close')" @click="emit('close')" />
    </template>
  </Dialog>
</template>
