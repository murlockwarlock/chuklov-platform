<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppShell from '../../Components/Portal/AppShell.vue';
import LegalConsentChecklist from '../../Components/Portal/LegalConsentChecklist.vue';
import MedicalAttachmentsUploader from '../../Components/Portal/MedicalAttachmentsUploader.vue';
import PortalPageHeader from '../../Components/Portal/PortalPageHeader.vue';
import { usePortalLocale } from '../../composables/usePortalLocale';
import type { PortalShell } from '../../types/portal';

type Answers = {
    symptoms: string[];
    symptom_scores: Partial<Record<SymptomKey, number | null>>;
    pain_vas: number | null;
    no_chronic_conditions: boolean;
    had_operations: boolean | null;
    operation_year: number | null;
    had_injuries: boolean | null;
    injury_year: number | null;
};
type SymptomKey = 'headache' | 'neck' | 'back' | 'joints' | 'swelling' | 'digestion' | 'weakness' | 'insomnia' | 'stress';
type HistoryEntry = {
    id?: number;
    lineage_key?: string;
    type: 'operation' | 'injury';
    year: number | null;
    description: string;
};
type EditableHistoryEntry = Omit<HistoryEntry, 'year'> & { year: number | null };
type Pain = {
    id?: number;
    lineage_key?: string;
    name: string;
    score: number | null;
    complaint_definition_id?: number | null;
};
type LegalDocument = {
    id: number;
    documentType: string;
    title: string;
    content: string;
    contentHtml: string;
    version: string;
    isRequired: boolean;
    accepted: boolean;
};
type ConsentAnswer = { legal_document_id: number; granted: boolean };
type MedicalForm = {
    expected_snapshot: string;
    complaints: string;
    goals: string;
    chronic_conditions: string;
    operations: string;
    injuries: string;
    medicines: string;
    supplements: string;
    answers: Answers;
    history_entries: EditableHistoryEntry[];
    consents: ConsentAnswer[];
};
const props = defineProps<{
    portal: PortalShell;
    profile: {
        available: boolean;
        readFailed: boolean;
        expectedSnapshot: string;
        fields: Record<string, string | null>;
        answers: Partial<Answers>;
        legacyFields: Record<string, string>;
        pains: Pain[];
        historyEntries: HistoryEntry[];
        legalDocuments: LegalDocument[];
        legalConfigurationRequired: string[];
    };
    urls: { update: string; upload: string };
    materials: { id: number; filename: string; downloadUrl: string }[];
    saved: boolean;
    editing: boolean;
    returnUrl: string;
    returnLabelKey: string;
}>();
const { t } = usePortalLocale();
const editing = ref(props.editing || !props.profile.available);
const uploading = ref(false);
const currentYear = new Date().getFullYear();
const requestError = ref('');
const clientErrors = ref<Record<string, string>>({});
const historyEntries = ref<EditableHistoryEntry[]>(props.profile.historyEntries.map((entry) => ({ ...entry })));
const medicalForm = ref<HTMLFormElement | null>(null);
const fields = ['complaints', 'goals', 'chronic_conditions', 'operations', 'injuries', 'medicines', 'supplements'] as const;
const viewFields = ['goals', 'chronic_conditions', 'medicines', 'supplements'] as const;
const symptoms: SymptomKey[] = ['headache', 'neck', 'back', 'joints', 'swelling', 'digestion', 'weakness', 'insomnia', 'stress'];
for (const [type, answer, field] of [
    ['operation', 'had_operations', 'operations'],
    ['injury', 'had_injuries', 'injuries'],
] as const) {
    if (props.profile.answers[answer] === true && !historyEntries.value.some((entry) => entry.type === type)) {
        historyEntries.value.push({ type, year: null, description: props.profile.fields[field] ?? '' });
    }
}
const requiredLegalDocuments = computed(() => props.profile.legalDocuments.filter((document) => document.isRequired));
const consentValues = ref<Record<number, boolean>>(Object.fromEntries(
    requiredLegalDocuments.value.map((document) => [document.id, document.accepted]),
));
const legalConfigurationRequired = computed(() => props.profile.legalConfigurationRequired.length > 0);
const legalGroups = computed(() => [
    { key: 'privacy', documentTypes: ['privacy'], label: t('medical.privacyConsent') },
    { key: 'offer_and_disclaimer', documentTypes: ['offer', 'medical_disclaimer'], label: t('medical.offerAndDisclaimerConsent') },
]);
const hasHistory = computed(() => Boolean(
    props.profile.historyEntries.length
    || props.profile.fields.operations
    || props.profile.fields.injuries,
));
const visibleLegacyFields = computed(() => Object.fromEntries(
    Object.entries(props.profile.legacyFields).filter(([key]) => key !== 'operationsInjuries' || !hasHistory.value),
));
const historicalPains = computed(() => props.profile.pains);

function displayField(field: typeof fields[number]): string {
    if (field === 'chronic_conditions' && props.profile.answers.no_chronic_conditions) {
        return t('medical.noChronic');
    }

    return props.profile.fields[field] || t('medical.notSpecified');
}

function savedSymptomScore(symptom: string): number | null {
    const value = props.profile.answers.symptom_scores?.[symptom as SymptomKey];

    return typeof value === 'number' ? value : null;
}

const initialAnswers: Answers = {
    symptoms: props.profile.answers.symptoms ?? [],
    symptom_scores: props.profile.answers.symptom_scores ?? {},
    pain_vas: props.profile.answers.pain_vas ?? null,
    no_chronic_conditions: props.profile.answers.no_chronic_conditions ?? false,
    had_operations: props.profile.answers.had_operations ?? null,
    operation_year: props.profile.answers.operation_year ?? null,
    had_injuries: props.profile.answers.had_injuries ?? null,
    injury_year: props.profile.answers.injury_year ?? null,
};
const form = useForm<MedicalForm>({
    expected_snapshot: props.profile.expectedSnapshot,
    complaints: props.profile.fields.complaints ?? '',
    goals: props.profile.fields.goals ?? '',
    chronic_conditions: props.profile.fields.chronic_conditions ?? '',
    operations: props.profile.fields.operations ?? '',
    injuries: props.profile.fields.injuries ?? '',
    medicines: props.profile.fields.medicines ?? '',
    supplements: props.profile.fields.supplements ?? '',
    answers: initialAnswers,
    history_entries: historyEntries.value.map((entry) => ({ ...entry })),
    consents: requiredLegalDocuments.value.map((document) => ({
        legal_document_id: document.id,
        granted: document.accepted,
    })),
});
function toggleSymptom(symptom: SymptomKey): void {
    const index = form.answers.symptoms.indexOf(symptom);
    const scores = { ...form.answers.symptom_scores };
    if (index >= 0) {
        form.answers.symptoms.splice(index, 1);
        delete scores[symptom];
    } else {
        form.answers.symptoms.push(symptom);
        scores[symptom] = form.answers.symptom_scores[symptom] ?? 0;
    }
    form.answers.symptom_scores = scores;
    clearClientError('complaints');
}

function symptomScore(symptom: SymptomKey): number | null {
    const value = form.answers.symptom_scores[symptom];

    return typeof value === 'number' ? value : null;
}

function setSymptomScore(symptom: SymptomKey, value: string): void {
    form.answers.symptom_scores = {
        ...form.answers.symptom_scores,
        [symptom]: Number(value),
    };
}
function historyFor(type: HistoryEntry['type']): EditableHistoryEntry[] {
    return historyEntries.value.filter((entry) => entry.type === type);
}

function syncHistory(): void {
    form.history_entries = historyEntries.value.map((entry) => ({ ...entry }));
}

function addHistoryEntry(type: HistoryEntry['type'], description = ''): void {
    historyEntries.value.push({ type, year: null, description });
    syncHistory();
}

function removeHistoryEntry(entry: EditableHistoryEntry): void {
    const index = historyEntries.value.indexOf(entry);
    if (index >= 0) {
        historyEntries.value.splice(index, 1);
        syncHistory();
    }
}

function setHistoryAnswer(type: HistoryEntry['type'], value: boolean): void {
    const answer = type === 'operation' ? 'had_operations' : 'had_injuries';
    const year = type === 'operation' ? 'operation_year' : 'injury_year';
    form.answers[answer] = value;
    if (!value) {
        historyEntries.value = historyEntries.value.filter((entry) => entry.type !== type);
        form.answers[year] = null;
        clearClientError(type === 'operation' ? 'operations' : 'injuries');
        syncHistory();
        return;
    }
    if (historyFor(type).length === 0) {
        const legacyField = type === 'operation' ? 'operations' : 'injuries';
        addHistoryEntry(type, form[legacyField]);
    }
}
function clearClientError(...keys: string[]): void {
    for (const key of keys) {
        delete clientErrors.value[key];
    }
}

function validate(): string | null {
    const answers = form.answers;

    if (!form.goals.trim()) {
        clientErrors.value.goals = t('medical.goalRequired');
    }
    const hasStructuredComplaint = props.profile.pains.some((pain) => Boolean(pain.complaint_definition_id) || pain.name.trim() !== '');
    if (answers.symptoms.length === 0 && !form.complaints.trim() && !hasStructuredComplaint) {
        clientErrors.value.complaints = t('medical.complaintsRequired');
    }

    for (const field of ['operations', 'injuries'] as const) {
        const type = field === 'operations' ? 'operation' : 'injury';
        const answer = type === 'operation' ? answers.had_operations : answers.had_injuries;
        const answerField = type === 'operation' ? 'had_operations' : 'had_injuries';

        if (answer === null) {
            clientErrors.value[answerField] = t('medical.answerRequired');
            continue;
        }
        if (!answer) {
            continue;
        }
        const rows = historyFor(type);
        if (rows.length === 0 && !form[field].trim()) {
            clientErrors.value[field] = t('medical.detailsRequired');
        }
        for (const row of rows) {
            const rawYear = row.year as number | string | null;
            const rowYear = rawYear === null || rawYear === '' ? null : Number(rawYear);
            if (rowYear !== null && (!Number.isInteger(rowYear) || rowYear < 1800 || rowYear > currentYear)) {
                clientErrors.value[field] = t('medical.yearInvalid', { year: currentYear });
            }
            if (!row.description.trim()) {
                clientErrors.value[field] = t('medical.detailsRequired');
            }
        }
    }

    if (legalConfigurationRequired.value) {
        clientErrors.value.legal_configuration = t('medical.legalConfigurationRequired');
    } else if (!requiredLegalDocuments.value.every((document) => consentValues.value[document.id] === true)) {
        clientErrors.value.consents = t('medical.legalConsentRequired');
    }

    const firstInvalid = ['goals', 'complaints', 'had_operations', 'operations', 'had_injuries', 'injuries', 'consents', 'legal_configuration']
        .find((field) => clientErrors.value[field]);

    return firstInvalid ?? null;
}

function save(): void {
    if (form.processing || uploading.value) {
        return;
    }
    clientErrors.value = {};
    requestError.value = '';
    const firstInvalid = validate();
    if (firstInvalid) {
        const fieldTargets: Record<string, string> = {
            goals: '#medical-goals',
            complaints: '[data-medical-field="complaints"] textarea',
            had_operations: 'input[name="operations"]',
            operations: '[data-medical-history="operation"] input',
            had_injuries: 'input[name="injuries"]',
            injuries: '[data-medical-history="injury"] input',
            consents: '.portal-legal-documents input[type="checkbox"]',
            legal_configuration: '.portal-legal-documents input[type="checkbox"]',
        };
        medicalForm.value?.querySelector<HTMLElement>(fieldTargets[firstInvalid])?.focus();
        return;
    }

    form.post(props.urls.update, {
        preserveScroll: true,
        onSuccess: () => {
            form.expected_snapshot = props.profile.expectedSnapshot;
            form.defaults();
            historyEntries.value = form.history_entries.map((entry) => ({ ...entry }));
            editing.value = false;
        },
        onNetworkError: () => {
            requestError.value = t('medical.saveNetworkError');
            return false;
        },
        onHttpException: (response) => {
            requestError.value = response.status === 401 || response.status === 419
                ? t('medical.saveSessionExpired')
                : response.status === 403
                    ? t('medical.saveForbidden')
                    : t('medical.saveFailed');
            return false;
        },
    });
}

function setConsent(id: number, granted: boolean): void {
    consentValues.value[id] = granted;
    const consent = form.consents.find((item) => item.legal_document_id === id);
    if (consent) {
        consent.granted = granted;
    } else {
        form.consents.push({ legal_document_id: id, granted });
    }
    clearClientError('consents', 'legal_configuration');
}

function setConsentGroup(key: string, granted: boolean): void {
    const group = legalGroups.value.find((item) => item.key === key);
    if (!group) {
        return;
    }
    requiredLegalDocuments.value
        .filter((document) => group.documentTypes.includes(document.documentType))
        .forEach((document) => setConsent(document.id, granted));
}
</script>

<template>
  <AppShell
    :title="t('medical.title')"
    :portal="portal"
    active="health"
  >
    <section class="portal-container portal-container--narrow portal-stack portal-stack--loose">
      <PortalPageHeader
        :title="t('medical.title')"
        :back-href="props.returnUrl"
        :back-label="t(props.returnLabelKey)"
      />
      <p
        v-if="profile.readFailed"
        class="portal-error"
      >
        {{ t('medical.readError') }}
      </p>
      <template v-else>
        <dl
          v-if="Object.keys(visibleLegacyFields).length"
          class="portal-stack"
        >
          <div
            v-for="(value, key) in visibleLegacyFields"
            :key="key"
          >
            <dt class="portal-label">
              {{ t('health.' + key) }}
            </dt>
            <dd class="portal-copy whitespace-pre-wrap break-words">
              {{ value }}
            </dd>
          </div>
        </dl>
        <p
          v-if="saved"
          role="status"
          class="portal-copy"
        >
          {{ t('medical.saved') }}
        </p>
        <p
          v-if="profile.available && editing"
          class="portal-copy"
        >
          {{ t('medical.prefill') }}
        </p>
        <p
          v-if="editing"
          class="portal-copy medical-profile__required-hint"
        >
          <span class="medical-profile__required">({{ t('medical.requiredField') }})</span>
          {{ t('medical.requiredHint') }}
        </p>
        <form
          v-if="editing"
          ref="medicalForm"
          class="portal-stack medical-profile__form"
          novalidate
          @submit.prevent="save"
        >
          <p
            v-if="Object.keys(clientErrors).length || Object.keys(form.errors).length"
            id="medical-validation-summary"
            class="portal-error"
            role="alert"
            aria-live="assertive"
          >
            {{ t('medical.validationSummary') }}
          </p>
          <section class="portal-panel portal-panel--compact portal-stack medical-profile__assessment">
            <fieldset
              class="portal-stack min-w-0"
              data-medical-field="complaints"
            >
              <legend class="portal-label">
                {{ t('medical.complaints') }}
              </legend>
              <div class="medical-profile__choice-grid medical-profile__choice-grid--symptoms">
                <div
                  v-for="symptom in symptoms"
                  :key="symptom"
                  class="portal-stack portal-stack--tight"
                >
                  <label
                    class="medical-profile__choice"
                    :class="{ 'medical-profile__choice--selected': form.answers.symptoms.includes(symptom) }"
                  >
                    <input
                      type="checkbox"
                      :checked="form.answers.symptoms.includes(symptom)"
                      class="medical-profile__choice-control"
                      @change="toggleSymptom(symptom)"
                    >
                    <span class="min-w-0">{{ t('medical.' + symptom) }}</span>
                  </label>
                  <div
                    v-if="form.answers.symptoms.includes(symptom)"
                    class="portal-stack portal-stack--tight"
                  >
                    <label
                      :for="`medical-symptom-score-${symptom}`"
                      class="portal-label"
                    >
                      {{ t('medical.painScore') }}
                    </label>
                    <input
                      :id="`medical-symptom-score-${symptom}`"
                      :value="symptomScore(symptom) ?? ''"
                      type="range"
                      min="0"
                      max="10"
                      step="1"
                      class="w-full"
                      @input="setSymptomScore(symptom, ($event.target as HTMLInputElement).value)"
                    >
                    <span class="portal-copy">
                      {{ symptomScore(symptom) === null ? t('medical.notSpecified') : `${symptomScore(symptom)} / 10` }}
                    </span>
                  </div>
                </div>
              </div>
              <p
                v-if="clientErrors.complaints"
                class="portal-error"
                role="alert"
              >
                {{ clientErrors.complaints }}
              </p>
            </fieldset>
          </section>
          <div
            v-for="field in fields"
            :key="field"
            :data-medical-field="field"
            class="portal-field min-w-0"
          >
            <template v-if="field === 'operations' || field === 'injuries'">
              <fieldset class="portal-stack min-w-0">
                <legend class="flex items-start justify-between gap-3">
                  <span class="portal-label">
                    {{ t('medical.' + field) }}
                    <span class="medical-profile__required">({{ t('medical.requiredField') }})</span>
                  </span>
                  <button
                    v-if="form.answers[field === 'operations' ? 'had_operations' : 'had_injuries']"
                    type="button"
                    class="portal-button portal-button--secondary"
                    @click="addHistoryEntry(field === 'operations' ? 'operation' : 'injury')"
                  >
                    {{ t(field === 'operations' ? 'medical.addOperation' : 'medical.addInjury') }}
                  </button>
                </legend>
                <div class="medical-profile__choice-grid">
                  <label
                    v-for="answer in [true, false]"
                    :key="String(answer)"
                    class="medical-profile__choice"
                    :class="{ 'medical-profile__choice--selected': form.answers[field === 'operations' ? 'had_operations' : 'had_injuries'] === answer }"
                  >
                    <input
                      v-model="form.answers[field === 'operations' ? 'had_operations' : 'had_injuries']"
                      type="radio"
                      :name="field"
                      :value="answer"
                      required
                      :aria-invalid="Boolean(clientErrors[field === 'operations' ? 'had_operations' : 'had_injuries'])"
                      :aria-describedby="clientErrors[field === 'operations' ? 'had_operations' : 'had_injuries'] ? `medical-${field}-answer-error` : undefined"
                      class="medical-profile__choice-control"
                      @change="setHistoryAnswer(field === 'operations' ? 'operation' : 'injury', form.answers[field === 'operations' ? 'had_operations' : 'had_injuries'] === true)"
                    >
                    <span>{{ t(answer ? 'medical.yes' : 'medical.no') }}</span>
                  </label>
                </div>
                <p
                  v-if="clientErrors[field === 'operations' ? 'had_operations' : 'had_injuries']"
                  :id="`medical-${field}-answer-error`"
                  class="portal-error"
                  role="alert"
                >
                  {{ clientErrors[field === 'operations' ? 'had_operations' : 'had_injuries'] }}
                </p>
                <div
                  v-if="form.answers[field === 'operations' ? 'had_operations' : 'had_injuries']"
                  :data-medical-history="field === 'operations' ? 'operation' : 'injury'"
                  class="portal-stack"
                >
                  <div
                    v-for="(entry, index) in historyFor(field === 'operations' ? 'operation' : 'injury')"
                    :key="entry.lineage_key || `${field}-${index}`"
                    class="portal-panel portal-panel--compact portal-stack"
                  >
                    <div class="flex items-start justify-between gap-3">
                      <span class="portal-label">{{ t(field === 'operations' ? 'medical.operation' : 'medical.injury') }} {{ index + 1 }}</span>
                      <button
                        type="button"
                        class="portal-button portal-button--secondary"
                        @click="removeHistoryEntry(entry)"
                      >
                        {{ t('medical.removeHistory') }}
                      </button>
                    </div>
                    <label
                      :for="`medical-${field}-year-${index}`"
                      class="portal-label"
                    >
                      {{ t('medical.year') }}
                    </label>
                    <p class="portal-copy">{{ t('medical.yearOptional') }}</p>
                    <input
                      :id="`medical-${field}-year-${index}`"
                      v-model.number="entry.year"
                      type="text"
                      inputmode="numeric"
                      pattern="[0-9]{4}"
                      maxlength="4"
                      class="portal-input"
                      :placeholder="t('medical.yearPlaceholder')"
                      :aria-invalid="Boolean(clientErrors[field])"
                      :aria-describedby="clientErrors[field] ? `medical-${field}-error` : undefined"
                      @input="syncHistory(); clearClientError(field)"
                    >
                    <label
                      :for="`medical-${field}-description-${index}`"
                      class="portal-label"
                    >
                      {{ t(field === 'operations' ? 'medical.operationDetails' : 'medical.injuryDetails') }}
                    </label>
                    <textarea
                      :id="`medical-${field}-description-${index}`"
                      v-model="entry.description"
                      rows="3"
                      maxlength="10000"
                      class="portal-input"
                      :aria-invalid="Boolean(clientErrors[field])"
                      :aria-describedby="clientErrors[field] ? `medical-${field}-error` : undefined"
                      @input="syncHistory(); clearClientError(field)"
                    />
                  </div>
                </div>
                <p
                  v-if="clientErrors[field]"
                  :id="`medical-${field}-error`"
                  class="portal-error"
                  role="alert"
                >
                  {{ clientErrors[field] }}
                </p>
              </fieldset>
            </template>
            <template v-else>
              <label
                :for="'medical-' + field"
                class="portal-label"
              >
                {{ t(field === 'complaints' ? 'medical.complaintsDetails' : 'medical.' + field) }}
                <span
                  v-if="field === 'goals'"
                  class="medical-profile__required"
                >({{ t('medical.requiredField') }})</span>
              </label>
              <label
                v-if="field === 'chronic_conditions'"
                class="portal-copy medical-profile__inline-choice"
              >
                <input
                  v-model="form.answers.no_chronic_conditions"
                  type="checkbox"
                  class="medical-profile__choice-control"
                >
                {{ t('medical.noChronic') }}
              </label>
              <textarea
                v-if="field !== 'chronic_conditions' || !form.answers.no_chronic_conditions"
                :id="'medical-' + field"
                v-model="form[field]"
                rows="3"
                maxlength="10000"
                :required="field === 'goals'"
                :placeholder="field === 'goals' ? t('medical.goalsPlaceholder') : undefined"
                :aria-invalid="Boolean(clientErrors[field])"
                :aria-describedby="clientErrors[field] ? `medical-${field}-error` : undefined"
                class="portal-input"
                @input="clearClientError(field)"
              />
              <p
                v-if="clientErrors[field]"
                :id="`medical-${field}-error`"
                class="portal-error"
                role="alert"
              >
                {{ clientErrors[field] }}
              </p>
            </template>
          </div>
          <section class="portal-panel portal-panel--compact portal-stack" aria-labelledby="medical-legal-heading">
            <h2
              id="medical-legal-heading"
              class="portal-label"
            >
              {{ t('medical.legalTitle') }}
            </h2>
            <p
              v-if="legalConfigurationRequired"
              class="portal-error"
              role="alert"
            >
              {{ t('medical.legalConfigurationRequired') }}
            </p>
            <LegalConsentChecklist
              v-else
              :documents="profile.legalDocuments"
              :values="consentValues"
              :marketing-value="false"
              :show-marketing="false"
              group-required-acceptance
              :required-groups="legalGroups"
              :required-acceptance-error="clientErrors.consents || form.errors.consents"
              @change="setConsent"
              @required-group-change="setConsentGroup"
            />
          </section>
          <MedicalAttachmentsUploader
            v-if="!profile.readFailed"
            :url="urls.upload"
            :materials="materials"
            @uploading="uploading = $event"
          />
          <p
            v-for="(error, key) in form.errors"
            :key="key"
            class="portal-error"
            role="alert"
          >
            {{ error }}
          </p>
          <p
            v-if="form.processing"
            role="status"
            class="portal-copy"
          >
            {{ t('medical.saving') }}
          </p>
          <p
            v-if="requestError"
            class="portal-error"
            role="alert"
          >
            {{ requestError }}
          </p>
          <button
            type="submit"
            :disabled="form.processing || uploading"
            :aria-busy="form.processing"
            class="portal-button portal-button--primary"
          >
            {{ t(form.processing ? 'medical.saving' : 'medical.confirm') }}
          </button>
        </form>
        <template v-else>
          <section
            v-if="profile.answers.symptoms?.length"
            class="portal-panel portal-panel--compact portal-stack medical-profile__assessment"
          >
            <h2 class="portal-label">
              {{ t('medical.complaints') }}
            </h2>
            <div class="portal-stack portal-stack--tight">
              <div
                v-for="symptom in profile.answers.symptoms"
                :key="symptom"
                class="flex items-center justify-between gap-3"
              >
                <span class="portal-copy break-words">{{ t('medical.' + symptom) }}</span>
                <span class="portal-copy whitespace-nowrap">
                  {{ savedSymptomScore(symptom) === null ? t('medical.notSpecified') : `${savedSymptomScore(symptom)} / 10` }}
                </span>
              </div>
            </div>
          </section>
          <section
            v-if="profile.fields.complaints"
            class="portal-panel portal-panel--compact portal-stack"
          >
            <h2 class="portal-label">
              {{ t('medical.complaintsDetails') }}
            </h2>
            <p class="portal-copy whitespace-pre-wrap break-words">
              {{ profile.fields.complaints }}
            </p>
          </section>
          <section
            v-if="historicalPains.length"
            class="portal-panel portal-panel--compact portal-stack"
          >
            <h2 class="portal-label">
              {{ t('medical.historicalPains') }}
            </h2>
            <div
              v-for="pain in historicalPains"
              :key="pain.lineage_key || `pain-${pain.id || pain.complaint_definition_id}`"
              class="flex items-center justify-between gap-3"
            >
              <span class="portal-copy break-words">{{ pain.name }}</span>
              <span class="portal-copy whitespace-nowrap">{{ pain.score === null ? t('medical.notSpecified') : `${pain.score} / 10` }}</span>
            </div>
          </section>
          <section
            v-if="hasHistory"
            class="portal-panel portal-panel--compact portal-stack"
          >
            <h2 class="portal-label">
              {{ t('medical.history') }}
            </h2>
            <div
              v-for="type in ['operation', 'injury']"
              :key="type"
              class="portal-stack"
            >
              <template v-if="profile.historyEntries.some((entry) => entry.type === type)">
                <h3 class="portal-label">
                  {{ t(type === 'operation' ? 'medical.operations' : 'medical.injuries') }}
                </h3>
                <div
                  v-for="entry in profile.historyEntries.filter((item) => item.type === type)"
                  :key="entry.lineage_key || entry.id"
                  class="flex items-start justify-between gap-3"
                >
                  <span class="portal-copy break-words">{{ entry.description }}</span>
                  <span class="portal-copy whitespace-nowrap">{{ entry.year === null ? t('medical.notSpecified') : entry.year }}</span>
                </div>
              </template>
              <template v-else-if="profile.fields[type === 'operation' ? 'operations' : 'injuries']">
                <h3 class="portal-label">
                  {{ t(type === 'operation' ? 'medical.operations' : 'medical.injuries') }}
                </h3>
                <p class="portal-copy whitespace-pre-wrap break-words">
                  {{ profile.fields[type === 'operation' ? 'operations' : 'injuries'] }}
                </p>
              </template>
            </div>
          </section>
          <dl class="portal-stack">
            <div
              v-for="field in viewFields"
              :key="field"
            >
              <dt class="portal-label">
                {{ t('medical.' + field) }}
              </dt>
              <dd class="portal-copy whitespace-pre-wrap break-words">
                {{ displayField(field) }}
              </dd>
            </div>
          </dl>
          <button
            type="button"
            class="portal-button portal-button--primary"
            @click="editing = true"
          >
            {{ t('medical.edit') }}
          </button>
        </template>
      </template>
      <MedicalAttachmentsUploader
        v-if="!profile.readFailed && !editing"
        :url="urls.upload"
        :materials="materials"
        @uploading="uploading = $event"
      />
      <Link
        :href="returnUrl"
        :aria-disabled="uploading"
        class="portal-button portal-button--secondary"
        @click="uploading && $event.preventDefault()"
      >
        {{ t(returnLabelKey) }}
      </Link>
    </section>
  </AppShell>
</template>
