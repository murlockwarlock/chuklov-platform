<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppShell from '../../Components/Portal/AppShell.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import type { PortalShell } from '../../types/portal';

type DisplayMoney = { amountMinor: number; currency: string; conversionAvailable: boolean };

type MoneyAmount = {
    currency: string;
    display?: DisplayMoney;
    amountMinor: number;
};

type PartnerStats = {
    visits: number;
    registrations: number;
    paidClients: number;
    visitToRegistrationRate: number | null;
    registrationToPaidClientRate: number | null;
    rewardEarned: MoneyAmount[];
};

type Registration = {
    name: string;
    registeredAt: string | null;
    financeEvidenceRecorded: boolean;
    financeEvidenceAt: string | null;
    paidClient: boolean;
    linkName: string;
    channel: string;
};

type CampaignLink = {
    name: string;
    channel: string;
    createdAt: string | null;
    shareUrl: string;
    visits: number;
    registrations: number;
    paidClients: number;
    rewards: MoneyAmount[];
};

type RewardBalance = {
    currency: string;
    earnedMinor: number;
    accruedMinor: number;
    availableMinor: number;
    pendingPayoutMinor: number;
    paidOutMinor: number;
    redeemedMinor?: number;
    restoredMinor?: number;
    display?: Partial<Record<'availableMinor' | 'redeemedMinor' | 'restoredMinor', DisplayMoney>>;
};

type RewardHistoryEntry = {
    typeLabel: string;
    isReversal: boolean;
    amountMinor: number;
    currency: string;
    clientName: string | null;
    reason: string | null;
    comment: string | null;
    occurredAt: string | null;
    display?: DisplayMoney;
};

type Payout = {
    amountMinor: number;
    currency: string;
    requestedAt: string | null;
    statusLabel: string;
    rejectionReason: string | null;
    canCancel: boolean;
    cancelUrl: string;
};

type PayoutFeedback = {
    message: string;
    amount: string;
    currency: string | null;
    status: string;
    requested_at: string | null;
};

type PortalPageProps = {
    flash?: {
        payout?: PayoutFeedback | null;
    };
};

type PartnerSection = 'links' | 'payouts' | 'history';

const props = defineProps<{
    portal: PortalShell;
    referrals: {
        isPartner: boolean;
        status: string | null;
        activatedAt: string | null;
        link: string;
        createLinkUrl?: string | null;
        stats: PartnerStats;
        links: CampaignLink[];
        referredClientsCount: number;
        registrations: Registration[];
        rewards: {
            balances: RewardBalance[];
            history: RewardHistoryEntry[];
            payouts: Payout[];
            requestUrl: string | null;
        };
    };
}>();

const { t, locale, formatDateTime } = usePortalLocale();
const page = usePage<PortalPageProps>();
const copiedUrl = ref<string | null>(null);
const copyErrorUrl = ref<string | null>(null);
const sharedUrl = ref<string | null>(null);
const payoutFeedback = ref<PayoutFeedback | null>(null);
const activeSection = ref<PartnerSection>('links');
const linkForm = useForm<{ name: string; channel: string }>({ name: '', channel: 'telegram' });
const payoutForm = useForm<{ amount: string; currency: string; idempotency_key: string }>({
    amount: '',
    currency: props.referrals.rewards.balances.find((balance) => balance.availableMinor > 0)?.currency
        ?? props.referrals.rewards.balances[0]?.currency
        ?? '',
    idempotency_key: createIdempotencyKey('referral-payout'),
});

const requestableBalances = computed(() => props.referrals.rewards.balances.filter((balance) => balance.availableMinor > 0));
const canManagePartner = computed(() => props.referrals.status === 'active');
const payoutError = computed(() => {
    const errors = payoutForm.errors as Record<string, string | undefined>;

    return errors.payout
        ?? errors.idempotency_conflict
        ?? errors.amount
        ?? errors.currency
        ?? errors.idempotency_key
        ?? errors.partner
        ?? null;
});
const channelOptions = computed(() => [
    { value: 'telegram', label: t('referrals.channelTelegram') },
    { value: 'instagram', label: t('referrals.channelInstagram') },
    { value: 'youtube', label: t('referrals.channelYouTube') },
    { value: 'whatsapp', label: t('referrals.channelWhatsApp') },
    { value: 'website', label: t('referrals.channelWebsite') },
    { value: 'other', label: t('referrals.channelOther') },
]);

watch(() => page.props.flash?.payout ?? null, (feedback) => {
    if (feedback !== null) {
        payoutFeedback.value = feedback;
    }
}, { immediate: true });

const pollingStartedAt = Date.now();
let pollingTimer: number | null = null;
let pollingInFlight = false;
let pollingMounted = false;

function scheduleRefresh(): void {
    if (!pollingMounted
        || !canManagePartner.value
        || pollingTimer !== null
        || Date.now() - pollingStartedAt >= 120000) {
        return;
    }

    pollingTimer = window.setTimeout(() => {
        pollingTimer = null;
        refreshReferralData();
    }, 5000);
}

function refreshReferralData(): void {
    if (!pollingMounted
        || !canManagePartner.value
        || pollingInFlight
        || Date.now() - pollingStartedAt >= 120000) {
        return;
    }

    pollingInFlight = true;
    router.reload({
        only: ['referrals', 'portal'],
        onFinish: () => {
            pollingInFlight = false;
            scheduleRefresh();
        },
    });
}

onMounted(() => {
    pollingMounted = true;
    scheduleRefresh();
});
onBeforeUnmount(() => {
    if (pollingTimer !== null) {
        window.clearTimeout(pollingTimer);
        pollingTimer = null;
    }
    pollingMounted = false;
});

watch(() => props.referrals.isPartner, (isPartner) => {
    if (isPartner) {
        scheduleRefresh();
    }
});

function createIdempotencyKey(prefix: string): string {
    return `${prefix}-${globalThis.crypto?.randomUUID?.() ?? Math.random().toString(36).slice(2)}`;
}

function formatMoney(minor: number, currency: string): string {
    const digits = currency === 'JPY' ? 0 : 2;

    return new Intl.NumberFormat(locale.value, {
        style: 'currency',
        currency,
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(minor / (10 ** digits));
}

function formatMoneyList(items: MoneyAmount[]): string {
    return items.length === 0 ? '—' : items.map((item) => formatMoney(item.display?.amountMinor ?? item.amountMinor, item.display?.currency ?? item.currency)).join(' · ');
}

function channelLabel(channel: string): string {
    return channelOptions.value.find((option) => option.value === channel)?.label ?? channel;
}

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return formatDateTime(value);
}

async function copyUrl(url: string): Promise<void> {
    copiedUrl.value = null;
    copyErrorUrl.value = null;
    sharedUrl.value = null;

    try {
        let copied = false;

        if (navigator.clipboard?.writeText) {
            try {
                await navigator.clipboard.writeText(url);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            const field = document.createElement('textarea');
            field.value = url;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            const copied = document.execCommand('copy');
            field.remove();

            if (!copied) {
                throw new Error('copy_failed');
            }
        }

        copiedUrl.value = url;
        window.setTimeout(() => {
            if (copiedUrl.value === url) {
                copiedUrl.value = null;
            }
        }, 1800);
    } catch {
        copiedUrl.value = null;
        copyErrorUrl.value = url;
    }
}

async function shareLink(link: { name: string; shareUrl: string }): Promise<void> {
    copyErrorUrl.value = null;

    if (navigator.share) {
        try {
            await navigator.share({ title: link.name, url: link.shareUrl });
            sharedUrl.value = link.shareUrl;
            copyErrorUrl.value = null;
            window.setTimeout(() => {
                if (sharedUrl.value === link.shareUrl) {
                    sharedUrl.value = null;
                }
            }, 1800);

            return;
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }
        }
    }

    await copyUrl(link.shareUrl);
}

function createLink(): void {
    if (!props.referrals.createLinkUrl) {
        return;
    }

    linkForm.post(props.referrals.createLinkUrl, {
        preserveScroll: true,
        onSuccess: () => linkForm.reset('name'),
    });
}

function submitPayout(): void {
    if (!props.referrals.rewards.requestUrl) {
        return;
    }

    payoutFeedback.value = null;
    payoutForm.post(props.referrals.rewards.requestUrl, {
        preserveScroll: true,
        onSuccess: () => {
            payoutForm.reset('amount');
            payoutForm.idempotency_key = createIdempotencyKey('referral-payout');
        },
    });
}

function cancelPayout(payout: Payout): void {
    router.post(payout.cancelUrl, { idempotency_key: createIdempotencyKey('referral-payout-cancel') }, { preserveScroll: true });
}
</script>

<template>
  <AppShell
    :title="props.referrals.isPartner ? t('referrals.partnerTitle') : t('referrals.title')"
    :portal="props.portal"
    active="more"
  >
    <section class="portal-container portal-container--wide portal-stack portal-stack--loose">
      <PortalPageHeader
        :title="props.referrals.isPartner ? t('referrals.partnerTitle') : t('referrals.title')"
        :description="props.referrals.isPartner
          ? (canManagePartner ? null : t('referrals.partnerInactiveDescription'))
          : t('referrals.ordinaryDescription')"
        :back-href="props.portal.urls.more"
        :back-label="t('common.back')"
      />

      <template v-if="!props.referrals.isPartner">
        <section
          class="portal-panel portal-stack portal-stack--tight"
          data-testid="ordinary-referral"
        >
          <div class="portal-section-heading">
            <h2 class="portal-heading portal-heading--card">
              {{ t('referrals.inviteTitle') }}
            </h2>
          </div>
          <p class="portal-copy">
            {{ t('referrals.inviteDescription') }}
          </p>
          <div class="portal-stack portal-stack--tight min-w-0">
            <span class="portal-label">{{ t('referrals.linkLabel') }}</span>
            <code class="block max-w-full break-all rounded-[var(--portal-radius-md)] bg-[var(--portal-color-surface-muted)] p-3 text-sm">{{ props.referrals.link }}</code>
            <div class="flex min-w-0 flex-wrap gap-2">
              <button
                type="button"
                class="portal-button portal-button--secondary max-w-full whitespace-normal break-words"
                data-testid="ordinary-referral-copy"
                @click="copyUrl(props.referrals.link)"
              >
                {{ copiedUrl === props.referrals.link ? t('referrals.copied') : t('referrals.copy') }}
              </button>
              <button
                type="button"
                class="portal-button portal-button--secondary max-w-full whitespace-normal break-words"
                data-testid="ordinary-referral-share"
                @click="shareLink({ name: t('referrals.inviteTitle'), shareUrl: props.referrals.link })"
              >
                {{ sharedUrl === props.referrals.link ? t('referrals.shared') : t('referrals.sharePersonal') }}
              </button>
            </div>
            <p
              v-if="copyErrorUrl === props.referrals.link"
              class="portal-copy text-[var(--portal-color-danger)]"
              role="alert"
              aria-live="assertive"
            >
              {{ t('referrals.copyFailed') }}
            </p>
          </div>
        </section>

        <section
          class="portal-panel portal-stack portal-stack--tight"
          data-testid="ordinary-referral-bonuses"
        >
          <div class="portal-section-heading">
            <h2 class="portal-heading portal-heading--card">
              {{ t('referrals.bonusTitle') }}
            </h2>
          </div>
          <p class="portal-copy">
            {{ t('referrals.bonusDescription') }}
          </p>
          <div
            v-if="props.referrals.rewards.balances.length"
            class="portal-reward-list"
          >
            <article
              v-for="balance in props.referrals.rewards.balances"
              :key="balance.currency"
              class="portal-reward"
            >
              <strong>{{ balance.display?.availableMinor?.currency ?? balance.currency }}</strong>
              <dl class="portal-reward__rows">
                <div><dt>{{ t('referrals.bonusAvailable') }}</dt><dd>{{ formatMoney(balance.display?.availableMinor?.amountMinor ?? balance.availableMinor, balance.display?.availableMinor?.currency ?? balance.currency) }}</dd></div>
                <div><dt>{{ t('referrals.bonusSpent') }}</dt><dd>{{ formatMoney(balance.display?.redeemedMinor?.amountMinor ?? balance.redeemedMinor ?? 0, balance.display?.redeemedMinor?.currency ?? balance.currency) }}</dd></div>
                <div><dt>{{ t('referrals.bonusRestored') }}</dt><dd>{{ formatMoney(balance.display?.restoredMinor?.amountMinor ?? balance.restoredMinor ?? 0, balance.display?.restoredMinor?.currency ?? balance.currency) }}</dd></div>
              </dl>
              <p
                v-if="balance.display?.availableMinor?.conversionAvailable === false"
                class="portal-copy portal-copy--small"
              >
                {{ t('bonus.currencyUnavailable') }}
              </p>
            </article>
          </div>
          <p
            v-else
            class="portal-copy"
          >
            {{ t('referrals.noBonus') }}
          </p>
        </section>

        <section
          v-if="props.referrals.rewards.history.length"
          class="portal-panel portal-stack portal-stack--tight"
          data-testid="ordinary-referral-history"
        >
          <h2 class="portal-heading portal-heading--card">
            {{ t('referrals.rewardHistory') }}
          </h2>
          <ul class="portal-list divide-y divide-[var(--portal-color-border)]">
            <li
              v-for="(entry, index) in props.referrals.rewards.history"
              :key="(entry.occurredAt ?? '') + entry.amountMinor + index"
              class="flex min-w-0 items-start justify-between gap-3 py-3"
            >
              <div class="min-w-0">
                <p class="break-words font-medium">
                  {{ entry.typeLabel }}
                </p>
                <p class="portal-copy portal-copy--small">
                  {{ formatDate(entry.occurredAt) }}
                </p>
              </div>
              <strong :class="entry.isReversal ? 'text-[var(--portal-color-danger)]' : 'text-[var(--portal-color-ink)]'">
                {{ entry.isReversal ? '−' : '+' }}{{ formatMoney(entry.display?.amountMinor ?? entry.amountMinor, entry.display?.currency ?? entry.currency) }}
              </strong>
            </li>
          </ul>
        </section>
      </template>

      <template v-else>
        <p
          v-if="!canManagePartner"
          class="portal-panel portal-copy"
          data-testid="partner-inactive"
        >
          {{ t('referrals.partnerInactiveDescription') }}
        </p>
        <section
          class="portal-panel portal-stack portal-stack--tight"
          data-testid="partner-summary"
        >
          <div class="portal-referral-results">
            <div class="portal-referral-result">
              <strong>{{ props.referrals.stats.visits }}</strong>
              <span>{{ t('referrals.visits') }}</span>
            </div>
            <div class="portal-referral-result">
              <strong>{{ props.referrals.stats.registrations }}</strong>
              <span>{{ t('referrals.registrations') }}</span>
            </div>
            <div class="portal-referral-result">
              <strong>{{ props.referrals.stats.paidClients }}</strong>
              <span>{{ t('referrals.paidClients') }}</span>
            </div>
          </div>
          <div class="portal-stack portal-stack--tight">
            <div class="portal-section-heading">
              <h2 class="portal-heading portal-heading--card">
                {{ t('referrals.rewardsTitle') }}
              </h2>
              <span class="portal-copy portal-copy--small">{{ formatMoneyList(props.referrals.stats.rewardEarned) }}</span>
            </div>
            <div
              v-if="props.referrals.rewards.balances.length"
              class="portal-reward-list"
            >
              <article
                v-for="balance in props.referrals.rewards.balances"
                :key="balance.currency"
                class="portal-reward"
                :data-testid="`partner-balance-${balance.currency}`"
              >
                <strong>{{ balance.currency }}</strong>
                <dl class="portal-reward__rows">
                  <div><dt>{{ t('referrals.earned') }}</dt><dd>{{ formatMoney(balance.accruedMinor, balance.currency) }}</dd></div>
                  <div><dt>{{ t('referrals.available') }}</dt><dd>{{ formatMoney(balance.availableMinor, balance.currency) }}</dd></div>
                  <div><dt>{{ t('referrals.pendingPayout') }}</dt><dd>{{ formatMoney(balance.pendingPayoutMinor, balance.currency) }}</dd></div>
                  <div><dt>{{ t('referrals.paidOut') }}</dt><dd>{{ formatMoney(balance.paidOutMinor, balance.currency) }}</dd></div>
                </dl>
              </article>
            </div>
            <p
              v-else
              class="portal-copy"
            >
              {{ t('referrals.noRewards') }}
            </p>
          </div>
        </section>

        <nav
          class="portal-segmented"
          :aria-label="t('referrals.partnerTitle')"
          data-testid="partner-sections"
        >
          <button
            type="button"
            class="portal-segmented__button"
            :class="{ 'portal-segmented__button--active': activeSection === 'links' }"
            @click="activeSection = 'links'"
          >
            {{ t('referrals.linksTitle') }}
          </button>
          <button
            type="button"
            class="portal-segmented__button"
            :class="{ 'portal-segmented__button--active': activeSection === 'payouts' }"
            @click="activeSection = 'payouts'"
          >
            {{ t('referrals.payoutsTitle') }}
          </button>
          <button
            type="button"
            class="portal-segmented__button"
            :class="{ 'portal-segmented__button--active': activeSection === 'history' }"
            @click="activeSection = 'history'"
          >
            {{ t('referrals.history') }}
          </button>
        </nav>

        <section
          v-if="activeSection === 'links'"
          class="portal-stack"
          data-testid="partner-links"
        >
          <form
            v-if="canManagePartner"
            class="portal-panel portal-grid portal-grid--form"
            data-testid="partner-create-link-form"
            @submit.prevent="createLink"
          >
            <label class="portal-field">
              <span class="portal-label">{{ t('referrals.linkName') }}</span>
              <input
                v-model="linkForm.name"
                type="text"
                class="portal-input"
                maxlength="180"
                :placeholder="t('referrals.linkNamePlaceholder')"
                required
              >
              <span
                v-if="linkForm.errors.name"
                class="portal-copy text-[var(--portal-color-danger)]"
              >{{ linkForm.errors.name }}</span>
            </label>
            <label class="portal-field">
              <span class="portal-label">{{ t('referrals.channel') }}</span>
              <select
                v-model="linkForm.channel"
                class="portal-input"
                required
              >
                <option
                  v-for="channel in channelOptions"
                  :key="channel.value"
                  :value="channel.value"
                >
                  {{ channel.label }}
                </option>
              </select>
              <span
                v-if="linkForm.errors.channel"
                class="portal-copy text-[var(--portal-color-danger)]"
              >{{ linkForm.errors.channel }}</span>
            </label>
            <button
              type="submit"
              class="portal-button portal-button--primary self-start"
              data-testid="partner-create-link"
              :disabled="linkForm.processing"
            >
              {{ linkForm.processing ? t('referrals.creatingLink') : t('referrals.createLink') }}
            </button>
          </form>

          <div
            v-if="props.referrals.links.length"
            class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-2"
          >
            <article
              v-for="(link, index) in props.referrals.links"
              :key="link.shareUrl"
              class="portal-panel portal-stack portal-stack--tight min-w-0"
              :data-testid="`partner-link-${index}`"
            >
              <div class="portal-section-heading items-start">
                <div class="min-w-0">
                  <h3 class="portal-heading portal-heading--card break-words">
                    {{ link.name }}
                  </h3>
                  <p class="portal-copy portal-copy--small">
                    {{ channelLabel(link.channel) }}
                  </p>
                </div>
                <span class="portal-copy portal-copy--small shrink-0">{{ formatDate(link.createdAt) }}</span>
              </div>
              <code class="block max-w-full break-all rounded-lg bg-[var(--portal-color-surface-muted)] p-3 text-sm text-[var(--portal-color-ink)]">{{ link.shareUrl }}</code>
              <div class="portal-referral-results">
                <div class="portal-referral-result">
                  <strong>{{ link.visits }}</strong>
                  <span>{{ t('referrals.visits') }}</span>
                </div>
                <div class="portal-referral-result">
                  <strong>{{ link.registrations }}</strong>
                  <span>{{ t('referrals.registrations') }}</span>
                </div>
                <div class="portal-referral-result">
                  <strong>{{ link.paidClients }}</strong>
                  <span>{{ t('referrals.paidClients') }}</span>
                </div>
                <div class="portal-referral-result">
                  <strong>{{ formatMoneyList(link.rewards) }}</strong>
                  <span>{{ t('referrals.earned') }}</span>
                </div>
              </div>
              <div
                v-if="canManagePartner"
                class="flex min-w-0 flex-wrap gap-2"
              >
                <button
                  type="button"
                  class="portal-button portal-button--secondary"
                  :data-testid="`partner-link-copy-${index}`"
                  @click="copyUrl(link.shareUrl)"
                >
                  {{ copiedUrl === link.shareUrl ? t('referrals.copied') : t('referrals.copy') }}
                </button>
                <button
                  type="button"
                  class="portal-button portal-button--secondary"
                  :data-testid="`partner-link-share-${index}`"
                  @click="shareLink(link)"
                >
                  {{ sharedUrl === link.shareUrl ? t('referrals.shared') : t('referrals.share') }}
                </button>
              </div>
              <p
                v-if="copyErrorUrl === link.shareUrl"
                class="portal-copy text-[var(--portal-color-danger)]"
                role="alert"
                aria-live="assertive"
              >
                {{ t('referrals.copyFailed') }}
              </p>
            </article>
          </div>
          <p
            v-else
            class="portal-copy"
          >
            {{ t('referrals.noLinks') }}
          </p>
        </section>

        <div
          v-if="payoutFeedback"
          class="portal-feedback portal-feedback--success"
          data-testid="payout-feedback"
          role="status"
          aria-live="polite"
        >
          <strong>{{ payoutFeedback.message }}</strong>
          <span>{{ payoutFeedback.amount }} · {{ payoutFeedback.status }}</span>
        </div>
        <p
          v-if="payoutError"
          class="portal-feedback portal-feedback--error"
          data-testid="payout-error"
          role="alert"
        >
          {{ payoutError }}
        </p>

        <section
          v-if="activeSection === 'payouts'"
          class="portal-stack"
        >
          <div class="portal-panel portal-stack portal-stack--tight">
            <h2 class="portal-heading portal-heading--card">
              {{ t('referrals.requestPayout') }}
            </h2>
            <p
              v-if="!requestableBalances.length"
              class="portal-copy"
            >
              {{ t('referrals.noAvailablePayout') }}
            </p>
            <template v-else>
              <p class="portal-copy portal-copy--small">
                {{ t('referrals.requestPayoutHint') }}
              </p>
              <label class="portal-field">
                <span class="portal-label">{{ t('referrals.currency') }}</span>
                <select
                  v-model="payoutForm.currency"
                  class="portal-input"
                >
                  <option
                    v-for="balance in requestableBalances"
                    :key="balance.currency"
                    :value="balance.currency"
                  >
                    {{ balance.currency }} — {{ formatMoney(balance.availableMinor, balance.currency) }}
                  </option>
                </select>
                <span
                  v-if="payoutForm.errors.currency"
                  class="portal-copy text-[var(--portal-color-danger)]"
                >{{ payoutForm.errors.currency }}</span>
              </label>
              <label class="portal-field">
                <span class="portal-label">{{ t('referrals.amount') }}</span>
                <input
                  v-model="payoutForm.amount"
                  type="text"
                  inputmode="decimal"
                  autocomplete="off"
                  class="portal-input"
                  :placeholder="t('referrals.amountPlaceholder')"
                >
                <span
                  v-if="payoutForm.errors.amount"
                  class="portal-copy text-[var(--portal-color-danger)]"
                >{{ payoutForm.errors.amount }}</span>
              </label>
              <button
                type="button"
                class="portal-button portal-button--primary self-start"
                data-testid="payout-submit"
                :disabled="payoutForm.processing"
                :aria-busy="payoutForm.processing"
                @click="submitPayout"
              >
                {{ payoutForm.processing ? t('referrals.sendingPayout') : t('referrals.requestPayout') }}
              </button>
            </template>
          </div>
        </section>

        <section
          v-if="activeSection === 'history'"
          class="portal-stack"
          data-testid="partner-history"
        >
          <div class="portal-stack">
            <section class="portal-stack">
              <div class="portal-section-heading portal-section-heading--compact">
                <h2 class="portal-heading portal-heading--card">
                  {{ t('referrals.registrations') }}
                </h2>
                <span class="portal-count">
                  {{ props.referrals.referredClientsCount }} {{ t('referrals.registrations') }}
                </span>
              </div>
              <ul
                v-if="props.referrals.registrations.length"
                class="portal-list"
              >
                <li
                  v-for="(registration, index) in props.referrals.registrations"
                  :key="registration.name + (registration.registeredAt ?? '') + index"
                  class="portal-list__row portal-referral-registration-row"
                >
                  <span>
                    <strong class="portal-list__title">{{ registration.name }}</strong>
                    <span class="portal-list__summary">{{ registration.linkName }} · {{ channelLabel(registration.channel) }}</span>
                    <span class="portal-list__summary">{{ formatDate(registration.registeredAt) }}</span>
                  </span>
                  <span class="portal-copy portal-copy--small">{{ registration.paidClient ? t('referrals.paidClient') : t('referrals.financeEvidenceMissing') }}</span>
                </li>
              </ul>
              <p
                v-else
                class="portal-copy"
              >
                {{ t('referrals.empty') }}
              </p>
            </section>

            <section class="portal-stack">
              <div class="portal-section-heading">
                <h2 class="portal-heading portal-heading--card">
                  {{ t('referrals.payoutHistory') }}
                </h2>
              </div>
              <div
                v-if="props.referrals.rewards.payouts.length"
                class="min-w-0 overflow-hidden rounded-[var(--portal-radius-md)] border border-[var(--portal-color-border)]"
              >
                <ul class="divide-y divide-[var(--portal-color-border)]">
                  <li
                    v-for="(payout, index) in props.referrals.rewards.payouts"
                    :key="(payout.requestedAt ?? '') + payout.amountMinor + payout.currency + index"
                    :data-testid="`partner-payout-${index}`"
                    class="flex min-w-0 flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between"
                  >
                    <div class="min-w-0">
                      <p class="break-words font-medium text-[var(--portal-color-ink)]">
                        {{ formatMoney(payout.amountMinor, payout.currency) }}
                      </p>
                      <p class="portal-copy portal-copy--small">
                        {{ payout.statusLabel }} · {{ formatDate(payout.requestedAt) }}
                      </p>
                      <p
                        v-if="payout.rejectionReason"
                        class="portal-copy portal-copy--small"
                      >
                        {{ payout.rejectionReason }}
                      </p>
                    </div>
                    <button
                      v-if="payout.canCancel"
                      type="button"
                      class="portal-button portal-button--secondary self-start sm:self-auto"
                      @click="cancelPayout(payout)"
                    >
                      {{ t('referrals.cancelPayout') }}
                    </button>
                  </li>
                </ul>
              </div>
              <p
                v-else
                class="portal-copy"
              >
                {{ t('referrals.noPayouts') }}
              </p>
            </section>

            <section
              v-if="props.referrals.rewards.history.length"
              class="portal-stack"
            >
              <div class="portal-section-heading">
                <h2 class="portal-heading portal-heading--card">
                  {{ t('referrals.rewardHistory') }}
                </h2>
              </div>
              <ul class="min-w-0 divide-y divide-[var(--portal-color-border)] rounded-[var(--portal-radius-md)] border border-[var(--portal-color-border)]">
                <li
                  v-for="(entry, index) in props.referrals.rewards.history"
                  :key="(entry.occurredAt ?? '') + entry.amountMinor + entry.currency + index"
                  class="flex min-w-0 flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                >
                  <div class="min-w-0">
                    <p class="break-words font-medium text-[var(--portal-color-ink)]">
                      {{ entry.typeLabel }}<span v-if="entry.clientName"> · {{ entry.clientName }}</span>
                    </p>
                    <p class="portal-copy portal-copy--small">
                      {{ formatDate(entry.occurredAt) }}
                    </p>
                    <p
                      v-if="entry.reason"
                      class="portal-copy portal-copy--small break-words"
                    >
                      {{ entry.reason }}
                    </p>
                  </div>
                  <strong :class="entry.isReversal ? 'text-[var(--portal-color-danger)]' : 'text-[var(--portal-color-ink)]'">
                    {{ entry.isReversal ? '−' : '+' }}{{ formatMoney(entry.amountMinor, entry.currency) }}
                  </strong>
                </li>
              </ul>
            </section>
          </div>
        </section>
      </template>
    </section>
  </AppShell>
</template>
