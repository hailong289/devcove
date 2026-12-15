<script setup>
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import { apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

// Hosts-only domains that nginx forwards to a URL (e.g. a Node dev server), managed in one list.
const { t } = useI18n()
const {
  busy,
  loading,
  domainEntries,
  openHostsDomainAdd,
  removeDomainEntry,
  isDomainDeleteHolding,
  applyBootstrap,
  showToast,
  translateApiError,
  siteUrl,
} = useManager()

const forwards = computed(() => domainEntries.value.filter((row) => row.source === 'hosts' && row.proxy_url))
// Hosts-only domains that do not forward yet: they can start forwarding without being added again.
const plainDomains = computed(() => domainEntries.value.filter((row) => row.source === 'hosts' && !row.proxy_url))

const editing = ref(null)
const urlDraft = ref('')
const urlError = ref('')
const saving = ref('')
const urlInput = ref(null)

function openEdit(row) {
  editing.value = row
  urlDraft.value = row.proxy_url || ''
  urlError.value = ''
  nextTick(() => urlInput.value?.$el?.focus())
}

async function saveUrl(row, url) {
  saving.value = row.domain_name
  urlError.value = ''
  try {
    const result = await apiSend('PUT', `/api/domains/extra/${encodeURIComponent(row.domain_name)}/proxy`, { proxy_url: url })
    if (result.bootstrap) applyBootstrap(result.bootstrap)
    showToast('success', t(result.message_key))
    editing.value = null
  } catch (error) {
    const field = error?.payload?.error?.fields?.proxy_url
    if (field) urlError.value = t(field.key)
    else showToast('failure', translateApiError(error))
  } finally {
    saving.value = ''
  }
}

function submitEdit() {
  if (!urlDraft.value.trim()) {
    urlError.value = t('domains.proxy_required')
    return
  }
  saveUrl(editing.value, urlDraft.value.trim())
}

async function stopForwarding(row) {
  if (!(await confirmDialog(t('domains.forward_stop_confirm', { domain: row.domain_name }), { acceptLabel: t('domains.forward_stop'), rejectLabel: t('action.cancel') }))) return
  saveUrl(row, '')
}
</script>

<template>
  <section class="panel domain-forwards">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('domains.forwards_title') }}</h2>
          <p>{{ t('domains.forwards_subtitle') }}</p>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            icon="pi pi-plus"
            :label="t('domains.forward_add')"
            :disabled="busy || loading"
            @click="openHostsDomainAdd({ forward: true })"
          />
        </div>
      </div>
    </div>

    <div class="panel-body">
      <p v-if="!forwards.length" class="empty">{{ t('domains.forwards_empty') }}</p>
      <DataTable v-else :value="forwards" data-key="key">
        <Column :header="t('domains.table.domain')">
          <template #body="{ data: row }">
            <a :href="siteUrl(row.domain_name, false)" target="_blank" rel="noreferrer">{{ row.domain_name }}</a>
          </template>
        </Column>
        <Column :header="t('domains.forward_url')">
          <template #body="{ data: row }">
            <code>{{ row.proxy_url }}</code>
          </template>
        </Column>
        <Column :header="t('domains.table.actions')">
          <template #body="{ data: row }">
            <div class="actions">
              <Button
                type="button"
                size="small"
                severity="secondary"
                outlined
                :label="t('domains.forward_edit')"
                :disabled="busy || !!saving"
                @click="openEdit(row)"
              />
              <Button
                type="button"
                size="small"
                severity="secondary"
                outlined
                :label="saving === row.domain_name ? t('action.working') : t('domains.forward_stop')"
                :loading="saving === row.domain_name"
                :disabled="busy || !!saving"
                :title="t('domains.forward_stop_hint')"
                @click="stopForwarding(row)"
              />
              <Button
                type="button"
                size="small"
                severity="danger"
                outlined
                :label="t('action.delete')"
                :loading="isDomainDeleteHolding(row.key)"
                :disabled="busy || !!saving || isDomainDeleteHolding(row.key)"
                :title="t('domains.delete_hosts_hint')"
                @click="removeDomainEntry(row)"
              />
            </div>
          </template>
        </Column>
      </DataTable>
      <p v-if="plainDomains.length" class="status-line">
        {{ t('domains.forward_existing_hint') }}
        <Button
          v-for="row in plainDomains"
          :key="row.key"
          type="button"
          size="small"
          severity="secondary"
          text
          :label="row.domain_name"
          :disabled="busy || !!saving"
          @click="openEdit(row)"
        />
      </p>
    </div>

    <Dialog
      :visible="!!editing"
      modal
      :header="t('domains.forward_edit_title', { domain: editing?.domain_name || '' })"
      :closable="!saving"
      :dismissable-mask="!saving"
      :style="{ width: 'min(520px, 100%)' }"
      @update:visible="(open) => { if (!open) editing = null }"
    >
      <form class="home-modal-form" @submit.prevent="submitEdit">
        <fieldset :disabled="!!saving" class="modal-fieldset">
          <label for="forward-url">{{ t('domains.forward_url') }}</label>
          <InputText
            id="forward-url"
            ref="urlInput"
            v-model="urlDraft"
            placeholder="http://localhost:3000"
            autocomplete="off"
            fluid
            @update:model-value="urlError = ''"
          />
          <small v-if="urlError" class="p-error">{{ urlError }}</small>
          <small v-else class="status-line">{{ t('domains.proxy_url_hint') }}</small>
        </fieldset>
        <div class="form-actions">
          <Button type="submit" :label="saving ? t('action.working') : t('domains.forward_save')" :loading="!!saving" :disabled="!!saving" />
          <Button type="button" severity="secondary" outlined :label="t('action.cancel')" :disabled="!!saving" @click="editing = null" />
        </div>
      </form>
    </Dialog>
  </section>
</template>
