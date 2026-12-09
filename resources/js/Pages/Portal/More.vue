<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppShell from '../../Components/Portal/AppShell.vue';
import PortalIcon from '../../Components/Portal/PortalIcon.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import { resolveClientRuntime } from '../../runtime/clientRuntime';
import type { PortalShell } from '../../types/portal';

const props = defineProps<{ portal: PortalShell; logoutUrl: string }>();
const { t } = usePortalLocale();
const showSpecialists = resolveClientRuntime() === 'telegram-mini-app';
const logoutForm = useForm({});
const logoutError = ref<string | null>(null);

function logout(): void {
    logoutError.value = null;
    logoutForm.post(props.logoutUrl, {
        preserveScroll: true,
        onError: () => {
            logoutError.value = t('more.logoutError');
        },
        onHttpException: () => {
            logoutError.value = t('more.logoutError');

            return false;
        },
        onNetworkError: () => {
            logoutError.value = t('more.logoutError');
        },
    });
}
</script>

<template>
  <AppShell
    :title="t('more.title')"
    :portal="props.portal"
    active="more"
  >
    <section class="portal-container portal-container--narrow portal-stack portal-stack--loose">
      <PortalPageHeader :title="t('more.title')" />

      <nav
        class="portal-list"
        :aria-label="t('more.title')"
      >
        <Link
          :href="props.portal.urls.bookings"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('bookings.title') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          v-if="showSpecialists"
          :href="props.portal.urls.specialists"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('specialists.title') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.profile"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.profile') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.medicalProfile"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('medical.title') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.finance"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.finance') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.giftCertificates"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.giftCertificates') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.referrals"
          class="portal-list__row"
          data-testid="more-partnership-link"
        >
          <strong class="portal-list__title">{{ props.portal.isPartner ? t('referrals.partnerTitle') : t('more.partnership') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.b2b"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.business') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.communities"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.communities') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
        <Link
          :href="props.portal.urls.feedback"
          class="portal-list__row"
        >
          <strong class="portal-list__title">{{ t('more.feedback') }}</strong>
          <PortalIcon
            name="arrow"
            class="portal-list__chevron"
          />
        </Link>
      </nav>

      <form
        class="portal-stack portal-stack--tight"
        @submit.prevent="logoutForm.processing ? undefined : logout()"
      >
        <button
          type="submit"
          class="portal-button portal-button--secondary self-start"
          :disabled="logoutForm.processing"
        >
          {{ logoutForm.processing ? t('more.loggingOut') : t('more.logout') }}
        </button>
        <p
          v-if="logoutError"
          class="portal-notice portal-notice--error"
          role="alert"
        >
          {{ logoutError }}
        </p>
      </form>
    </section>
  </AppShell>
</template>
