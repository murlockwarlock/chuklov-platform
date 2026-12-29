<?php

namespace App\Modules\ClientPortal\Application;

use App\Modules\Identity\Application\ProfileReferenceData;
use App\Modules\Identity\Application\UpdateClientProfileFromPortal;
use App\Modules\Identity\Domain\Models\Client;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class SaveBookingPersonalData
{
    public const FIELDS = ['first_name', 'last_name', 'middle_name', 'gender', 'birth_date', 'country', 'city', 'phone', 'email'];

    public function __construct(private UpdateClientProfileFromPortal $profiles, private ProfileReferenceData $reference) {}

    /** @param array<string, mixed>|null $data */
    public function intentHash(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }
        $ordered = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $ordered[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
            }
        }

        return hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed>|null $data */
    public function handle(Client $client, ?array $data): void
    {
        $maximumBirthDate = now()->subYears(14)->toDateString();
        $current = $client->only(self::FIELDS);
        $current['birth_date'] = $client->birth_date?->toDateString();
        $data = array_intersect_key($data ?? [], array_flip(self::FIELDS));
        $personal = $current;
        foreach ($data as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if (($value === null || $value === '') && filled($current[$field] ?? null)) {
                continue;
            }
            $personal[$field] = $value;
        }
        $validated = Validator::make(['personal_data' => $personal], [
            'personal_data.first_name' => ['nullable', 'string', 'max:100'],
            'personal_data.last_name' => ['nullable', 'string', 'max:100'],
            'personal_data.middle_name' => ['nullable', 'string', 'max:100'],
            'personal_data.gender' => ['nullable', 'in:MALE,FEMALE'],
            'personal_data.birth_date' => ['nullable', 'date_format:Y-m-d', "before_or_equal:$maximumBirthDate"],
            'personal_data.country' => ['nullable', 'string', 'max:100'],
            'personal_data.city' => ['nullable', 'string', 'max:100'],
            'personal_data.phone' => ['nullable', 'string', 'max:32'],
            'personal_data.email' => ['nullable', 'email', 'max:320'],
        ], [
            'required' => __('Заполните поле «:attribute».'),
            'string' => __('Проверьте поле «:attribute».'),
            'in' => __('Проверьте поле «:attribute».'),
            'date_format' => __('Проверьте поле «:attribute».'),
            'before_or_equal' => __('Клиенту должно быть не менее 14 лет.'),
            'email' => __('Проверьте поле «:attribute».'),
            'max' => __('Проверьте поле «:attribute».'),
        ], [
            'personal_data.first_name' => __('Имя'), 'personal_data.last_name' => __('Фамилия'),
            'personal_data.middle_name' => __('Отчество'), 'personal_data.gender' => __('Пол'),
            'personal_data.birth_date' => __('Дата рождения'), 'personal_data.country' => __('Страна'),
            'personal_data.city' => __('Город'), 'personal_data.phone' => __('Номер телефона'), 'personal_data.email' => __('E-mail'),
        ])->validate()['personal_data'];
        try {
            if (filled($validated['phone'] ?? null)) {
                $validated['phone'] = $this->reference->phone($validated['phone'], $validated['country']);
            }
            $this->profiles->handleForBooking($client, $validated, self::FIELDS);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors['personal_data.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }
}
