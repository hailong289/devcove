<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import SelectButton from 'primevue/selectbutton'
import { useRouter } from 'vue-router'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { useTabActive } from '../lib/routeTabs'

const POLL_MS = 5000

const { t, locale } = useI18n()
const { showToast, translateApiError } = useManager()
const tabActive = useTabActive()
const router = useRouter()

const mail = ref({ total: 0, unread: 0, messages: [] })
const loading = ref(true)
const unavailable = ref(false)
const query = ref('')
const selectedId = ref('')
const message = ref(null)
const messageLoading = ref(false)
const view = ref('html')
const busy = ref(false)
const syncing = ref(false)
let pollTimer = null
let searchTimer = null

const viewOptions = computed(() =>
  ['html', 'text'].map((mode) => ({
    value: mode,
    label: t(`mail.view_${mode}`),
    disabled: mode === 'html' ? !message.value?.html : !message.value?.text,
  })),
)
const selected = computed(() => mail.value.messages.find((item) => item.id === selectedId.value) || null)

function person(addr) {
  if (!addr) return ''
  return addr.name || addr.address
}

function formatTime(iso) {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  const sameDay = date.toDateString() === new Date().toDateString()
  return sameDay
    ? date.toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' })
    : date.toLocaleDateString(locale.value, { day: '2-digit', month: '2-digit' })
}

function formatSize(bytes) {
  return bytes < 1024 ? `${bytes} B` : `${(bytes / 1024).toFixed(1)} KB`
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const params = new URLSearchParams()
    if (query.value.trim()) params.set('q', query.value.trim())
    const result = await apiGet(`/api/mail/messages${params.size ? `?${params}` : ''}`)
    mail.value = result.mail
    unavailable.value = false
  } catch (error) {
    if (error?.payload?.error?.key === 'mail.unavailable') unavailable.value = true
    else if (!silent) showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

// Pull the inbox now instead of waiting for the next poll; keeps the open email when it still exists.
async function sync() {
  syncing.value = true
  try {
    await load({ silent: true })
    if (unavailable.value) showToast('failure', t('mail.unavailable'))
    else showToast('success', t('mail.synced', { total: mail.value.total, unread: mail.value.unread }))
  } finally {
    syncing.value = false
  }
}

async function open(item) {
  selectedId.value = item.id
  messageLoading.value = true
  try {
    message.value = (await apiGet(`/api/mail/messages/${encodeURIComponent(item.id)}`)).message
    item.read = true
    view.value = message.value.html ? 'html' : 'text'
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    messageLoading.value = false
  }
}

async function remove(ids) {
  if (!ids.length && !(await confirmDialog(t('mail.clear_confirm'), { acceptLabel: t('mail.clear'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
  busy.value = true
  try {
    const result = await apiSend('DELETE', '/api/mail/messages', { ids })
    if (!ids.length || ids.includes(selectedId.value)) {
      selectedId.value = ''
      message.value = null
    }
    showToast('success', t(result.message_key))
    await load({ silent: true })
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    busy.value = false
  }
}

watch(query, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => load({ silent: true }), 300)
})

onMounted(() => {
  load()
  pollTimer = setInterval(() => {
    if (document.visibilityState === 'visible' && tabActive.value && !busy.value) load({ silent: true })
  }, POLL_MS)
})

onUnmounted(() => {
  clearInterval(pollTimer)
  clearTimeout(searchTimer)
})
</script>

<template>
  <section class="panel mail-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('mail.title') }}</h2>
          <p>{{ t('mail.subtitle') }}</p>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-refresh"
            :label="syncing ? t('action.working') : t('mail.sync')"
            :loading="syncing"
            :disabled="busy || syncing || loading"
            @click="sync"
          />
          <Button
            type="button"
            severity="danger"
            outlined
            icon="pi pi-trash"
            :label="t('mail.clear')"
            :disabled="busy || unavailable || !mail.total"
            @click="remove([])"
          />
        </div>
      </div>
    </div>

    <p v-if="loading" class="panel-body">{{ t('loading') }}</p>
    <div v-else-if="unavailable" class="panel-body mail-empty">
      <h3>{{ t('mail.unavailable_title') }}</h3>
      <p>{{ t('mail.unavailable_hint') }}</p>
      <Button type="button" :label="t('mail.open_services')" @click="router.push({ name: 'services' })" />
    </div>
    <div v-else class="mail-layout">
      <aside class="mail-list">
        <div class="mail-list-head">
          <InputText v-model="query" type="search" size="small" :placeholder="t('mail.search')" :aria-label="t('mail.search')" fluid />
          <span class="mail-list-count">{{ t('mail.count', { total: mail.total, unread: mail.unread }) }}</span>
        </div>
        <p v-if="!mail.messages.length" class="mail-list-empty">
          {{ query.trim() ? t('mail.search_empty') : t('mail.empty') }}
        </p>
        <ul v-else>
          <li v-for="item in mail.messages" :key="item.id">
            <button
              type="button"
              class="mail-item"
              :class="{ 'is-selected': item.id === selectedId, 'is-unread': !item.read }"
              :aria-current="item.id === selectedId ? 'true' : undefined"
              @click="open(item)"
            >
              <span class="mail-item-top">
                <span class="mail-item-from">{{ person(item.from) }}</span>
                <time class="mail-item-time" :datetime="item.created">{{ formatTime(item.created) }}</time>
              </span>
              <span class="mail-item-subject">{{ item.subject || t('mail.no_subject') }}</span>
              <span class="mail-item-snippet">{{ item.snippet }}</span>
            </button>
          </li>
        </ul>
      </aside>

      <article class="mail-reader">
        <p v-if="!selected && !message" class="mail-reader-empty">{{ t('mail.pick') }}</p>
        <p v-else-if="messageLoading && !message" class="mail-reader-empty">{{ t('loading') }}</p>
        <template v-else-if="message">
          <header class="mail-reader-head">
            <h3>{{ message.subject || t('mail.no_subject') }}</h3>
            <dl class="mail-meta">
              <dt>{{ t('mail.from') }}</dt>
              <dd>{{ person(message.from) }} <span v-if="message.from.name">&lt;{{ message.from.address }}&gt;</span></dd>
              <dt>{{ t('mail.to') }}</dt>
              <dd>{{ message.to.map((addr) => addr.address).join(', ') }}</dd>
              <template v-if="message.cc.length">
                <dt>Cc</dt>
                <dd>{{ message.cc.map((addr) => addr.address).join(', ') }}</dd>
              </template>
              <dt>{{ t('mail.date') }}</dt>
              <dd>{{ new Date(message.date).toLocaleString(locale) }}</dd>
            </dl>
            <div class="mail-reader-tools">
              <SelectButton
                v-model="view"
                :options="viewOptions"
                option-label="label"
                option-value="value"
                option-disabled="disabled"
                :allow-empty="false"
                size="small"
                :aria-label="t('mail.view')"
              />
              <span v-if="message.attachments.length" class="mail-attachments">
                <i class="pi pi-paperclip" aria-hidden="true"></i>
                {{ message.attachments.map((a) => `${a.name} (${formatSize(a.size)})`).join(', ') }}
              </span>
              <Button
                type="button"
                size="small"
                severity="danger"
                text
                icon="pi pi-trash"
                :label="t('action.delete')"
                :disabled="busy"
                @click="remove([message.id])"
              />
            </div>
          </header>
          <!-- Empty sandbox: the email's HTML renders but its scripts, forms and links stay inert. -->
          <iframe
            v-if="view === 'html' && message.html"
            class="mail-body-html"
            sandbox=""
            :srcdoc="message.html"
            :title="message.subject"
          ></iframe>
          <pre v-else class="mail-body-text">{{ message.text || t('mail.no_body') }}</pre>
        </template>
      </article>
    </div>
  </section>
</template>
