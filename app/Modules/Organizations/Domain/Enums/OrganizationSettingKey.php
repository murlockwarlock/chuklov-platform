<?php

namespace App\Modules\Organizations\Domain\Enums;

enum OrganizationSettingKey: string
{
    case DefaultLanguage = 'default_language';
    case DefaultTimezone = 'default_timezone';
    case BookingLeadTimeMinutes = 'booking_lead_time_minutes';
    case BookingCancellationCutoffMinutes = 'booking_cancellation_cutoff_minutes';
    case B2bSalesCallDurationMinutes = 'b2b_sales_call_duration_minutes';
    case B2bZoomHostLicensed = 'b2b_zoom_host_licensed';
    case HomeVisitTransportDepositAmountMinor = 'home_visit_transport_deposit_amount_minor';
    case HomeVisitTransportDepositCurrency = 'home_visit_transport_deposit_currency';
    case HomeVisitOccupiedBufferMinutes = 'home_visit_occupied_buffer_minutes';
    case OfficeLocation = 'office_location';
    case CompanionContextFirstExchanges = 'companion_context_first_exchanges';
    case CompanionContextRecentExchanges = 'companion_context_recent_exchanges';
    case TrackerFreeMode = 'tracker_free_mode';
    case TrackerEnabled = 'tracker_enabled';
    case OnlineConsultationServiceId = 'online_consultation_service_id';
    case PatientNotificationRecipients = 'patient_notification_recipients';
    case RoadMapAvailabilityMode = 'road_map_availability_mode';
    case ClientSegmentNewDays = 'client_segment_new_days';
    case ClientSegmentRegularCompletedVisits = 'client_segment_regular_completed_visits';
    case ClientSegmentDormantDays = 'client_segment_dormant_days';
    case ClientSegmentSleepingDays = 'client_segment_sleeping_days';
    case ClientSegmentWarmLeadServiceIds = 'client_segment_warm_lead_service_ids';
    case ClientSegmentWarmLeadTargetServiceIds = 'client_segment_warm_lead_target_service_ids';
    case ClientSegmentPenaltyTag = 'client_segment_penalty_tag';
    case AnalyticsTherapyEffectivenessFormulaReference = 'analytics_therapy_effectiveness_formula_reference';
    case AnalyticsLtvPercentFormulaReference = 'analytics_ltv_percent_formula_reference';
    case MedicalAudioAllowedMimeTypes = 'medical_audio_allowed_mime_types';
    case MedicalAudioBusinessMaxBytes = 'medical_audio_business_max_bytes';
    case MedicalVitalsThresholds = 'medical_vitals_thresholds';
    case MedicalGeneralFileBusinessMaxBytes = 'medical_general_file_business_max_bytes';
    case AnalyticsAiNewTagCandidatesEnabled = 'analytics_ai_new_tag_candidates_enabled';
    case AnalyticsAiAutomaticTagSuggestionsEnabled = 'analytics_ai_automatic_tag_suggestions_enabled';
    case AnalyticsAgeRanges = 'analytics_age_ranges';
    case AnalyticsPurchaseGroups = 'analytics_purchase_groups';
    case AnalyticsSessionAxisSemantics = 'analytics_session_axis_semantics';
    case ServiceCategories = 'service_categories';

    public function type(): OrganizationSettingType
    {
        return match ($this) {
            self::BookingLeadTimeMinutes,
            self::BookingCancellationCutoffMinutes,
            self::B2bSalesCallDurationMinutes,
            self::HomeVisitTransportDepositAmountMinor,
            self::HomeVisitOccupiedBufferMinutes,
            self::CompanionContextFirstExchanges,
            self::CompanionContextRecentExchanges,
            self::OnlineConsultationServiceId,
            self::ClientSegmentNewDays,
            self::ClientSegmentRegularCompletedVisits,
            self::ClientSegmentDormantDays,
            self::ClientSegmentSleepingDays => OrganizationSettingType::Integer,
            self::MedicalAudioBusinessMaxBytes,
            self::MedicalGeneralFileBusinessMaxBytes => OrganizationSettingType::Integer,
            self::B2bZoomHostLicensed,
            self::TrackerFreeMode,
            self::TrackerEnabled,
            self::AnalyticsAiNewTagCandidatesEnabled,
            self::AnalyticsAiAutomaticTagSuggestionsEnabled => OrganizationSettingType::Boolean,
            default => OrganizationSettingType::String,
        };
    }
}
