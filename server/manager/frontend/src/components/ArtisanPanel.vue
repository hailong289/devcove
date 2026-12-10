<script setup>
// Artisan command picker for a site's terminal: fills in arguments/options and hands the line back to run.
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import InputText from 'primevue/inputtext'
import { apiGet } from '../api'
import { useManager } from '../composables/useManager'
import { buildArtisanCommand } from '../lib/artisanCommand'

const props = defineProps({
  serverKey: { type: String, required: true },
})
const emit = defineEmits(['run'])
const { t } = useI18n()
const { translateApiError } = useManager()

const HISTORY_KEY = 'manager-artisan-history'
const commands = ref([])
const artisanLoading = ref(false)
const artisanError = ref('')
const filter = ref('')
const selectedName = ref('')
const args = ref({})
const opts = ref({})
const history = ref(loadHistory())

function loadHistory() {
  try {
    const all = JSON.parse(localStorage.getItem(HISTORY_KEY) || '{}')
    return all && typeof all === 'object' ? all : {}
  } catch (_) {
    return {}
  }
}

const siteHistory = computed(() => history.value[props.serverKey] || [])

function remember(cmd) {
  const list = [cmd, ...siteHistory.value.filter((entry) => entry !== cmd)].slice(0, 10)
  history.value = { ...history.value, [props.serverKey]: list }
  try {
    localStorage.setItem(HISTORY_KEY, JSON.stringify(history.value))
  } catch (_) {}
}

const filteredCommands = computed(() => {
  const q = filter.value.trim().toLowerCase()
  if (!q) return commands.value
  return commands.value.filter((cmd) => cmd.name.toLowerCase().includes(q) || cmd.description.toLowerCase().includes(q))
})
const selected = computed(() => commands.value.find((cmd) => cmd.name === selectedName.value) || null)
const preview = computed(() => (selected.value ? buildArtisanCommand(selected.value, args.value, opts.value) : ''))
const missingRequired = computed(() =>
  (selected.value?.arguments || []).some((arg) => arg.required && !String(args.value[arg.name] ?? '').trim()),
)

function selectCommand(name) {
  selectedName.value = name
  args.value = {}
  opts.value = {}
}

async function loadArtisan() {
  artisanLoading.value = true
  artisanError.value = ''
  try {
    commands.value = (await apiGet(`/api/sites/${props.serverKey}/artisan`)).commands || []
  } catch (err) {
    commands.value = []
    artisanError.value = translateApiError(err)
  } finally {
    artisanLoading.value = false
  }
}

function runArtisan(cmd = preview.value) {
  if (!cmd) return
  remember(cmd)
  emit('run', cmd)
}

onMounted(loadArtisan)
</script>

<template>
  <div class="terminal-artisan">
  <p v-if="artisanError" class="php-version-fail">{{ artisanError }}</p>
  <div v-else class="site-tools-artisan">
    <div class="site-tools-list">
      <InputText v-model="filter" type="search" size="small" :placeholder="t('site_tools.artisan_filter')" autocomplete="off" />
      <div v-if="siteHistory.length" class="site-tools-history">
        <small>{{ t('site_tools.artisan_recent') }}</small>
        <Button
          v-for="cmd in siteHistory"
          :key="cmd"
          type="button"
          class="terminal-quick-cmd"
          :label="cmd"
          :title="cmd"
          severity="secondary"
          outlined
          size="small"
          @click="runArtisan(cmd)"
        />
      </div>
      <p v-if="artisanLoading" class="muted">{{ t('action.working') }}</p>
      <ul v-else class="site-tools-commands">
        <li v-for="cmd in filteredCommands" :key="cmd.name">
          <button type="button" :class="{ 'is-active': cmd.name === selectedName }" @click="selectCommand(cmd.name)">
            <code>{{ cmd.name }}</code>
            <small>{{ cmd.description }}</small>
          </button>
        </li>
      </ul>
    </div>
    <form v-if="selected" class="site-tools-form" @submit.prevent="runArtisan()">
      <h3><code>{{ selected.name }}</code></h3>
      <p class="muted">{{ selected.description }}</p>
      <label v-for="arg in selected.arguments" :key="`a:${arg.name}`" class="site-tools-field">
        <span>{{ arg.name }}<span v-if="arg.required" aria-hidden="true"> *</span></span>
        <InputText v-model="args[arg.name]" size="small" :required="arg.required" autocomplete="off" />
        <small v-if="arg.description || arg.array">{{ arg.description }}{{ arg.array ? ` (${t('site_tools.artisan_array')})` : '' }}</small>
      </label>
      <template v-for="opt in selected.options" :key="`o:${opt.name}`">
        <label v-if="opt.accept_value" class="site-tools-field">
          <span>--{{ opt.name }}</span>
          <InputText v-model="opts[opt.name]" size="small" autocomplete="off" />
          <small v-if="opt.description">{{ opt.description }}</small>
        </label>
        <label v-else class="site-tools-flag">
          <Checkbox v-model="opts[opt.name]" binary />
          <span>--{{ opt.name }}</span>
          <small v-if="opt.description">{{ opt.description }}</small>
        </label>
      </template>
      <code class="site-tools-preview">{{ preview }}</code>
      <div>
        <Button type="submit" icon="pi pi-play" :label="t('site_tools.run_in_terminal')" size="small" :disabled="missingRequired" />
      </div>
    </form>
    <p v-else class="muted site-tools-form">{{ t('site_tools.artisan_pick') }}</p>
  </div>
  </div>
</template>
