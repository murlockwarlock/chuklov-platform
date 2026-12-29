<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import AppShell from '../../Components/Portal/AppShell.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import type { PortalShell } from '../../types/portal';

const props = defineProps<{
    portal: PortalShell;
    needsManualSource: boolean;
    sources: string[];
}>();

const { t } = usePortalLocale();
const form = useForm<{ source: string; source_detail: string }>({ source: '', source_detail: '' });

const labels: Record<string, string> = {
    friend: 'attribution.friend',
    referral: 'attribution.referral',
    social: 'attribution.social',
    telegram_channel: 'attribution.telegramChannel',
    instagram: 'attribution.instagram',
    search: 'attribution.search',
    partner: 'attribution.partner',
    website: 'attribution.website',
    other: 'attribution.other',
};

function submit(): void {
    if (! ['friend', 'referral', 'other'].includes(form.source)) form.source_detail = '';
    form.post(props.portal.urls.attribution, { preserveScroll: true });
}
</script>

<template>
  <AppShell
    :title="t('attribution.title')"
    :portal="props.portal"
    active="more"
  >
    <section class="portal-container portal-container--narrow portal-stack portal-stack--loose">
      <PortalPageHeader
        :title="t('attribution.title')"
        :description="t('attribution.description')"
        :back-href="props.portal.urls.more"
        :back-label="t('common.back')"
      />

      <section
        v-if="props.needsManualSource"
        class="portal-panel portal-stack"
      >
        <form
          class="portal-stack"
          @submit.prevent="submit"
        >
          <label class="portal-field">
            <span class="portal-label">{{ t('attribution.source') }}</span>
            <select
              v-model="form.source"
              class="portal-input portal-select"
              required
              :aria-invalid="Boolean(form.errors.source)"
            >
              <option
                value=""
                disabled
              >{{ t('attribution.choose') }}</option>
              <option
                v-for="source in props.sources"
                :key="source"
                :value="source"
              >{{ t(labels[source] ?? 'attribution.other') }}</option>
            </select>
            <span
              v-if="form.errors.source"
              class="portal-copy text-[var(--portal-color-danger)]"
            >{{ form.errors.source }}</span>
          </label>
          <label
            v-if="['friend', 'referral', 'other'].includes(form.source)"
            class="portal-field"
          >
            <span class="portal-label">{{ t(form.source === 'referral' ? 'attribution.referralDetail' : 'attribution.detail') }}</span>
            <textarea
              v-model="form.source_detail"
              class="portal-input"
              rows="3"
              maxlength="500"
              :placeholder="t('attribution.detailHint')"
              :aria-invalid="Boolean(form.errors.source_detail)"
            />
            <span
              v-if="form.errors.source_detail"
              class="portal-copy text-[var(--portal-color-danger)]"
            >{{ form.errors.source_detail }}</span>
          </label>
          <button
            type="submit"
            class="portal-button portal-button--primary self-start"
            :disabled="form.processing"
          >
            {{ form.processing ? t('attribution.saving') : t('attribution.save') }}
          </button>
        </form>
      </section>
    </section>
  </AppShell>
</template>
