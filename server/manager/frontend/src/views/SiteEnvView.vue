<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import MonacoEditor from '../components/MonacoEditor.vue'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { splitServerPath } from '../lib/frameworkPaths'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { data, loadBootstrap, bootstrapped, showToast, translateApiError, serverEntries } = useManager()

const serverKey = computed(() => String(route.params.serverKey || ''))
let loadedKey = ''

const siteOptions = computed(() =>
  serverEntries.value.filter(({ server }) => server.has_env).map(({ key, server }) => ({
    value: key,
    label: [server.DOMAIN_NAME || server.APP_NAME || key, server.CONTAINER_PHP_VERSION].filter(Boolean).join(' · '),
  })),
)

// Supervisor programs written by hand do not get the site's env file; show the line to add.
const supervisorEnvLine = computed(() => {
  const server = data.servers?.[serverKey.value]
  const name = server?.ENV_FILE || ''
  if (!name || name === '.env') return ''
  const { projectDir } = splitServerPath(server.SERVER_PATH || '')
  return projectDir ? `environment=APP_ENV_FILE="${projectDir}/${name}"` : ''
})

async function copySupervisorLine() {
  try {
    await navigator.clipboard.writeText(supervisorEnvLine.value)
    showToast('success', t('services.connection_copied'))
  } catch {
    showToast('error', t('services.connection_copy_failed'))
  }
}

function switchSite(key) {
  if (key && key !== serverKey.value) router.replace({ name: 'site-env', params: { serverKey: key } })
}

function runInTerminal(cmd) {
  router.push({ name: 'terminal', params: { serverKey: serverKey.value }, query: { run: cmd } })
}

// ---- .env* files ----
const ENV_NAME = /^\.env(\.[A-Za-z0-9_-]+)*$/
const envFiles = ref([])
const configCached = ref(false)
const envFile = ref(null)
const envDraft = ref('')
const envLoading = ref(false)
const envSaving = ref(false)
const envError = ref('')
const newEnvName = ref('')
const envDirty = computed(() => envFile.value !== null && envDraft.value !== envFile.value.content)
const newEnvValid = computed(() => ENV_NAME.test(newEnvName.value) && !envFiles.value.some((f) => f.name === newEnvName.value))

async function loadEnv(open = envFile.value?.name || '.env') {
  envLoading.value = true
  envError.value = ''
  try {
    const list = await apiGet(`/api/sites/${serverKey.value}/env`)
    envFiles.value = list.files || []
    configCached.value = !!list.config_cached
    const name = envFiles.value.some((f) => f.name === open) ? open : envFiles.value[0]?.name
    envFile.value = name ? await apiGet(`/api/sites/${serverKey.value}/env/${name}`) : null
    envDraft.value = envFile.value?.content || ''
  } catch (err) {
    envFile.value = null
    envError.value = translateApiError(err)
  } finally {
    envLoading.value = false
  }
}

async function openEnv(name) {
  if (name === envFile.value?.name) return
  if (envDirty.value && !(await confirmDialog(t('site_tools.env_discard'), { acceptLabel: t('action.ok'), rejectLabel: t('action.cancel') }))) return
  await loadEnv(name)
}

async function writeEnv(name, content, hash) {
  envSaving.value = true
  try {
    envFile.value = await apiSend('PUT', `/api/sites/${serverKey.value}/env/${name}`, { content, hash })
    envDraft.value = envFile.value.content
    showToast('success', t('site_tools.env_saved', { file: name }))
    return true
  } catch (err) {
    showToast('failure', translateApiError(err))
    return false
  } finally {
    envSaving.value = false
  }
}

const saveEnv = () => writeEnv(envFile.value.name, envDraft.value, envFile.value.hash)

// A new file starts as a copy of the one on screen (.env from .env.example, .env.testing from .env).
async function createEnv() {
  const name = newEnvName.value
  if (!newEnvValid.value || !(await writeEnv(name, envDraft.value, ''))) return
  newEnvName.value = ''
  await loadEnv(name)
}


watch(
  [serverKey, () => bootstrapped.value],
  async () => {
    if (!bootstrapped.value) {
      await loadBootstrap()
      return
    }
    if (!data.servers?.[serverKey.value]) {
      showToast('failure', t('terminal.server_not_found'))
      router.replace({ name: 'home' })
      return
    }
    if (loadedKey === serverKey.value) return
    loadedKey = serverKey.value
    await loadEnv('.env')
  },
  { immediate: true },
)
</script>

<template>
  <section class="panel site-env">
    <div class="panel-heading nginx-heading">
      <div class="php-detail-heading terminal-heading">
        <Button
          type="button"
          class="icon-back"
          icon="pi pi-arrow-left"
          severity="secondary"
          text
          rounded
          :aria-label="t('terminal.back')"
          :title="t('terminal.back')"
          @click="router.push({ name: 'home' })"
        />
        <h2>{{ t('site_tools.title') }}</h2>
        <Select
          :model-value="serverKey"
          :options="siteOptions"
          option-label="label"
          option-value="value"
          size="small"
          class="terminal-site-select"
          :aria-label="t('terminal.site')"
          @update:model-value="switchSite"
        />
      </div>
    </div>

    <div class="panel-body">
      <p v-if="envError" class="php-version-fail">{{ envError }}</p>
      <template v-else>
        <div class="site-tools-toolbar">
          <Select
            :model-value="envFile?.name"
            :options="envFiles"
            option-label="name"
            option-value="name"
            size="small"
            class="site-tools-select"
            :placeholder="t('site_tools.env_none')"
            :aria-label="t('site_tools.env_file')"
            :disabled="envLoading || envSaving"
            @update:model-value="openEnv"
          />
          <Tag v-if="envDirty" :value="t('nginx.template_dirty')" severity="secondary" rounded />
          <span class="site-tools-spacer" />
          <Button type="button" icon="pi pi-refresh" :label="t('nginx.refresh')" size="small" severity="secondary" text :disabled="envLoading || envSaving" @click="loadEnv()" />
          <Button type="button" icon="pi pi-save" :label="t('form.save')" size="small" :loading="envSaving" :disabled="!envDirty" @click="saveEnv" />
        </div>
        <form class="site-tools-toolbar" @submit.prevent="createEnv">
          <InputText v-model="newEnvName" size="small" placeholder=".env.testing" :aria-label="t('site_tools.env_new')" autocomplete="off" />
          <Button
            type="submit"
            icon="pi pi-plus"
            :label="envFile ? t('site_tools.env_create_copy', { file: envFile.name }) : t('site_tools.env_create')"
            size="small"
            outlined
            :disabled="!newEnvValid || envSaving"
          />
        </form>
        <p v-if="configCached" class="create-hint">
          {{ t('site_tools.env_config_cached') }}
          <Button type="button" :label="'php artisan config:clear'" size="small" link @click="runInTerminal('php artisan config:clear')" />
        </p>
        <p v-if="supervisorEnvLine" class="create-hint">
          {{ t('site_tools.env_supervisor_hint') }}
          <code>{{ supervisorEnvLine }}</code>
          <Button type="button" icon="pi pi-copy" size="small" text rounded :aria-label="t('services.connection_copy')" :title="t('services.connection_copy')" @click="copySupervisorLine" />
        </p>
        <MonacoEditor v-if="envFile" v-model="envDraft" language="ini" min-height="460px" :read-only="envLoading || envSaving" />
        <p v-else-if="!envLoading" class="muted">{{ t('site_tools.env_empty') }}</p>
      </template>
    </div>
  </section>
</template>
