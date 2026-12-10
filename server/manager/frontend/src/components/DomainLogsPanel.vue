<script setup>
import { onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { useTabActive } from '../lib/routeTabs'

// Per-domain access/error logs, shared by the Nginx and Apache pages (`api` is /api/nginx or /api/apache).
const props = defineProps({
  api: { type: String, required: true },
  hint: { type: String, required: true },
  active: { type: Boolean, default: false },
  pollMs: { type: Number, default: 5000 },
})

const { t } = useI18n()
const { showToast, translateApiError } = useManager()
const tabActive = useTabActive()

const list = ref([])
const loading = ref(false)
const selected = ref('')
const logs = ref(null)
const detailLoading = ref(false)
const pending = ref(false)
let timer = null

function formatSize(bytes) {
  if (!bytes && bytes !== 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  return `${(bytes / 1024).toFixed(1)} KB`
}

function formatTime(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString()
}

async function loadList({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const result = await apiGet(`${props.api}/domain-logs`)
    list.value = result.domains || []
    if (selected.value && !list.value.some((item) => item.domain === selected.value)) {
      selected.value = ''
      logs.value = null
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    if (!silent) loading.value = false
  }
}

async function open(domain, { silent = false } = {}) {
  selected.value = domain
  if (!silent) detailLoading.value = true
  try {
    const result = await apiGet(`${props.api}/domain-logs/${encodeURIComponent(domain)}`)
    logs.value = result.domain_logs
  } catch (error) {
    if (!silent) {
      showToast('failure', translateApiError(error))
      selected.value = ''
      logs.value = null
    }
  } finally {
    if (!silent) detailLoading.value = false
  }
}

async function clear() {
  if (!selected.value) return
  if (!(await confirmDialog(t('nginx.domain_logs_clear_confirm', { domain: selected.value }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
  pending.value = true
  try {
    const result = await apiSend('POST', `${props.api}/domain-logs/${encodeURIComponent(selected.value)}/clear`, { which: 'both' })
    logs.value = result.domain_logs
    showToast('success', t(result.message_key || 'nginx.domain_logs_cleared'))
    await loadList({ silent: true })
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = false
  }
}

async function refresh() {
  await loadList()
  if (selected.value) await open(selected.value, { silent: true })
}

function stopPoll() {
  if (timer) clearInterval(timer)
  timer = null
}

watch(
  () => props.active,
  (active) => {
    stopPoll()
    if (!active) return
    loadList()
    timer = setInterval(() => {
      if (document.visibilityState !== 'visible' || !tabActive.value || pending.value) return
      loadList({ silent: true })
      if (selected.value) open(selected.value, { silent: true })
    }, props.pollMs)
  },
  { immediate: true },
)

onUnmounted(stopPoll)

defineExpose({ refresh, loading })
</script>

<template>
  <div class="nginx-domain-logs">
    <div class="nginx-tab-pad">
      <p class="status-line">{{ hint }}</p>
    </div>
    <div v-if="loading && list.length === 0" class="nginx-tab-pad">
      {{ t('loading') }}
    </div>
    <div v-else-if="list.length === 0" class="nginx-tab-pad empty">
      {{ t('nginx.domain_logs_empty') }}
    </div>
    <div v-else class="nginx-templates-layout">
      <DataTable
        :value="list"
        data-key="domain"
        striped-rows
        :row-class="(row) => (row.domain === selected ? 'is-selected' : '')"
        class="nginx-templates-list"
        @row-click="(e) => open(e.data.domain)"
      >
        <Column :header="t('nginx.domain_logs_domain')">
          <template #body="{ data: item }"><code>{{ item.domain }}</code></template>
        </Column>
        <Column :header="t('nginx.log_access')">
          <template #body="{ data: item }">
            {{ item.access?.available ? formatSize(item.access.size) : '—' }}
          </template>
        </Column>
        <Column :header="t('nginx.log_error')">
          <template #body="{ data: item }">
            {{ item.error?.available ? formatSize(item.error.size) : '—' }}
          </template>
        </Column>
      </DataTable>
      <div class="nginx-domain-log-viewer">
        <div v-if="!selected" class="nginx-pane-empty">
          {{ t('nginx.domain_logs_pick') }}
        </div>
        <div v-else-if="detailLoading && !logs" class="nginx-pane-empty">
          {{ t('loading') }}
        </div>
        <template v-else-if="logs">
          <div class="nginx-template-editor-head">
            <strong><code>{{ logs.domain }}</code></strong>
            <div class="actions">
              <Button
                type="button"
                size="small"
                :label="t('nginx.refresh')"
                :disabled="detailLoading || pending"
                @click="open(selected)"
              />
              <Button
                type="button"
                size="small"
                severity="danger"
                outlined
                :label="pending ? t('action.working') : t('nginx.domain_logs_clear')"
                :loading="pending"
                :disabled="detailLoading || pending"
                @click="clear"
              />
            </div>
          </div>
          <div class="nginx-domain-log-grid">
            <article v-for="kind in ['error', 'access']" :key="kind" class="nginx-log-card">
              <div class="nginx-log-card-head">
                <h3>
                  {{ t(`nginx.log_${kind}`) }}
                  <span v-if="logs[kind]?.updated_at" class="nginx-template-meta">
                    · {{ formatTime(logs[kind].updated_at) }} ·
                    {{ formatSize(logs[kind].size) }}
                  </span>
                </h3>
              </div>
              <pre class="nginx-log-pre">{{
                logs[kind]?.available ? logs[kind].content || t('nginx.log_empty') : t('nginx.log_empty')
              }}</pre>
            </article>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>
