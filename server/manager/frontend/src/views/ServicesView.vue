<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import Tag from 'primevue/tag'
import ActionMenu from '../components/ActionMenu.vue'
import PinButton from '../components/PinButton.vue'
import ServiceConnectionDialog from '../components/ServiceConnectionDialog.vue'
import { useManager } from '../composables/useManager'
import ContainerStatsBadge from '../components/ContainerStatsBadge.vue'
import { useContainerStats } from '../composables/useContainerStats'
import { usePinnedContainers } from '../composables/usePinnedContainers'
import {
  buildComposeMenuItems,
  buildInfraMenuItems,
  buildPinMenuItem,
} from '../lib/containerMenus'
import {
  getInfraDockerAddress,
  getServiceRowWebUrl,
  openInfraWeb,
} from '../lib/infraConnectionDetails'
import { infraServiceDescriptionKey } from '../lib/infraServiceDescriptions'

const router = useRouter()
const { t, te } = useI18n()
const mgr = useManager()
const {
  loading,
  data,
  stateLabel,
  infraServiceState,
  showInfraCreateHint,
  composeFileState,
  showComposeCreateHint,
} = mgr
const { isPinned, togglePin } = usePinnedContainers()

const connectionOpen = ref(false)
const connectionService = ref('')
const connectionLabel = ref('')

const targets = computed(() => data.infra_services?.targets || {})

function openConnectionDetails(service) {
  const target = targets.value[service]
  connectionService.value = service
  connectionLabel.value = target?.label || service
  connectionOpen.value = true
}

const menuCtx = computed(() => ({
  t,
  router,
  mgr,
  onDetails: openConnectionDetails,
}))

function pinKindId(row) {
  if (row.kind === 'compose') return { kind: 'compose', id: row.item.name }
  return { kind: 'infra', id: row.service }
}

const ACTION_ICONS = {
  create: 'pi pi-download',
  start: 'pi pi-play',
  stop: 'pi pi-stop',
  restart: 'pi pi-refresh',
  logs: 'pi pi-file',
  details: 'pi pi-sliders-h',
}

// Lifecycle + primary actions shown as card buttons for the current state; the rest stay in the menu.
function quickActionIds(row) {
  const state = rowState(row)
  const secondary = row.kind === 'infra' ? 'details' : 'logs'
  if (state === 'running') return ['stop', 'restart', secondary]
  if (state === 'stopped') return ['start', secondary]
  if (state === 'error') return row.kind === 'infra' ? ['create', 'logs', 'details'] : ['create', 'logs']
  if (state === 'not_created') return row.kind === 'infra' ? ['create', 'details'] : ['create']
  return row.kind === 'infra' ? ['details'] : []
}

function quickActions(row) {
  const ids = quickActionIds(row)
  const items = new Map(rowMenuItems(row).map((item) => [item.id, item]))
  return ids
    .map((id) => items.get(id))
    .filter((item) => item && item.hidden !== true && !(item.id === 'details' && item.disabled))
}

function menuItems(row) {
  const shown = new Set(quickActions(row).map((item) => item.id))
  if (canOpenWeb(row)) shown.add('open-web')
  return rowMenuItems(row).filter((item) => !shown.has(item.id))
}

function isPrimaryQuickAction(action) {
  return action.id === 'create' || action.id === 'start'
}

function isIconOnlyQuickAction(action, row) {
  if (action.id === 'restart') return true
  if (action.id === 'details' && canOpenWeb(row)) return true
  return false
}

function rowMenuItems(row) {
  const { kind, id } = pinKindId(row)
  const pinItem = buildPinMenuItem(kind, id, {
    t,
    pinned: isPinned(kind, id),
    toggle: togglePin,
  })
  const items =
    row.kind === 'infra'
      ? buildInfraMenuItems(row.service, menuCtx.value)
      : buildComposeMenuItems(row.item, menuCtx.value)
  return [...items, pinItem]
}

const serviceRows = computed(() => {
  const rows = Object.entries(targets.value).map(([service, target]) => ({
    kind: 'infra',
    key: `infra:${service}`,
    service,
    target,
    label: target.label,
    container: target.container,
    profile: target.profile,
    ports: target.ports,
  }))

  for (const item of data.infra_services?.compose_files || []) {
    if (item.runtime !== 'compose') continue
    const svc = item.compose_services?.[0]
    rows.push({
      kind: 'compose',
      key: `compose:${item.name}`,
      item,
      label: svc?.name || item.name.replace(/\.ya?ml$/i, ''),
      container: svc?.container || '—',
      profile: svc?.profile || '—',
      ports: item.name,
    })
  }

  return rows
})

const { stats: containerStats } = useContainerStats(computed(() => serviceRows.value.map((row) => row.container)))

function openComposeYaml() {
  router.push({ name: 'compose-yaml' })
}

function rowState(row) {
  if (row.kind === 'infra') return infraServiceState(row.service)
  return composeFileState(row.item)
}

function showCreateHint(row) {
  if (row.kind === 'infra') return showInfraCreateHint(row.service, row.target)
  return showComposeCreateHint(row.item)
}

function rowWebUrl(row) {
  return getServiceRowWebUrl(row)
}

function canOpenWeb(row) {
  return !!rowWebUrl(row) && rowState(row) === 'running'
}

function rowDescription(row) {
  const service = row.kind === 'infra' ? row.service : row.item?.service
  const key = infraServiceDescriptionKey(service)
  if (key && te(key)) return t(key)
  if (row.kind === 'compose' && te('services.desc.compose_custom')) {
    return t('services.desc.compose_custom')
  }
  return ''
}
</script>

<template>
  <section class="panel" data-tour="services-panel">
    <div class="panel-heading">
      <div class="controller-heading panel-heading-row">
        <div>
          <h2>{{ t('services.title') }}</h2>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            severity="secondary"
            outlined
            data-tour="services-compose-yaml"
            :label="t('services.manage_compose_yaml')"
            @click="openComposeYaml"
          />
        </div>
      </div>
    </div>

    <div class="panel-body">
      <div
        v-if="loading"
        class="resource-card-grid"
        aria-busy="true"
        aria-live="polite"
      >
        <div
          v-for="n in 6"
          :key="'svc-skel-' + n"
          class="resource-card resource-card-skeleton"
        >
          <div class="resource-card-head">
            <span class="skeleton-line skeleton-w2"></span>
            <span class="skeleton-line skeleton-tag"></span>
          </div>
          <div class="resource-card-meta">
            <span class="skeleton-line skeleton-w1"></span>
            <span class="skeleton-line skeleton-w0"></span>
          </div>
          <div class="resource-card-footer">
            <span class="skeleton-line skeleton-w0"></span>
          </div>
        </div>
      </div>

      <div
        v-else-if="serviceRows.length === 0"
        class="empty"
        data-tour="services-table"
      >
        {{ t('services.subtitle') }}
      </div>

      <div v-else class="resource-card-grid" data-tour="services-table">
        <article
          v-for="row in serviceRows"
          :key="row.key"
          class="resource-card"
          :data-state="rowState(row)"
        >
          <div class="resource-card-head">
            <div class="resource-card-title">
              <h3 :title="row.label">{{ row.label }}</h3>
              <Tag
                v-if="row.kind === 'compose'"
                :value="t('pin.kind_compose')"
                severity="secondary"
                rounded
              />
            </div>
            <span class="state-word" :class="`is-${rowState(row)}`">
              <span class="state-dot" aria-hidden="true" />{{ stateLabel(rowState(row)) }}
            </span>
          </div>

          <p v-if="rowDescription(row)" class="resource-card-desc">
            {{ rowDescription(row) }}
          </p>

          <dl class="resource-card-meta">
            <div>
              <dt>{{ t('services.container') }}</dt>
              <dd><code>{{ row.container }}</code></dd>
            </div>
            <div v-if="containerStats[row.container]">
              <dt>{{ t('services.resources') }}</dt>
              <dd><ContainerStatsBadge :stats="containerStats[row.container]" /></dd>
            </div>
            <div>
              <dt>{{ t('services.profile') }}</dt>
              <dd><code>{{ row.profile }}</code></dd>
            </div>
            <template v-if="row.kind === 'infra'">
              <div v-if="getInfraDockerAddress(row.service)">
                <dt>{{ t('services.from_php') }}</dt>
                <dd><code>{{ getInfraDockerAddress(row.service) }}</code></dd>
              </div>
              <div>
                <dt>{{ t('services.from_host') }}</dt>
                <dd class="service-host-ports">
                  <code v-for="port in Object.values(row.target.host_ports || {})" :key="port">127.0.0.1:{{ port }}</code>
                </dd>
              </div>
            </template>
            <div v-else>
              <dt>{{ t('pin.kind_compose') }}</dt>
              <dd>
                <code>{{ row.ports }}</code>
                <span v-if="!row.item.included" class="status-line warn">
                  · {{ t('services.compose_not_included') }}
                </span>
              </dd>
            </div>
          </dl>

          <p v-if="showCreateHint(row)" class="create-hint">
            {{ t('services.create_hint') }}
          </p>

          <div class="resource-card-footer service-card-footer">
            <div class="card-quick-actions">
              <Button
                v-if="canOpenWeb(row)"
                type="button"
                size="small"
                icon="pi pi-external-link"
                :label="t('services.open_web')"
                :title="rowWebUrl(row)"
                data-tour="service-open-web"
                @click="openInfraWeb(row.kind === 'infra' ? row.service : row.item?.service)"
              />
              <Button
                v-for="action in quickActions(row)"
                :key="action.id"
                type="button"
                size="small"
                :icon="ACTION_ICONS[action.id]"
                :severity="isPrimaryQuickAction(action) ? undefined : 'secondary'"
                :outlined="!isPrimaryQuickAction(action)"
                :label="isIconOnlyQuickAction(action, row) ? undefined : (action.loading ? t('action.working') : action.label)"
                :aria-label="action.label"
                :title="isIconOnlyQuickAction(action, row) ? action.label : undefined"
                :loading="action.loading"
                :disabled="action.disabled"
                @click="action.run()"
              />
            </div>
            <div class="row-actions">
              <PinButton
                :kind="pinKindId(row).kind"
                :id="pinKindId(row).id"
              />
              <ActionMenu :items="menuItems(row)" compact />
            </div>
          </div>
        </article>
      </div>
    </div>

    <ServiceConnectionDialog
      v-model:visible="connectionOpen"
      :service="connectionService"
      :label="connectionLabel"
    />
  </section>
</template>
