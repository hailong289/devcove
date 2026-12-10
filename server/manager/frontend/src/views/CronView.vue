<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { splitServerPath } from '../lib/frameworkPaths'
import { addToast, toastSeverityFromType } from '../lib/toast'

const { t } = useI18n()
const { data, serverEntries } = useManager()

const service = ref('')
const directoryPreset = ref('')
const directory = ref('')
const command = ref('')
const minutes = ref(1)
const envFile = ref('')
const jobs = ref([])
const busy = ref(false)

const serviceOptions = computed(() =>
  Object.keys(data.supervisor_services?.targets || {}).map((id) => ({ label: id, value: id })),
)

const directoryOptions = computed(() => {
  const seen = new Set()
  const options = []
  for (const { key, server } of serverEntries.value) {
    const { projectDir } = splitServerPath(server.SERVER_PATH || '')
    if (!projectDir.startsWith('/var/www/source/') || seen.has(projectDir)) continue
    seen.add(projectDir)
    const name = server.DOMAIN_NAME || server.APP_NAME || key
    options.push({ label: `${name} · ${projectDir}`, value: projectDir })
  }
  return options
})

const siteByDirectory = computed(() => {
  const names = {}
  for (const { key, server } of serverEntries.value) {
    const { projectDir } = splitServerPath(server.SERVER_PATH || '')
    names[projectDir] ??= server.DOMAIN_NAME || server.APP_NAME || key
  }
  return names
})

// Sites sharing the chosen directory with their own ENV_FILE (scripts/php/env-prepend.php).
const envFileOptions = computed(() => {
  const dir = directory.value.trim().replace(/\/+$/, '')
  const options = []
  for (const { server } of serverEntries.value) {
    const name = server.ENV_FILE || ''
    if (!name || name === '.env' || splitServerPath(server.SERVER_PATH || '').projectDir !== dir) continue
    const value = `${dir}/${name}`
    if (!options.some((item) => item.value === value)) options.push({ label: name, value })
  }
  return options.length ? [{ label: t('cron.env_default'), value: '' }, ...options] : []
})

function envFileName(path) {
  return String(path || '').split('/').pop()
}

function intervalLabel(value) {
  const n = Number(value)
  return n === 1 ? t('cron.every_minute') : t('cron.every_minutes', { n })
}

function applyDirectoryPreset(value) {
  if (!value) return
  directoryPreset.value = value
  directory.value = value
}

function toast(type, detail) {
  addToast({ severity: toastSeverityFromType(type), summary: detail })
}

async function load() {
  if (!service.value) {
    jobs.value = []
    return
  }
  try {
    const payload = await apiGet(`/api/crons/${encodeURIComponent(service.value)}`)
    jobs.value = payload.jobs || []
  } catch (error) {
    toast('error', error?.payload?.error?.key || t('cron.invalid_command'))
  }
}

async function createJob() {
  busy.value = true
  try {
    const result = await apiSend('POST', `/api/crons/${encodeURIComponent(service.value)}`, {
      directory: directory.value,
      command: command.value,
      minutes: Number(minutes.value),
      env_file: envFile.value,
    })
    toast('success', t(result.message_key || 'cron.saved'))
    await load()
  } catch (error) {
    const key = error?.payload?.error?.key
    toast('error', key ? t(key) : t('cron.invalid_command'))
  } finally {
    busy.value = false
  }
}

async function remove(name) {
  busy.value = true
  try {
    await apiSend('DELETE', `/api/crons/${encodeURIComponent(service.value)}/${encodeURIComponent(name)}`)
    toast('success', t('cron.deleted'))
    await load()
  } catch (error) {
    toast('error', error?.payload?.error?.key || t('cron.invalid_command'))
  } finally {
    busy.value = false
  }
}

watch(service, load)
watch(serviceOptions, (options) => {
  if (!service.value && options[0]) service.value = options[0].value
}, { immediate: true })
watch(directoryOptions, (options) => {
  if (!directory.value && options[0]) applyDirectoryPreset(options[0].value)
  else if (directoryPreset.value && !options.some((item) => item.value === directoryPreset.value)) {
    directoryPreset.value = options.find((item) => item.value === directory.value)?.value || ''
  }
}, { immediate: true })
watch(envFileOptions, (options) => {
  if (!options.some((item) => item.value === envFile.value)) envFile.value = ''
})
watch(directory, (value) => {
  directoryPreset.value = directoryOptions.value.find((item) => item.value === value)?.value || ''
})
onMounted(load)
</script>

<template>
  <section class="panel" data-tour="cron-panel">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('cron.title') }}</h2>
          <p>{{ t('cron.subtitle') }}</p>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            :label="t('sequence.save')"
            :loading="busy"
            :disabled="busy || !service || !directory.trim() || !command.trim()"
            @click="createJob"
          />
        </div>
      </div>
    </div>

    <div class="panel-body cron-body">
      <Message severity="info" :closable="false">{{ t('cron.hint') }}</Message>

      <div class="cron-form">
        <label class="cron-field">
          <span>{{ t('cron.service') }}</span>
          <Select
            v-model="service"
            :options="serviceOptions"
            option-label="label"
            option-value="value"
            fluid
          />
        </label>
        <label class="cron-field cron-field-minutes">
          <span>{{ t('cron.minutes') }}</span>
          <InputNumber v-model="minutes" :min="1" :max="60" fluid />
        </label>
        <label class="cron-field cron-field-wide">
          <span>{{ t('cron.directory') }}</span>
          <div class="cron-directory-row">
            <Select
              :model-value="directoryPreset"
              :options="directoryOptions"
              option-label="label"
              option-value="value"
              :placeholder="t('cron.directory_placeholder')"
              :disabled="!directoryOptions.length"
              class="cron-directory-pick"
              @update:model-value="applyDirectoryPreset"
            />
            <InputText
              v-model="directory"
              fluid
              :placeholder="t('form.project_dir_placeholder')"
            />
          </div>
        </label>
        <label v-if="envFileOptions.length" class="cron-field cron-field-wide">
          <span>{{ t('cron.env_file') }}</span>
          <Select v-model="envFile" :options="envFileOptions" option-label="label" option-value="value" fluid />
        </label>
        <label class="cron-field cron-field-wide">
          <span>{{ t('cron.command') }}</span>
          <InputText
            v-model="command"
            fluid
            :placeholder="t('cron.command_placeholder')"
          />
        </label>
      </div>

      <p v-if="!jobs.length" class="empty">{{ t('cron.empty') }}</p>
      <ul v-else class="cron-list">
        <li v-for="job in jobs" :key="job.name" class="cron-row">
          <div class="cron-row-main">
            <code class="cron-row-command">{{ job.command }}</code>
            <span class="cron-row-meta">
              <span v-if="siteByDirectory[job.directory]">{{ siteByDirectory[job.directory] }}</span>
              <code>{{ job.directory }}</code>
              <code v-if="job.env_file">{{ envFileName(job.env_file) }}</code>
            </span>
          </div>
          <span class="cron-row-interval">{{ intervalLabel(job.minutes) }}</span>
          <Button
            type="button"
            :label="t('sequence.remove')"
            size="small"
            severity="danger"
            text
            :disabled="busy"
            @click="remove(job.name)"
          />
        </li>
      </ul>
    </div>
  </section>
</template>

<style scoped>
.cron-body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.cron-form {
  display: grid;
  grid-template-columns: minmax(12rem, 1fr) 8rem;
  gap: 0.85rem 1rem;
  align-items: end;
}

.cron-field {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: 0;
}

.cron-field > span {
  font-size: 0.85rem;
  font-weight: 500;
  color: var(--p-text-muted-color, var(--muted, #64748b));
}

.cron-field-wide {
  grid-column: 1 / -1;
}

.cron-directory-row {
  display: grid;
  grid-template-columns: minmax(12rem, 0.9fr) minmax(14rem, 1.2fr);
  gap: 0.5rem;
  align-items: center;
}

@media (max-width: 640px) {
  .cron-form {
    grid-template-columns: 1fr;
  }

  .cron-directory-row {
    grid-template-columns: 1fr;
  }
}
</style>
