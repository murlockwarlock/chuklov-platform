<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import AppShell from '../../Components/Portal/AppShell.vue';
import LegalConsentChecklist from '../../Components/Portal/LegalConsentChecklist.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import TextAutocomplete from '../../Components/Portal/TextAutocomplete.vue';
import CityAutocomplete from '../../Components/Portal/CityAutocomplete.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import type { PortalShell } from '../../types/portal';
import { countryNames } from '../../utils/countryNames';
import { formatPhone, formatPhoneInput, phoneExample } from '../../utils/profilePhone';

type LegalDocument = {
    id: number;
    documentType: string;
    purpose: string;
    content: string;
    contentHtml: string;
    title: string;
    version: string;
    isRequired: boolean;
    accepted: boolean;
};

type Profile = {
    fullName: string | null;
    firstName: string | null;
    lastName: string | null;
    middleName: string | null;
    gender: 'MALE' | 'FEMALE' | null;
    birthDate: string | null;
    country: string | null;
    city: string | null;
    email: string | null;
    phone: string | null;
    timezone: string;
    locale: 'ru' | 'en';
    emailEditable: boolean;
    avatar: { url: string | null; initials: string };
};

type Attribution = {
    needsManualSource: boolean;
    source: string | null;
    sourceLabel: string | null;
    sources: string[];
};

const props = defineProps<{
    portal: PortalShell;
    profile: Profile;
    legalDocuments: LegalDocument[];
    urls: {
        family: string | null;
        update: string;
        consents: string;
        b2bAnswer: string;
        referrals: string;
        cities: string;
        currency: string;
        avatarUpload: string;
        attribution: string;
    };
    saved: boolean;
    currencySaved: boolean;
    currencyPreference: { selected: string | null; base: string | null; options: string[] };
    consentsSaved: boolean;
    avatarSaved: boolean;
    attributionSaved: boolean;
    attribution: Attribution;
    b2bSpecialistAnswer: 'yes' | 'no' | null;
    marketingConsent: { documentId: number; accepted: boolean } | null;
    timezoneOptions: Array<{ value: string; label: string }>;
}>();

const { locale, t } = usePortalLocale();
const profileSaveError = ref<string | null>(null);
const profileSaveState = ref<'idle' | 'saving' | 'saved' | 'error'>(props.saved ? 'saved' : 'idle');
const profileFieldErrors = ref<Record<string, string>>({});
const currencyForm = useForm({ preferred_currency: props.currencyPreference.selected ?? '' });
const currencySaveState = ref<'idle' | 'saving' | 'saved' | 'error'>(props.currencySaved ? 'saved' : 'idle');
const currencySaveError = ref<string | null>(null);
const lastSavedCurrency = ref(currencyForm.preferred_currency);
const profileForm = useForm<{
    first_name: string;
    last_name: string;
    middle_name: string;
    gender: string;
    birth_date: string;
    country: string;
    city: string;
    email: string;
    phone: string;
    timezone: string;
}>({
    first_name: props.profile.firstName ?? '',
    last_name: props.profile.lastName ?? '',
    middle_name: props.profile.middleName ?? '',
    gender: props.profile.gender ?? '',
    birth_date: props.profile.birthDate ?? '',
    country: props.profile.country ?? '',
    city: props.profile.city ?? '',
    email: props.profile.email ?? '',
    phone: props.profile.phone ?? '',
    timezone: props.profile.timezone,
});
const consentForm = useForm<{
    consents: Array<{ legal_document_id: number; granted: boolean }>;
    marketing_consent: boolean;
}>({
    consents: props.legalDocuments.filter((document) => document.isRequired).map((document) => ({
        legal_document_id: document.id,
        granted: document.accepted,
    })),
    marketing_consent: props.marketingConsent?.accepted ?? false,
});
const consentValues = ref<Record<number, boolean>>(Object.fromEntries(
    consentForm.consents.map((consent) => [consent.legal_document_id, consent.granted]),
));
const b2bAnswerForm = useForm<{ b2b_specialist_answer: 'yes' | 'no' | null }>({
    b2b_specialist_answer: props.b2bSpecialistAnswer,
});
const avatarForm = useForm<{ file: File | null; upload_key: string }>({ file: null, upload_key: '' });
const avatarInput = ref<HTMLInputElement | null>(null);
const avatarSaveState = ref<'idle' | 'saving' | 'saved' | 'error'>(props.avatarSaved ? 'saved' : 'idle');
const avatarSaveError = ref<string | null>(null);
const editingB2bAnswer = ref(false);
const attributionForm = useForm<{ source: string; source_detail: string }>({ source: '', source_detail: '' });
const attributionDetailVisible = computed(() => ['friend', 'referral', 'other'].includes(attributionForm.source));
const attributionLabels: Record<string, string> = {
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
const personalFields = [
    { key: 'last_name', label: 'profile.lastName', autocomplete: 'family-name', required: true },
    { key: 'first_name', label: 'profile.firstName', autocomplete: 'given-name', required: true },
    { key: 'middle_name', label: 'profile.middleName', autocomplete: 'additional-name', required: false },
    { key: 'country', label: 'profile.country', autocomplete: 'country-name', required: true },
    { key: 'city', label: 'profile.city', autocomplete: 'address-level2', required: true },
] as const;
type PersonalField = typeof personalFields[number]['key'] | 'gender' | 'birth_date' | 'phone' | 'email' | 'timezone';
const failedProfileFields = ref<PersonalField[]>([]);
const pendingProfileFields = new Set<PersonalField>();
let profileSaveTimer: ReturnType<typeof setTimeout> | null = null;
let profileSaveInFlight = false;
let lastProfileFields: PersonalField[] = [];
const countries = computed(() => countryNames(locale.value));
const maxBirthDate = computed(() => {
    const date = new Date();
    date.setHours(12, 0, 0, 0);
    date.setFullYear(date.getFullYear() - 14);

    return date.toISOString().slice(0, 10);
});
const hasRequiredConsentError = computed(() =>
    Object.keys(consentForm.errors).some((key) => key.startsWith('consents')),
);

function profileValue(field: PersonalField): string | null {
    const value = profileForm[field];

    return value === '' ? null : value;
}

function scheduleProfileSave(): void {
    if (profileSaveTimer) {
        clearTimeout(profileSaveTimer);
    }

    profileSaveTimer = setTimeout(() => {
        profileSaveTimer = null;
        flushProfileSave();
    }, 450);
}

function queueProfileField(field: PersonalField): void {
    pendingProfileFields.add(field);
    profileFieldErrors.value[field] = '';
    profileSaveError.value = null;
    failedProfileFields.value = [];
    profileSaveState.value = 'idle';
    scheduleProfileSave();
}

function normalizeProfileErrors(errors: Record<string, string | string[]>): Record<string, string> {
    return Object.fromEntries(Object.entries(errors).map(([field, message]) => [
        field,
        Array.isArray(message) ? (message[0] ?? '') : message,
    ]));
}

function transportErrorMessage(status?: number): string {
    return status === 401 || status === 419
        ? t('profile.saveSessionExpired')
        : status === 403
            ? t('profile.saveAccessDenied')
            : t('profile.saveRetry');
}

function flushProfileSave(): void {
    if (profileSaveInFlight || pendingProfileFields.size === 0) {
        return;
    }

    const field = pendingProfileFields.values().next().value as PersonalField | undefined;
    if (!field) {
        return;
    }

    const fields = [field];
    pendingProfileFields.delete(field);
    lastProfileFields = fields;
    profileSaveInFlight = true;
    profileSaveState.value = 'saving';
    profileSaveError.value = null;

    const payload = Object.fromEntries(fields.map((field) => [field, profileValue(field)]));
    router.post(props.urls.update, payload, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            profileSaveError.value = null;
            failedProfileFields.value = failedProfileFields.value.filter((failedField) => failedField !== field);
            profileSaveState.value = failedProfileFields.value.length ? 'error' : 'saved';
        },
        onError: (errors) => {
            const normalized = normalizeProfileErrors(errors);
            profileFieldErrors.value = { ...profileFieldErrors.value, ...normalized };
            failedProfileFields.value = Array.from(new Set([
                ...failedProfileFields.value,
                ...fields.filter((field) => Boolean(normalized[field])),
            ]));
            profileSaveState.value = 'error';
            profileSaveError.value = Object.keys(normalized).length ? null : t('profile.saveRetry');
        },
        onHttpException: (response) => {
            profileSaveState.value = 'error';
            profileSaveError.value = transportErrorMessage(response.status);
            failedProfileFields.value = Array.from(new Set([
                ...failedProfileFields.value,
                ...fields,
                ...pendingProfileFields,
            ]));
            pendingProfileFields.clear();

            return false;
        },
        onNetworkError: () => {
            profileSaveState.value = 'error';
            profileSaveError.value = t('profile.saveRetry');
            failedProfileFields.value = Array.from(new Set([
                ...failedProfileFields.value,
                ...fields,
                ...pendingProfileFields,
            ]));
            pendingProfileFields.clear();

            return false;
        },
        onFinish: () => {
            profileSaveInFlight = false;
            if (pendingProfileFields.size > 0) {
                scheduleProfileSave();
            }
        },
    });
}

function retryProfileSave(): void {
    const fields = failedProfileFields.value.length ? failedProfileFields.value : lastProfileFields;
    fields.forEach((field) => pendingProfileFields.add(field));
    profileSaveError.value = null;
    scheduleProfileSave();
}

function saveCurrency(): void {
    if (currencyForm.processing || currencyForm.preferred_currency === lastSavedCurrency.value) {
        return;
    }

    currencySaveState.value = 'saving';
    currencySaveError.value = null;
    currencyForm.clearErrors();
    currencyForm.post(props.urls.currency, {
        preserveScroll: true,
        onSuccess: () => {
            lastSavedCurrency.value = currencyForm.preferred_currency;
            currencySaveState.value = 'saved';
        },
        onError: (errors) => {
            currencySaveState.value = 'error';
            currencySaveError.value = errors.preferred_currency ?? t('profile.saveRetry');
        },
        onHttpException: (response) => {
            currencySaveState.value = 'error';
            currencySaveError.value = transportErrorMessage(response.status);

            return false;
        },
        onNetworkError: () => {
            currencySaveState.value = 'error';
            currencySaveError.value = t('profile.saveRetry');

            return false;
        },
    });
}

onBeforeUnmount(() => {
    if (profileSaveTimer) {
        clearTimeout(profileSaveTimer);
    }
    avatarForm.cancel();
});

function chooseAvatar(): void {
    if (!avatarForm.processing) {
        avatarInput.value?.click();
    }
}

function uploadAvatar(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';
    if (!file) {
        return;
    }
    avatarForm.file = file;
    avatarForm.upload_key = crypto.randomUUID();
    avatarSaveState.value = 'saving';
    avatarSaveError.value = null;
    avatarForm.clearErrors();
    avatarForm.post(props.urls.avatarUpload, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            avatarSaveState.value = 'saved';
        },
        onError: (errors) => {
            avatarSaveState.value = 'error';
            avatarSaveError.value = errors.file ?? errors.upload_key ?? t('profile.avatarUploadFailed');
        },
        onHttpException: (response) => {
            avatarSaveState.value = 'error';
            avatarSaveError.value = response.status === 401 || response.status === 419
                ? t('profile.saveSessionExpired')
                : response.status === 403
                    ? t('profile.saveAccessDenied')
                    : t('profile.avatarUploadFailed');

            return false;
        },
        onNetworkError: () => {
            avatarSaveState.value = 'error';
            avatarSaveError.value = t('profile.saveRetry');

            return false;
        },
    });
}

function saveConsents(): void {
    consentForm.post(props.urls.consents, {
        preserveScroll: true,
    });
}

function setConsent(id: number, granted: boolean): void {
    consentValues.value[id] = granted;
    const consent = consentForm.consents.find((item) => item.legal_document_id === id);
    if (consent) {
        consent.granted = granted;
    }
}

function setRequiredConsent(granted: boolean): void {
    props.legalDocuments
        .filter((document) => document.isRequired)
        .forEach((document) => setConsent(document.id, granted));
}

function setMarketingConsent(granted: boolean): void {
    consentForm.marketing_consent = granted;
}

function saveB2bAnswer(): void {
    b2bAnswerForm.post(props.urls.b2bAnswer, {
        preserveScroll: true,
        onSuccess: () => {
            editingB2bAnswer.value = false;
        },
    });
}

function attributionLabel(source: string): string {
    return t(attributionLabels[source] ?? 'attribution.other');
}

function saveAttribution(): void {
    if (!['friend', 'referral', 'other'].includes(attributionForm.source)) {
        attributionForm.source_detail = '';
    }

    attributionForm.post(props.urls.attribution, {
        preserveScroll: true,
    });
}
</script>

<template>
  <AppShell
    :title="t('profile.title')"
    :portal="props.portal"
    active="more"
  >
    <section class="portal-container portal-container--narrow portal-stack portal-stack--loose">
      <PortalPageHeader
        :title="t('profile.title')"
        :back-href="props.portal.urls.more"
        :back-label="t('common.back')"
      />

      <section class="portal-content-section portal-stack">
        <div class="portal-section-heading">
          <div class="portal-stack portal-stack--tight">
            <h2 class="portal-heading portal-heading--card">
              {{ t('profile.avatar') }}
            </h2>
            <p class="portal-copy portal-copy--small">
              {{ t('profile.avatarDescription') }}
            </p>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-4">
          <img
            v-if="props.profile.avatar.url"
            :src="props.profile.avatar.url"
            :alt="props.profile.fullName ?? t('profile.avatar')"
            class="size-20 rounded-full object-cover ring-2 ring-gray-200 dark:ring-gray-700"
          >
          <span
            v-else
            class="inline-flex size-20 items-center justify-center rounded-full bg-orange-100 text-xl font-semibold text-orange-800 ring-2 ring-orange-200 dark:bg-orange-950/40 dark:text-orange-200 dark:ring-orange-800"
            aria-hidden="true"
          >
            {{ props.profile.avatar.initials }}
          </span>
          <div class="portal-stack portal-stack--tight">
            <input
              id="profile-avatar"
              ref="avatarInput"
              type="file"
              accept="image/jpeg,image/png,image/webp"
              class="sr-only"
              :disabled="avatarForm.processing"
              @change="uploadAvatar"
            >
            <button
              type="button"
              class="portal-button portal-button--secondary self-start"
              :disabled="avatarForm.processing"
              @click="chooseAvatar"
            >
              {{ avatarForm.processing ? t('profile.avatarUploading') : t('profile.avatarChoose') }}
            </button>
            <p
              class="portal-copy portal-copy--small"
              role="status"
            >
              {{ avatarSaveState === 'saved' ? t('profile.avatarSaved') : t('profile.avatarFormats') }}
            </p>
            <p
              v-if="avatarSaveError"
              class="portal-error"
              role="alert"
            >
              {{ avatarSaveError }}
            </p>
          </div>
        </div>
      </section>

      <section
        v-if="props.currencyPreference.options.length"
        class="portal-content-section portal-stack portal-currency-settings"
      >
        <div class="portal-field">
          <label
            for="profile-currency"
            class="portal-label"
          >{{ t('profile.currency') }}</label>
          <select
            id="profile-currency"
            v-model="currencyForm.preferred_currency"
            class="portal-input"
            :disabled="currencyForm.processing"
            @change="saveCurrency"
          >
            <option value="">
              {{ t('profile.currencyDefault') }} ({{ props.currencyPreference.base }})
            </option>
            <option
              v-for="currency in props.currencyPreference.options"
              :key="currency"
              :value="currency"
            >
              {{ currency }}
            </option>
          </select>
          <p
            v-if="currencyForm.errors.preferred_currency"
            class="portal-error"
          >
            {{ currencyForm.errors.preferred_currency }}
          </p>
        </div>
        <div
          class="portal-currency-settings__status"
          aria-live="polite"
        >
          <p
            v-if="currencySaveState === 'saving'"
            class="portal-notice"
            role="status"
          >
            {{ t('profile.saving') }}
          </p>
          <p
            v-else-if="currencySaveState === 'saved'"
            class="portal-notice"
            role="status"
          >
            {{ t('profile.saved') }}
          </p>
          <p
            v-if="currencySaveError"
            class="portal-error"
            role="alert"
          >
            {{ currencySaveError }}
          </p>
          <button
            v-if="currencySaveState === 'error'"
            type="button"
            class="portal-button portal-button--secondary self-start"
            @click="saveCurrency"
          >
            {{ t('profile.retry') }}
          </button>
        </div>
      </section>

      <Link
        v-if="props.urls.family"
        :href="props.urls.family"
        class="portal-link"
      >
        {{ t('family.title') }}
      </Link>
      <section class="portal-content-section portal-stack">
        <div class="portal-section-heading">
          <span class="portal-label">{{ t('profile.language') }}</span>
          <span class="portal-copy portal-copy--small">
            {{ locale === 'ru' ? t('profile.russian') : t('profile.english') }}
          </span>
        </div>
        <p class="portal-copy portal-copy--small">
          {{ t('profile.personalHelp') }}
        </p>
        <div
          class="portal-stack"
        >
          <div class="portal-grid portal-grid--two">
            <div
              v-for="field in personalFields"
              :key="field.key"
              class="portal-field"
            >
              <label
                :for="'profile-' + field.key"
                class="portal-label"
              >{{ t(field.label) }}<span v-if="field.required" aria-hidden="true"> *</span></label>
              <TextAutocomplete
                v-if="field.key === 'country'"
                :id="'profile-' + field.key"
                v-model="profileForm.country"
                :suggestions="countries"
                :required="field.required"
                :empty-text="t('profile.countryNoMatch')"
                @blur="queueProfileField(field.key)"
              />
              <input
                v-else-if="field.key !== 'city'"
                :id="'profile-' + field.key"
                v-model="profileForm[field.key]"
                type="text"
                :autocomplete="field.autocomplete"
                maxlength="100"
                class="portal-input"
                :required="field.required"
                :aria-required="field.required ? 'true' : undefined"
                @blur="queueProfileField(field.key)"
              >
              <CityAutocomplete
                v-else
                :id="'profile-' + field.key"
                v-model="profileForm.city"
                :country="profileForm.country"
                :cities-url="props.urls.cities"
                :required="field.required"
                @blur="queueProfileField(field.key)"
              />
              <p
                v-if="profileFieldErrors[field.key]"
                class="portal-error"
              >
                {{ profileFieldErrors[field.key] }}
              </p>
            </div>

            <fieldset class="portal-field">
              <legend class="portal-label">
                {{ t('profile.gender') }}<span aria-hidden="true"> *</span>
              </legend>
              <div class="portal-segmented portal-profile-gender">
                <label
                  v-for="gender in ['MALE', 'FEMALE']"
                  :key="gender"
                  class="portal-segmented__button portal-profile-gender__option"
                  :class="{ 'portal-segmented__button--active': profileForm.gender === gender }"
                >
                  <input
                    v-model="profileForm.gender"
                    type="radio"
                    name="gender"
                    :value="gender"
                    class="sr-only"
                    required
                    aria-required="true"
                    @change="queueProfileField('gender')"
                  >
                  {{ t(gender === 'MALE' ? 'profile.male' : 'profile.female') }}
                </label>
              </div>
              <p
                v-if="profileFieldErrors.gender"
                class="portal-error"
              >
                {{ profileFieldErrors.gender }}
              </p>
            </fieldset>
            <div class="portal-field">
              <label
                for="profile-birth-date"
                class="portal-label"
              >{{ t('profile.birthDate') }}<span aria-hidden="true"> *</span></label>
              <input
                id="profile-birth-date"
                v-model="profileForm.birth_date"
                type="date"
                :max="maxBirthDate"
                class="portal-input"
                required
                aria-required="true"
                @blur="queueProfileField('birth_date')"
              >
              <p class="portal-copy portal-copy--small">
                {{ t('profile.birthDateAgeHint') }}
              </p>
              <p
                v-if="profileFieldErrors.birth_date"
                class="portal-error"
              >
                {{ profileFieldErrors.birth_date }}
              </p>
            </div>

            <div class="portal-field">
              <label
                for="profile-phone"
                class="portal-label"
              >{{ t('profile.phone') }}<span aria-hidden="true"> *</span></label>
              <input
                id="profile-phone"
                v-model="profileForm.phone"
                type="tel"
                autocomplete="tel"
                class="portal-input"
                required
                aria-required="true"
                :placeholder="phoneExample(profileForm.country)"
                maxlength="32"
                @input="profileForm.phone = formatPhoneInput(profileForm.phone, profileForm.country)"
                @blur="profileForm.phone = formatPhone(profileForm.phone, profileForm.country); queueProfileField('phone')"
              >
              <p
                v-if="profileFieldErrors.phone"
                class="portal-error"
              >
                {{ profileFieldErrors.phone }}
              </p>
            </div>

            <div class="portal-field portal-field--wide">
              <label
                for="profile-email"
                class="portal-label"
              >{{ t('profile.email') }}</label>
              <input
                id="profile-email"
                v-model="profileForm.email"
                type="email"
                autocomplete="email"
                class="portal-input"
                :disabled="!props.profile.emailEditable"
                :placeholder="t('profile.notSpecified')"
                @blur="queueProfileField('email')"
              >
              <p class="portal-copy portal-copy--small">
                {{ t('profile.emailPurpose') }}
              </p>
              <p
                v-if="!props.profile.emailEditable"
                class="portal-copy portal-copy--small"
              >
                {{ t('profile.emailManaged') }}
              </p>
              <p
                v-if="profileFieldErrors.email"
                class="portal-error"
              >
                {{ profileFieldErrors.email }}
              </p>
            </div>
            <div class="portal-field portal-field--wide">
              <label
                for="profile-timezone"
                class="portal-label"
              >{{ t('profile.timezone') }}</label>
              <select
                id="profile-timezone"
                v-model="profileForm.timezone"
                class="portal-input"
                @change="queueProfileField('timezone')"
              >
                <option
                  v-for="option in props.timezoneOptions"
                  :key="option.value"
                  :value="option.value"
                >
                  {{ option.label }}
                </option>
              </select>
            </div>
          </div>
          <div class="portal-form-actions">
            <p
              v-if="profileSaveState === 'saving'"
              class="portal-notice"
              role="status"
            >
              {{ t('profile.saving') }}
            </p>
            <p
              v-else-if="profileSaveState === 'saved'"
              class="portal-notice"
              role="status"
            >
              {{ t('profile.saved') }}
            </p>
            <p
              v-if="profileSaveError"
              class="portal-error"
              role="alert"
            >
              {{ profileSaveError }}
            </p>
            <button
              v-if="profileSaveState === 'error'"
              type="button"
              class="portal-button portal-button--secondary"
              @click="retryProfileSave"
            >
              {{ t('profile.retry') }}
            </button>
          </div>
        </div>
      </section>

      <section class="portal-content-section portal-stack">
        <div class="portal-stack portal-stack--tight">
          <h2 class="portal-heading portal-heading--card">
            {{ t('profile.attribution') }}
          </h2>
          <p class="portal-copy portal-copy--small">
            {{ t('profile.attributionDescription') }}
          </p>
        </div>

        <div
          v-if="!props.attribution.needsManualSource"
          class="portal-stack portal-stack--tight"
        >
          <p class="portal-copy">
            {{ props.attribution.sourceLabel ?? t('profile.notSpecified') }}
          </p>
          <p
            v-if="props.attributionSaved"
            class="portal-notice"
            role="status"
          >
            {{ t('profile.saved') }}
          </p>
        </div>
        <form
          v-else
          class="portal-stack portal-stack--tight"
          @submit.prevent="saveAttribution"
        >
          <div class="portal-field">
            <label
              for="profile-attribution-source"
              class="portal-label"
            >{{ t('attribution.source') }} *</label>
            <select
              id="profile-attribution-source"
              v-model="attributionForm.source"
              class="portal-input"
              required
              aria-required="true"
              :disabled="attributionForm.processing"
              @change="attributionForm.clearErrors('source', 'source_detail')"
            >
              <option value="">
                {{ t('attribution.choose') }}
              </option>
              <option
                v-for="source in props.attribution.sources"
                :key="source"
                :value="source"
              >
                {{ attributionLabel(source) }}
              </option>
            </select>
            <p
              v-if="attributionForm.errors.source"
              class="portal-error"
            >
              {{ attributionForm.errors.source }}
            </p>
          </div>
          <div
            v-if="attributionDetailVisible"
            class="portal-field"
          >
            <label
              for="profile-attribution-detail"
              class="portal-label"
            >{{ t(attributionForm.source === 'referral' ? 'attribution.referralDetail' : 'attribution.detail') }}</label>
            <textarea
              id="profile-attribution-detail"
              v-model="attributionForm.source_detail"
              class="portal-input"
              rows="3"
              maxlength="500"
              :placeholder="t('attribution.detailHint')"
              :disabled="attributionForm.processing"
            />
            <p
              v-if="attributionForm.errors.source_detail"
              class="portal-error"
            >
              {{ attributionForm.errors.source_detail }}
            </p>
          </div>
          <button
            type="submit"
            class="portal-button portal-button--secondary self-start"
            :disabled="attributionForm.processing || attributionForm.source === ''"
          >
            {{ attributionForm.processing ? t('attribution.saving') : t('attribution.save') }}
          </button>
        </form>
      </section>

      <section class="portal-content-section portal-stack">
        <div class="portal-section-heading">
          <div class="portal-stack portal-stack--tight">
            <h2 class="portal-heading portal-heading--card">
              {{ t('profile.professional') }}
            </h2>
            <p class="portal-copy portal-copy--small">
              {{ props.b2bSpecialistAnswer === 'yes'
                ? t('profile.b2bYes')
                : props.b2bSpecialistAnswer === 'no'
                  ? t('profile.b2bNo')
                  : t('profile.b2bMissing') }}
            </p>
          </div>
          <button
            type="button"
            class="portal-link portal-link--button"
            @click="editingB2bAnswer = true"
          >
            {{ props.b2bSpecialistAnswer === null ? t('profile.setAnswer') : t('profile.edit') }}
          </button>
        </div>
        <form
          v-if="editingB2bAnswer"
          class="portal-stack portal-stack--tight"
          @submit.prevent="saveB2bAnswer"
        >
          <p class="portal-copy portal-copy--small">
            {{ t('b2b.question') }}
          </p>
          <label class="portal-confirm">
            <input
              v-model="b2bAnswerForm.b2b_specialist_answer"
              type="radio"
              value="yes"
              class="portal-checkbox"
            >
            <span>{{ t('b2b.yes') }}</span>
          </label>
          <label class="portal-confirm">
            <input
              v-model="b2bAnswerForm.b2b_specialist_answer"
              type="radio"
              value="no"
              class="portal-checkbox"
            >
            <span>{{ t('b2b.no') }}</span>
          </label>
          <button
            type="submit"
            class="portal-button portal-button--secondary self-start"
            :disabled="b2bAnswerForm.processing"
          >
            {{ b2bAnswerForm.processing ? t('profile.saving') : t('profile.save') }}
          </button>
          <p
            v-if="b2bAnswerForm.errors.b2b_specialist_answer"
            class="portal-error"
          >
            {{ b2bAnswerForm.errors.b2b_specialist_answer }}
          </p>
        </form>
      </section>

      <section class="portal-content-section portal-stack">
        <div class="portal-stack portal-stack--tight">
          <h2 class="portal-heading portal-heading--card">
            {{ t('profile.legal') }}
          </h2>
        </div>

        <p
          v-if="hasRequiredConsentError"
          class="portal-notice portal-notice--error"
          role="alert"
        >
          {{ t('common.error') }}
        </p>

        <p
          v-if="props.legalDocuments.length === 0"
          class="portal-copy"
        >
          {{ t('profile.noDocuments') }}
        </p>
        <form
          v-else
          class="portal-stack"
          @submit.prevent="saveConsents"
        >
          <LegalConsentChecklist
            :documents="props.legalDocuments"
            :values="consentValues"
            :marketing-value="consentForm.marketing_consent"
            :show-marketing="props.marketingConsent !== null"
            group-required-acceptance
            @change="setConsent"
            @required-change="setRequiredConsent"
            @update:marketing-value="setMarketingConsent"
          />
          <button
            type="submit"
            class="portal-button portal-button--secondary self-start"
            :disabled="consentForm.processing"
          >
            {{ consentForm.processing ? t('profile.savingConsents') : t('profile.saveConsents') }}
          </button>
          <p
            v-if="props.consentsSaved"
            class="portal-notice"
            role="status"
          >
            {{ t('profile.consentsSaved') }}
          </p>
        </form>
      </section>
    </section>
  </AppShell>
</template>
