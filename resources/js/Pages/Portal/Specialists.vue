<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppShell from '../../Components/Portal/AppShell.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import type { PortalShell } from '../../types/portal';

type Specialist = {
    id: number;
    displayName: string;
    imageUrl: string | null;
    specialization: string | null;
    experienceLabel: string | null;
    qualification: string | null;
    city: string | null;
    detailsUrl: string;
};

const props = defineProps<{ portal: PortalShell; specialists: Specialist[] }>();
const { t } = usePortalLocale();

function initials(name: string): string {
    return name.trim().split(/\s+/).slice(0, 2).map((part) => part.slice(0, 1).toUpperCase()).join('') || '?';
}
</script>

<template>
  <AppShell :title="t('specialists.title')" :portal="props.portal" active="more">
    <section class="portal-container portal-container--narrow portal-stack portal-stack--loose">
      <PortalPageHeader
        :title="t('specialists.title')"
        :back-href="props.portal.urls.more"
        :back-label="t('common.back')"
      />
      <div v-if="props.specialists.length" class="portal-grid portal-grid--cards">
        <Link
          v-for="specialist in props.specialists"
          :key="specialist.id"
          :href="specialist.detailsUrl"
          class="portal-card portal-stack portal-stack--tight"
        >
          <div class="portal-specialist-choice__avatar">
            <img v-if="specialist.imageUrl" :src="specialist.imageUrl" :alt="specialist.displayName" class="portal-specialist-choice__image">
            <span v-else class="portal-specialist-choice__initials" aria-hidden="true">{{ initials(specialist.displayName) }}</span>
          </div>
          <strong>{{ specialist.displayName }}</strong>
          <span v-if="specialist.specialization" class="portal-card__summary">{{ specialist.specialization }}</span>
          <span v-if="specialist.experienceLabel || specialist.city" class="portal-card__summary">
            {{ [specialist.experienceLabel, specialist.city].filter(Boolean).join(' · ') }}
          </span>
        </Link>
      </div>
      <div v-else class="portal-empty-state">
        {{ t('specialists.empty') }}
      </div>
    </section>
  </AppShell>
</template>
