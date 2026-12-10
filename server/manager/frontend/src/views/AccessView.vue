<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputNumber from 'primevue/inputnumber'
import IpListInput from '../components/IpListInput.vue'
import WebServerSwitch from '../components/WebServerSwitch.vue'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'

const { t } = useI18n()
const { data, showToast, translateApiError } = useManager()

const loading = ref(true)
const saving = ref(false)
const saved = ref({ blocked_ips: [], apache_rate_limit: 0 })
const ipsDraft = ref([])
const rateDraft = ref(0)
const dirty = computed(
  () => ipsDraft.value.join('\n') !== saved.value.blocked_ips.join('\n') || (rateDraft.value || 0) !== saved.value.apache_rate_limit,
)
// Per-site settings, so this page also shows where the rest of the rules are.
const siteRules = computed(() =>
  Object.values(data.servers || {})
    .filter((server) => Number(server?.RATE_LIMIT) > 0 || server?.BLOCKED_IPS?.length)
    .map((server) => ({
      name: server.DOMAIN_NAME || server.APP_NAME,
      web: server.WEB_SERVER === 'apache' ? 'Apache' : 'Nginx',
      rate: Number(server.RATE_LIMIT) || 0,
      ips: server.BLOCKED_IPS || [],
    })),
)

function apply(access) {
  saved.value = access
  ipsDraft.value = [...access.blocked_ips]
  rateDraft.value = access.apache_rate_limit
}

async function load() {
  loading.value = true
  try {
    apply((await apiGet('/api/web-access')).access)
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

async function save() {
  saving.value = true
  try {
    const result = await apiSend('PUT', '/api/web-access', {
      blocked_ips: ipsDraft.value,
      apache_rate_limit: rateDraft.value || 0,
    })
    apply(result.access)
    showToast('success', t(result.message_key || 'access.saved'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="panel nginx-page access-page">
    <div class="panel-heading nginx-heading">
      <div>
        <WebServerSwitch />
        <h2>{{ t('access.title') }}</h2>
        <p>{{ t('access.subtitle') }}</p>
      </div>
    </div>

    <div class="panel-body access-body">
      <div v-if="loading">{{ t('loading') }}</div>
      <template v-else>
        <label for="access-ips"><strong>{{ t('access.blocked_ips') }}</strong></label>
        <IpListInput v-model="ipsDraft" input-id="access-ips" />
        <p class="create-hint">{{ t('access.blocked_ips_hint') }}</p>

        <label for="access-rate"><strong>{{ t('access.apache_rate_limit') }}</strong></label>
        <InputNumber
          v-model="rateDraft"
          input-id="access-rate"
          :min="0"
          :max="10000"
          :use-grouping="false"
          :suffix="` ${t('form.rate_limit_unit')}`"
        />
        <p class="create-hint">{{ t('access.apache_rate_limit_hint') }}</p>

        <div>
          <Button
            type="button"
            :label="saving ? t('action.working') : t('access.save')"
            :loading="saving"
            :disabled="saving || !dirty"
            @click="save"
          />
        </div>

        <h3>{{ t('access.site_rules') }}</h3>
        <p v-if="!siteRules.length" class="empty">{{ t('access.site_rules_empty') }}</p>
        <ul v-else class="apache-site-list">
          <li v-for="rule in siteRules" :key="rule.name">
            <strong>{{ rule.name }}</strong>
            <span>{{ rule.web }}</span>
            <span v-if="rule.rate">{{ rule.rate }} {{ t('form.rate_limit_unit') }}</span>
            <code v-if="rule.ips.length">{{ rule.ips.join(', ') }}</code>
          </li>
        </ul>
        <p class="create-hint">{{ t('access.site_rules_hint') }}</p>
      </template>
    </div>
  </section>
</template>
