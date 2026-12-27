<?php

namespace App\Modules\Feedback\Application;

use App\Models\User;
use App\Modules\Feedback\Domain\Models\FeedbackConfiguration;
use App\Modules\Feedback\Domain\Models\FeedbackReviewDestination;
use App\Modules\Feedback\Domain\Models\FeedbackTheme;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Security\Application\RecordAuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveFeedbackConfiguration
{
    public function __construct(
        private readonly OrganizationContext $context,
        private readonly OrganizationAuthorizer $authorizer,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<array-key, mixed>  $reviewDestinations
     * @param  array<array-key, mixed>|null  $feedbackThemes
     */
    public function handle(
        User $actor,
        bool $enabled,
        int $positiveThreshold,
        bool $lowScoreFeedbackRequired,
        ?string $reviewUrlRu,
        ?string $reviewUrlEn,
        array $reviewDestinations = [],
        ?array $feedbackThemes = null,
        ?string $positiveReviewTextRu = null,
        ?string $positiveReviewTextEn = null,
    ): FeedbackConfiguration {
        $organization = $this->context->organization();
        $this->authorizer->authorize($actor, $organization, OrganizationPermission::ManageSettings);

        if ($positiveThreshold < 1 || $positiveThreshold > 10) {
            throw ValidationException::withMessages(['positive_threshold' => 'Порог должен быть от 1 до 10.']);
        }

        $reviewUrlRu = $this->url($reviewUrlRu, 'review_url_ru');
        $reviewUrlEn = $this->url($reviewUrlEn, 'review_url_en');
        $positiveReviewTextRuProvided = $positiveReviewTextRu !== null;
        $positiveReviewTextEnProvided = $positiveReviewTextEn !== null;
        $positiveReviewTextRu = $this->text($positiveReviewTextRu, 'positive_review_text_ru');
        $positiveReviewTextEn = $this->text($positiveReviewTextEn, 'positive_review_text_en');
        $reviewDestinations = $this->destinations($reviewDestinations);
        $feedbackThemes = $feedbackThemes === null ? null : $this->themes($feedbackThemes);

        return DB::transaction(function () use ($organization, $actor, $enabled, $positiveThreshold, $lowScoreFeedbackRequired, $reviewUrlRu, $reviewUrlEn, $positiveReviewTextRuProvided, $positiveReviewTextEnProvided, $positiveReviewTextRu, $positiveReviewTextEn, $reviewDestinations, $feedbackThemes): FeedbackConfiguration {
            $configuration = FeedbackConfiguration::query()
                ->where('organization_id', $organization->getKey())
                ->lockForUpdate()
                ->first();

            if (! $configuration instanceof FeedbackConfiguration) {
                $configuration = new FeedbackConfiguration;
                $configuration->forceFill(['organization_id' => $organization->getKey()]);
            }

            $configuration->forceFill([
                'enabled' => $enabled,
                'positive_threshold' => $positiveThreshold,
                'low_score_feedback_required' => $lowScoreFeedbackRequired,
                'review_url_ru' => $reviewUrlRu,
                'review_url_en' => $reviewUrlEn,
                'positive_review_text_ru' => $positiveReviewTextRuProvided ? $positiveReviewTextRu : $configuration->positive_review_text_ru,
                'positive_review_text_en' => $positiveReviewTextEnProvided ? $positiveReviewTextEn : $configuration->positive_review_text_en,
            ])->save();
            FeedbackReviewDestination::query()
                ->where('organization_id', $organization->getKey())
                ->delete();
            foreach ($reviewDestinations as $destination) {
                $reviewDestination = new FeedbackReviewDestination;
                $reviewDestination->forceFill([
                    'organization_id' => $organization->getKey(),
                    'label' => $destination['label'],
                    'url' => $destination['url'],
                    'is_active' => $destination['is_active'],
                    'sort_order' => $destination['sort_order'],
                ])->save();
            }
            if ($feedbackThemes !== null) {
                $themeNames = [];
                foreach ($feedbackThemes as $theme) {
                    $model = FeedbackTheme::query()
                        ->where('organization_id', $organization->getKey())
                        ->where('name', $theme['name'])
                        ->lockForUpdate()
                        ->first() ?? new FeedbackTheme;
                    $model->forceFill([
                        'organization_id' => $organization->getKey(),
                        'name' => $theme['name'],
                        'group_name' => $theme['group_name'],
                        'is_active' => $theme['is_active'],
                        'sort_order' => $theme['sort_order'],
                    ])->save();
                    $themeNames[] = $theme['name'];
                }
                $inactiveThemes = FeedbackTheme::query()
                    ->where('organization_id', $organization->getKey())
                    ->when($themeNames !== [], fn ($query) => $query->whereNotIn('name', $themeNames))
                    ->lockForUpdate()
                    ->get();
                foreach ($inactiveThemes as $inactiveTheme) {
                    $inactiveTheme->forceFill(['is_active' => false])->save();
                }
            }
            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'feedback.configuration.updated',
                targetType: FeedbackConfiguration::class,
                targetId: (string) $configuration->getKey(),
                metadata: [
                    'enabled' => $enabled,
                    'positive_threshold' => $positiveThreshold,
                    'low_score_feedback_required' => $lowScoreFeedbackRequired,
                    'review_url_ru_set' => $reviewUrlRu !== null,
                    'review_url_en_set' => $reviewUrlEn !== null,
                    'positive_review_text_ru_set' => $positiveReviewTextRuProvided ? $positiveReviewTextRu !== null : $configuration->positive_review_text_ru !== null,
                    'positive_review_text_en_set' => $positiveReviewTextEnProvided ? $positiveReviewTextEn !== null : $configuration->positive_review_text_en !== null,
                    'review_destinations_count' => count($reviewDestinations),
                    'feedback_theme_count' => $feedbackThemes === null ? null : count($feedbackThemes),
                ],
            );

            return $configuration->refresh();
        });
    }

    private function url(?string $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > 2048) {
            throw ValidationException::withMessages([$field => 'Ссылка слишком длинная.']);
        }

        $parts = parse_url($value);

        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            throw ValidationException::withMessages([$field => 'Укажите обычную HTTPS-ссылку.']);
        }

        return $value;
    }

    private function text(?string $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > 500) {
            throw ValidationException::withMessages([$field => 'Текст слишком длинный.']);
        }

        return $value;
    }

    /** @param array<array-key, mixed> $values
     * @return list<array{label: string, url: string, is_active: bool, sort_order: int}>
     */
    private function destinations(array $values): array
    {
        $destinations = [];
        foreach (array_values($values) as $index => $value) {
            if (! is_array($value)) {
                throw ValidationException::withMessages(['review_destinations' => 'Проверьте площадки для отзывов.']);
            }
            $label = trim((string) ($value['label'] ?? ''));
            if ($label === '' || mb_strlen($label) > 160) {
                throw ValidationException::withMessages(['review_destinations' => 'Укажите название площадки.']);
            }
            $url = $this->url(is_string($value['url'] ?? null) ? $value['url'] : null, 'review_destinations');
            if ($url === null) {
                throw ValidationException::withMessages(['review_destinations' => 'Для площадки нужна HTTPS-ссылка.']);
            }
            $sortOrder = filter_var($value['sort_order'] ?? $value['sortOrder'] ?? $index, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($sortOrder === false) {
                throw ValidationException::withMessages(['review_destinations' => 'Порядок площадки указан неверно.']);
            }
            $destinations[] = [
                'label' => $label,
                'url' => $url,
                'is_active' => (bool) ($value['is_active'] ?? $value['isActive'] ?? true),
                'sort_order' => (int) $sortOrder,
            ];
        }

        return $destinations;
    }

    /** @param array<array-key, mixed> $values
     * @return list<array{name: string, group_name: string|null, is_active: bool, sort_order: int}>
     */
    private function themes(array $values): array
    {
        $themes = [];
        $names = [];
        foreach (array_values($values) as $index => $value) {
            if (! is_array($value)) {
                throw ValidationException::withMessages(['feedback_themes' => 'Проверьте темы обратной связи.']);
            }
            $name = trim((string) ($value['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255 || isset($names[$name])) {
                throw ValidationException::withMessages(['feedback_themes' => 'Названия тем должны быть заполнены и уникальны.']);
            }
            $names[$name] = true;
            $sortOrder = filter_var($value['sort_order'] ?? $value['sortOrder'] ?? $index, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($sortOrder === false) {
                throw ValidationException::withMessages(['feedback_themes' => 'Порядок темы указан неверно.']);
            }
            $themes[] = [
                'name' => $name,
                'group_name' => filled($value['group_name'] ?? $value['groupName'] ?? null) ? trim((string) ($value['group_name'] ?? $value['groupName'])) : null,
                'is_active' => (bool) ($value['is_active'] ?? $value['isActive'] ?? true),
                'sort_order' => (int) $sortOrder,
            ];
        }

        return $themes;
    }
}
