<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import ActionMenu from '../components/ActionMenu.vue'
import PinButton from '../components/PinButton.vue'
import { useManager } from '../composables/useManager'
import ContainerStatsBadge from '../components/ContainerStatsBadge.vue'
import { useContainerStats } from '../composables/useContainerStats'
import { usePinnedContainers } from '../composables/usePinnedContainers'
import { buildPhpMenuItems, buildPinMenuItem } from '../lib/containerMenus'

const router = useRouter()
const { t } = useI18n()
const mgr = useManager()
const {
  loading,
  data,
  stateLabel,
  phpServiceState,
  phpAction,
  phpActionEnabled,
  isPending,
  showCreateHint,
  busy,
} = mgr
const { isPinned, togglePin } = usePinnedContainers()

const menuCtx = computed(() => ({ t, router, mgr }))

const ACTION_ICONS = {
  create: 'pi pi-download',
  start: 'pi pi-play',
  stop: 'pi pi-stop',
  restart: 'pi pi-refresh',
  logs: 'pi pi-file',
  details: 'pi pi-sliders-h',
}

function quickActionIds(service) {
  const state = phpServiceState(service)
  if (state === 'running') return ['stop', 'restart', 'details']
  if (state === 'stopped') return ['start', 'details']
  if (state === 'error') return ['create', 'logs', 'details']
  if (state === 'not_created') return ['create', 'details']
  return ['details']
}

function allPhpMenuItems(service) {
  const pinItem = buildPinMenuItem('php', service, {
    t,
    pinned: isPinned('php', service),
    toggle: togglePin,
  })
  return [...buildPhpMenuItems(service, menuCtx.value), pinItem]
}

function quickActions(service) {
  const ids = quickActionIds(service)
  const items = new Map(allPhpMenuItems(service).map((item) => [item.id, item]))
  return ids
    .map((id) => items.get(id))
    .filter((item) => item && item.hidden !== true)
}

function phpMenuItems(service) {
  const ids = new Set(quickActionIds(service))
  return allPhpMenuItems(service).filter((item) => !ids.has(item.id))
}

function isPrimaryQuickAction(action) {
  return action.id === 'create' || action.id === 'start'
}

function isIconOnlyQuickAction(action) {
  return action.id === 'restart'
}

const phpRows = computed(() => {
  const servers = Object.values(data.servers || {})
  return Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => ({
    service,
    target,
    sites: servers
      .filter((server) => server?.CONTAINER_PHP_VERSION === target.container)
      .map((server) => server.DOMAIN_NAME || server.APP_NAME),
  }))
})

const { stats: containerStats } = useContainerStats(computed(() => phpRows.value.map((row) => row.target.container)))
</script>

<template>
  <section class="panel" data-tour="php-panel">
    <div class="panel-heading">
      <div class="controller-heading panel-heading-row">
        <div>
          <h2>{{ t('php_controller.title') }}</h2>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            severity="secondary"
            outlined
            :label="t('composer.title')"
            :disabled="busy || loading"
            @click="router.push({ name: 'php-composer' })"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            data-tour="php-compose-yaml"
            :label="t('php_controller.manage_yaml')"
            :disabled="busy || loading"
            @click="router.push({ name: 'php-compose-yaml' })"
          />
          <Button
            type="button"
            data-tour="php-add"
            :label="t('php_controller.add_version')"
            :disabled="busy || loading"
            @click="router.push({ name: 'php-version-catalog' })"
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
          :key="'php-skel-' + n"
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
        v-else-if="phpRows.length === 0"
        class="empty"
        data-tour="php-table"
      >
        {{ t('php_controller.subtitle') }}
      </div>

      <div v-else class="resource-card-grid" data-tour="php-table">
        <article
          v-for="row in phpRows"
          :key="row.service"
          class="resource-card"
          :data-state="phpServiceState(row.service)"
        >
          <div class="resource-card-head">
            <div class="resource-card-title">
              <h3 :title="row.target.label">{{ row.target.label }}</h3>
            </div>
            <span class="state-word" :class="`is-${phpServiceState(row.service)}`">
              <span class="state-dot" aria-hidden="true" />{{ stateLabel(phpServiceState(row.service)) }}
            </span>
          </div>

          <dl class="resource-card-meta">
            <div>
              <dt>{{ t('php_controller.container') }}</dt>
              <dd><code>{{ row.target.container }}</code></dd>
            </div>
            <div v-if="containerStats[row.target.container]">
              <dt>{{ t('services.resources') }}</dt>
              <dd><ContainerStatsBadge :stats="containerStats[row.target.container]" /></dd>
            </div>
            <div>
              <dt>{{ t('php_controller.sites') }}</dt>
              <dd v-if="row.sites.length" class="php-version-sites">
                <code v-for="site in row.sites" :key="site">{{ site }}</code>
              </dd>
              <dd v-else class="php-version-no-sites">{{ t('php_controller.no_sites') }}</dd>
            </div>
            <div>
              <dt>{{ t('php_controller.profile') }}</dt>
              <dd>
                <code>{{ row.target.profile || t('php_controller.default_profile') }}</code>
              </dd>
            </div>
          </dl>

          <p
            v-if="row.sites.length && ['not_created', 'stopped', 'error'].includes(phpServiceState(row.service))"
            class="php-version-fail"
          >
            {{ t('php_controller.sites_fail') }}
          </p>

          <p
            v-if="showCreateHint(row.service, row.target)"
            class="create-hint"
          >
            {{ t('php_controller.create_hint') }}
          </p>

          <p
            v-if="data.php_controllers.statuses[row.service]?.config_outdated && phpServiceState(row.service) !== 'busy'"
            class="create-hint"
          >
            {{ t('php_controller.config_outdated') }}
            <Button
              type="button"
              :label="t('services.recreate')"
              size="small"
              link
              :disabled="!phpActionEnabled(row.service, 'recreate')"
              :loading="isPending('php', { service: row.service, action: 'recreate' })"
              @click="phpAction(row.service, 'recreate')"
            />
          </p>

          <p
            v-else-if="data.php_controllers.statuses[row.service]?.image_outdated && phpServiceState(row.service) !== 'busy'"
            class="create-hint"
          >
            {{ t('php_controller.image_outdated') }}
            <Button
              type="button"
              :label="t('services.recreate')"
              size="small"
              link
              :disabled="!phpActionEnabled(row.service, 'recreate')"
              :loading="isPending('php', { service: row.service, action: 'recreate' })"
              @click="phpAction(row.service, 'recreate')"
            />
          </p>

          <div class="resource-card-footer service-card-footer php-version-card-footer">
            <div class="card-quick-actions">
              <Button
                v-for="action in quickActions(row.service)"
                :key="action.id"
                type="button"
                size="small"
                :icon="ACTION_ICONS[action.id]"
                :severity="isPrimaryQuickAction(action) ? undefined : 'secondary'"
                :outlined="!isPrimaryQuickAction(action)"
                :label="isIconOnlyQuickAction(action) ? undefined : (action.loading ? t('action.working') : action.label)"
                :aria-label="action.label"
                :title="isIconOnlyQuickAction(action) ? action.label : undefined"
                :loading="action.loading"
                :disabled="action.disabled"
                @click="action.run()"
              />
            </div>
            <div class="row-actions">
              <PinButton kind="php" :id="row.service" />
              <ActionMenu :items="phpMenuItems(row.service)" compact />
            </div>
          </div>
        </article>
      </div>
    </div>
  </section>
</template>
