<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Enums\MedicalTestType;

final class MedicalStage1BCatalogPreset
{
    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $definitions = [
            self::definition(1, 'Myotatic reflex, shoulder flexor', MedicalTestType::T1, 'main', [
                'rows' => self::testOneRows(),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 21,
            ]),
            self::definition(2, 'Visual body and posture diagnosis', MedicalTestType::T10, 'main', [
                'rows' => [
                    ...self::rows(['Голова', 'Плечи', 'Лопатки', 'Таз', 'Колени', 'Стопы', 'Ось тела'], 'front'),
                    ...self::visualSideRows(),
                    ...self::rows(['Голова', 'Плечи', 'Лопатки', 'Позвоночник', 'Таз', 'Колени', 'Ахилловы сухожилия', 'Голень и стопа'], 'back'),
                ],
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(3, 'Shoulder standing test', MedicalTestType::T1, 'main', [
                'rows' => self::sideRows('Плечо, рука в сторону', 'shoulder'),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 23,
            ]),
            self::definition(4, 'Scapula standing test', MedicalTestType::T1, 'main', [
                'rows' => self::sideRows('Лопатка, руки под 90 градусов', 'scapula'),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 23,
            ]),
            self::definition(5, 'Gait pattern', MedicalTestType::T1, 'main', [
                'rows' => self::rows(['Правая нога + правая рука', 'Правая нога + левая рука', 'Левая нога + левая рука', 'Левая нога + правая рука'], 'gait'),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 23,
            ]),
            self::definition(6, 'Push provocation tests', MedicalTestType::T1, 'main', [
                'rows' => self::sideRowsForLabels(['Основание черепа', 'Плечи', 'Лопатки', 'Диафрагма', 'Таз', 'Тазобедренный сустав'], 'push'),
                'tone_options' => ['normal', 'hypotone', 'hypertone'],
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(7, 'Body palpation', MedicalTestType::T3, 'main', [
                'rows' => [
                    ...self::rows(array_map(static fn (int $n): string => 'Шейный сегмент C'.$n, range(0, 8)), 'neck'),
                    ...self::rows(array_map(static fn (int $n): string => 'Грудной сегмент Th'.$n, range(1, 12)), 'thoracic'),
                    ...self::rows(array_map(static fn (int $n): string => 'Поясничный сегмент L'.$n, range(1, 5)), 'lumbar'),
                    ...self::sideRowsForLabels(array_map(static fn (int $n): string => 'Седалищный нерв, точка '.$n, range(1, 7)), 'sciatic'),
                    ...self::sideRowsForLabels(['ППМ'], 'ppm'),
                ],
                'finding_options' => ['shift_right', 'shift_left', 'spasm'],
                'source_cause_slots' => 0,
            ]),
            self::definition(8, 'Myozonal test', MedicalTestType::T4, 'specialized', [
                'rows' => self::rows(['Основание черепа', 'ШГП', 'ГПП', 'ПКП'], 'formula', ['choices' => ['L', 'R']]),
                'rules' => [
                    'allowed_sequences' => [['L', 'R', 'L', 'R'], ['R', 'L', 'R', 'L']],
                    'broken_transition_count' => true,
                    'myozonal_max_regions' => 2,
                ],
                'source_cause_slots' => 0,
            ]),
            self::definition(9, 'Global pain-point test', MedicalTestType::T5, 'main', [
                'subtests' => [
                    ['key' => '9.1', 'label' => 'Позиционные проверки', 'type' => MedicalTestType::T5->value, 'rows' => self::rows(['Стоя, R', 'Стоя, L', 'Сидя', 'Лёжа', 'Лёжа, рот открыт', 'Лёжа, зубы сжаты'], 'position')],
                    ['key' => '9.2', 'label' => 'Болевые зоны и провокации', 'type' => MedicalTestType::T6->value, 'rows' => self::rows(array_map(static fn (int $n): string => 'Зона '.$n, range(1, 12)), 'region'), 'provoking_points' => self::rows(array_map(static fn (int $n): string => 'Провоцирующая точка '.$n, range(1, 14)), 'point')],
                ],
                'movement_options' => ['standing', 'bending', 'rising_from_chair', 'walking', 'rest'],
                'source_cause_slots' => 0,
            ]),
            self::definition(10, 'Sitting traction test', MedicalTestType::T8, 'specialized', [
                'rows' => self::rows(['ШОП', 'ГОП', 'ПОП'], 'department'),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true, 'tone_violation' => ['hypotone', 'гипотонус'], 'warning_on_hypotone' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(11, 'Neck method computer', MedicalTestType::T2, 'specialized', ['source_cause_slots' => 25]),
            self::definition(12, 'Lumbar method computer', MedicalTestType::T2, 'specialized', ['source_cause_slots' => 27]),
            self::definition(13, 'Pelvis method computer', MedicalTestType::T2, 'specialized', ['source_cause_slots' => 26]),
            self::definition(14, 'Sacrum method computer', MedicalTestType::T2, 'specialized', ['source_cause_slots' => 17]),
            self::definition(15, 'Body diaphragms', MedicalTestType::T1, 'specialized', [
                'subtests' => [
                    ['key' => '15.1', 'label' => 'Тазовая диафрагма', 'rows' => self::sideRows('Тазовая диафрагма', 'pelvic')],
                    ['key' => '15.2', 'label' => 'ГБД и ноги', 'type' => MedicalTestType::T5->value, 'rows' => self::methodYesNoRows()],
                    ['key' => '15.3', 'label' => 'Грудная диафрагма', 'rows' => self::sideRows('Грудная диафрагма', 'thoracic')],
                ],
                'source_cause_slots' => 0,
            ]),
            self::definition(16, 'Lumbar/sacral nerve compression', MedicalTestType::T7, 'specialized', [
                'rows' => self::muscleRows(['L1-L2', 'L2-L4', 'L5-S1', 'L5', 'S1-S2']),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(17, 'Neck nerve compression', MedicalTestType::T7, 'specialized', [
                'rows' => self::muscleRows(['C1-C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'Th1']),
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(18, 'Cervical spinal-cord compression', MedicalTestType::T5, 'specialized', [
                'rows' => [
                    ...self::sideRowsForLabels(['Квадрицепс', 'Трицепс'], 'sitting'),
                    ...self::rows(['Подбородок к шее'], 'lying'),
                ],
                'safety_marker_text' => 'Жёсткие манипуляции, особенно с шеей, запрещены',
                'source_cause_slots' => 0,
            ]),
            self::definition(19, 'Dura-mater twisting', MedicalTestType::T2, 'specialized', [
                'subtests' => [
                    ['key' => '19.1', 'label' => 'Метод-компьютер', 'type' => MedicalTestType::T2->value, 'source_cause_slots' => 10],
                    ['key' => '19.2', 'label' => 'Скручивание грудной клетки', 'type' => MedicalTestType::T5->value, 'rows' => self::rows(['Вправо', 'Влево'], 'twist')],
                    ['key' => '19.3', 'label' => 'Неврологические тесты', 'type' => MedicalTestType::T5->value, 'rows' => self::rows(['Тест 1', 'Тест 2', 'Тест 3', 'Тест 4'], 'neurology')],
                ],
                'violation_types' => ['механическое', 'информационное'],
                'source_cause_slots' => 0,
            ]),
            self::definition(20, 'Myofascial chains', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(['Глубокая', 'Латеральная', 'Передняя', 'Задняя', 'Спиральная'], 'chain'),
                'priority_options' => ['deep', 'lateral', 'front', 'back', 'spiral'],
                'source_cause_slots' => 0,
            ]),
            self::definition(21, 'TMJ method computer', MedicalTestType::T2, 'specialized', ['source_cause_slots' => 12]),
            self::definition(22, 'Skull method computer', MedicalTestType::T2, 'specialized', [
                'rows' => array_map(static fn (array $row): array => [...$row, 'input_mode' => 'finding_list', 'index_enabled' => false], self::rows(['Лобная кость', 'Теменные кости', 'Височные кости', 'Затылочная кость', 'Клиновидная кость', 'Решётчатая кость', 'Носовые кости', 'Скуловые кости'], 'bone')),
                'index_enabled' => false,
                'source_cause_slots' => 4,
            ]),
            self::definition(23, 'Abdominal muscles', MedicalTestType::T1, 'specialized', [
                'rows' => [
                    ...self::rows(['Прямая мышца живота'], 'rectus'),
                    ...self::sideRowsForLabels(['Наружная косая мышца'], 'external_oblique'),
                    ...self::sideRowsForLabels(['Внутренняя косая мышца'], 'internal_oblique'),
                ],
                'source_cause_slots' => 0,
            ]),
            self::definition(24, 'Pelvic muscles', MedicalTestType::T1, 'specialized', [
                'rows' => [
                    ...self::sideRowsForLabels(['Большая ягодичная мышца'], 'gluteus'),
                    ...self::sideRowsForLabels(['Тазовая диафрагма, задний пучок', 'Тазовая диафрагма, средний пучок', 'Тазовая диафрагма, передний пучок'], 'pelvic_diaphragm'),
                    ...self::sideRowsForLabels(['Грушевидная мышца'], 'piriformis'),
                    ...self::sideRowsForLabels(['Близнецовые мышцы'], 'gemelli'),
                ],
                'source_cause_slots' => 0,
            ]),
            self::definition(25, 'Biomechanical mobility tests', MedicalTestType::T9, 'main', [
                'subtests' => [
                    ['key' => '25.1', 'label' => 'Колени', 'type' => MedicalTestType::T9->value, 'rows' => self::sideRows('Колени', 'knees')],
                    ['key' => '25.2', 'label' => 'Тазобедренные суставы', 'type' => MedicalTestType::T9->value, 'rows' => self::sideRows('Тазобедренные суставы', 'hips')],
                    ['key' => '25.3', 'label' => 'Плечи', 'type' => MedicalTestType::T9->value, 'rows' => self::sideRows('Плечи', 'shoulders')],
                    ['key' => '25.4', 'label' => 'Локти', 'type' => MedicalTestType::T9->value, 'rows' => self::sideRows('Локти', 'elbows')],
                    ['key' => '25.5', 'label' => 'Лопатки', 'type' => MedicalTestType::T9->value, 'rows' => self::sideRows('Лопатки', 'scapulae')],
                    ['key' => '25.6', 'label' => 'Наклон поясницы', 'type' => MedicalTestType::T9->value, 'rows' => self::rows(['Наклон вперёд', 'Наклон назад', 'Наклон вправо', 'Наклон влево'], 'lumbar_bend', ['angle_enabled' => true])],
                    ['key' => '25.7', 'label' => 'Голеностоп', 'type' => MedicalTestType::T9->value, 'rows' => array_map(static fn (array $row): array => [...$row, 'input_mode' => 'yesno', 'answer_options' => ['normal' => 'Норма', 'abnormal' => 'Не норма'], 'angle_enabled' => false], self::sideRows('Голеностоп', 'ankle'))],
                ],
                'rules' => ['index_violation' => [1, 2, 3], 'zero_is_normal' => true, 'angle_min' => 0, 'angle_max' => 180, 'ankle_sides' => true, 'forward_bend_without_side' => true],
                'source_cause_slots' => 0,
            ]),
            self::definition(26, 'Vagus nerve', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(array_map(static fn (int $n): string => 'Локация '.$n, range(1, 18)), 'vagus'),
                'source_cause_slots' => 0,
            ]),
            self::definition(27, 'Phrenic nerve', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(array_map(static fn (int $n): string => 'Локация '.$n, range(1, 9)), 'phrenic'),
                'source_cause_slots' => 0,
            ]),
            self::definition(28, 'Internal organs', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(array_map(static fn (int $n): string => 'Орган '.$n, range(1, 34)), 'organ'),
                'source_cause_slots' => 10,
            ]),
            self::definition(29, 'Psychosomatics', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(array_map(static fn (int $n): string => 'Позиция '.$n, range(1, 9)), 'psychosomatic'),
                'feelings' => self::rows(array_map(static fn (int $n): string => 'Чувство '.$n, range(1, 16)), 'feeling'),
                'source_cause_slots' => 0,
            ]),
            self::definition(30, 'Thin plane', MedicalTestType::T11, 'specialized', [
                'rows' => self::rows(array_map(static fn (int $n): string => 'Позиция '.$n, range(1, 11)), 'thin_plane'),
                'source_cause_slots' => 0,
            ]),
            self::definition(31, 'Energy structures', MedicalTestType::T12, 'main', [
                'default_subtests' => ['31.1'],
                'subtests' => [
                    ['key' => '31.1', 'label' => 'Энергетический потенциал', 'type' => MedicalTestType::T12->value, 'range' => ['min' => 0, 'max' => 1000]],
                    ['key' => '31.2', 'label' => 'Чакры', 'type' => MedicalTestType::T12->value, 'rows' => self::rows(array_map(static fn (int $n): string => 'Чакра '.$n, range(1, 7)), 'chakra')],
                    ['key' => '31.3', 'label' => 'Тор-поле', 'type' => MedicalTestType::T12->value, 'choices' => ['R', 'L']],
                ],
                'rules' => ['energy_threshold' => null, 'normal_tor_direction' => 'R', 'chakra_violation' => true],
                'source_cause_slots' => 5,
            ]),
            self::definition(32, 'Orthopedic mobility probes', MedicalTestType::T13, 'specialized', [
                'subtests' => [
                    ['key' => '32.1', 'label' => 'Отто', 'type' => MedicalTestType::T13->value, 'rows' => self::measurementPhaseRows('otto', 'Отто', 'cm')],
                    ['key' => '32.2', 'label' => 'Шобер', 'type' => MedicalTestType::T13->value, 'rows' => self::measurementPhaseRows('schober', 'Шобер', 'cm')],
                    ['key' => '32.3', 'label' => 'Томайер', 'type' => MedicalTestType::T13->value, 'rows' => self::measurementRows('tomayer', 'Томайер', [], ['cm'], [])],
                    ['key' => '32.4', 'label' => 'Ласег', 'type' => MedicalTestType::T13->value, 'rows' => self::measurementRows('lasegue', 'Ласег', ['R', 'L'], ['degree'], [])],
                    ['key' => '32.5', 'label' => 'Патрик', 'type' => MedicalTestType::T13->value, 'rows' => self::measurementRows('patrick', 'Патрик', ['R', 'L'], ['degree'], [])],
                ],
                'measurement_units' => ['cm', 'degree'],
                'movement_phases' => ['flexion', 'extension'],
                'answer_options' => ['yes', 'no'],
                'rules' => [
                    'index_violation' => [1, 2, 3],
                    'classification_enabled' => false,
                ],
                'knowledge' => [
                    'technique' => null,
                    'norms' => [
                        'Отто, сгибание: норма, прирост 4 см и больше; индекс 1-2, прирост 2-3 см; индекс 3, прирост меньше 2 см.',
                        'Шобер, сгибание: норма, прирост 4-5 см; индекс 1-2, прирост 2-3 см; индекс 3, прирост меньше 2 см.',
                        'Томайер: норма, 0 см; индекс 1-2, 1-10 см; индекс 3, больше 10 см. Отрицательное значение отмечается как повышенная гибкость.',
                        'Ласег: норма, угол больше 60 градусов; индекс 1-2, 30-60 градусов; индекс 3, меньше 30 градусов.',
                        'Патрик: числовая норма не задана, индекс подтверждает мастер.',
                    ],
                    'interpretation' => null,
                ],
                'source_cause_slots' => 0,
            ]),
            self::definition(33, 'Entities', MedicalTestType::T11, 'specialized', [
                'record_mode' => 'entity_records',
                'entity_location_options' => [
                    'Чакра 1',
                    'Чакра 2',
                    'Чакра 3',
                    'Чакра 4',
                    'Чакра 5',
                    'Чакра 6',
                    'Чакра 7',
                    'Тонкие тела',
                ],
                'entity_type_options' => ['Демоны', 'Бесы', 'Лярвы', 'Неприкаянные души'],
                'entity_tor_options' => ['R' => 'Вправо', 'L' => 'Влево'],
                'general_index_enabled' => false,
                'source_cause_slots' => 0,
            ]),
            self::definition(34, 'First cervical vertebra', MedicalTestType::T11, 'specialized', [
                'rows' => [[
                    'key' => 'c1_tags',
                    'label' => 'Отметки теста',
                    'input_mode' => 'finding_list',
                    'index_enabled' => false,
                    'finding_enabled' => false,
                    'answer_enabled' => false,
                    'tag_selection_enabled' => true,
                ]],
                'tag_source' => 'problem_tags',
                'tag_names' => array_values(self::firstCervicalTags()),
                'source_cause_slots' => 0,
            ]),
            self::definition(35, 'Test by request for violations', MedicalTestType::T5, 'main', [
                'rows' => array_map(
                    static fn (string $key, string $label): array => [
                        'key' => $key,
                        'label' => $label,
                        'input_mode' => 'yesno',
                        'answer_options' => ['no' => 'Нет', 'yes' => 'Да'],
                        'index_enabled' => false,
                    ],
                    array_keys(self::violationDirections()),
                    array_values(self::violationDirections()),
                ),
                'answer_options' => ['no' => 'Нет', 'yes' => 'Да'],
                'hypothesis_enabled' => true,
                'general_index_enabled' => false,
                'specialized_test_suggestions' => self::specializedTestSuggestions(),
                'source_cause_slots' => 0,
            ]),
            self::definition(38, 'Wave test', MedicalTestType::T5, 'specialized', [
                'rows' => array_map(
                    static fn (string $key, string $label): array => [
                        'key' => $key,
                        'label' => $label,
                        'input_mode' => 'yesno',
                        'answer_options' => ['no' => 'Нет', 'yes' => 'Да'],
                        'index_enabled' => false,
                    ],
                    array_keys(self::waveCategories()),
                    array_values(self::waveCategories()),
                ),
                'answer_options' => ['no' => 'Нет', 'yes' => 'Да'],
                'staff_medication_note_enabled' => true,
                'general_index_enabled' => false,
                'rules' => ['evaluation_enabled' => false],
                'source_cause_slots' => 0,
            ]),
        ];

        $byKey = [];
        foreach ($definitions as $definition) {
            $byKey[(string) $definition['key']] = $definition;
        }

        $names = [
            'medical_test_001' => 'Миотатический рефлекс, сгибатель плеча',
            'medical_test_002' => 'Визуальное тестирование тела и осанки',
            'medical_test_003' => 'Тест плеча стоя',
            'medical_test_004' => 'Тест лопатки стоя',
            'medical_test_005' => 'Паттерн ходьбы',
            'medical_test_006' => 'Толчковые провокации',
            'medical_test_007' => 'Пальпация тела',
            'medical_test_008' => 'Миозональный тест',
            'medical_test_009' => 'Глобальный тест по точкам боли (базовый)',
            'medical_test_010' => 'Тест вытяжения сидя',
            'medical_test_011' => 'Метод-компьютер шеи',
            'medical_test_012' => 'Метод-компьютер поясницы',
            'medical_test_013' => 'Метод-компьютер таза',
            'medical_test_014' => 'Метод-компьютер крестца',
            'medical_test_015' => 'Диафрагмы тела',
            'medical_test_016' => 'Компрессия пояснично-крестцовых нервов',
            'medical_test_017' => 'Компрессия шейных нервов',
            'medical_test_018' => 'Компрессия спинного мозга в шейном отделе',
            'medical_test_019' => 'Скручивание твёрдой мозговой оболочки',
            'medical_test_020' => 'Миофасциальные цепи',
            'medical_test_021' => 'Метод-компьютер ВНЧС',
            'medical_test_022' => 'Метод-компьютер черепа',
            'medical_test_023' => 'Мышцы живота',
            'medical_test_024' => 'Мышцы таза',
            'medical_test_025' => 'Биомеханические тесты',
            'medical_test_026' => 'Блуждающий нерв',
            'medical_test_027' => 'Диафрагмальный нерв',
            'medical_test_028' => 'Внутренние органы',
            'medical_test_029' => 'Психосоматика',
            'medical_test_030' => 'Тонкий план',
            'medical_test_031' => 'Энергоструктуры',
            'medical_test_033' => 'Сущности',
            'medical_test_034' => 'Первый шейный позвонок',
            'medical_test_035' => 'Тест по запросу нарушений',
            'medical_test_038' => 'Волновой тест',
        ];
        foreach ($names as $key => $name) {
            if (isset($byKey[$key])) {
                $byKey[$key]['name'] = $name;
            }
        }

        if (isset($byKey['medical_test_006'])) {
            $toneOptions = ['normal' => 'Норма', 'hypotone' => 'Гипотонус', 'hypertone' => 'Гипертонус'];
            $byKey['medical_test_006']['configuration']['rows'] = self::sideRowsForLabels(
                ['Основание черепа', 'Плечи', 'Лопатки', 'Диафрагма', 'Таз', 'Тазобедренный сустав'],
                'push',
                ['input_mode' => 'tone', 'index_enabled' => true, 'tone_options' => $toneOptions],
            );
            $byKey['medical_test_006']['configuration']['tone_options'] = $toneOptions;
            $byKey['medical_test_006']['configuration']['rules'] = [
                'auto_index_from_tone' => true,
                'tone_violation' => ['hypotone', 'гипотонус', 'hypertone', 'гипертонус'],
                'weakness_index_ranges' => [[0, 0, 0], [1, 3, 1], [4, 6, 2], [7, 12, 3]],
            ];
            $byKey['medical_test_006']['configuration']['general_index_enabled'] = false;
        }
        if (isset($byKey['medical_test_009'])) {
            $byKey['medical_test_009']['configuration']['default_subtests'] = ['9.1'];
        }
        if (isset($byKey['medical_test_018'])) {
            $byKey['medical_test_018']['configuration']['safety_marker_text'] = 'Мануальная терапия с хрустом противопоказана — только остеопатия и мягкая коррекция. При травме рекомендовано МРТ';
            $byKey['medical_test_018']['configuration']['safety_marker_key'] = 'cervical_cord_compression';
        }
        if (isset($byKey['medical_test_025'])) {
            $byKey['medical_test_025']['set'] = 'specialized';
            $byKey['medical_test_025']['section'] = 'Специализированные тесты';
            $byKey['medical_test_025']['is_default'] = false;
            $byKey['medical_test_025']['configuration']['subtests'] = self::biomechanicalSubtests();
            $byKey['medical_test_025']['configuration']['default_subtests'] = [];
            $byKey['medical_test_025']['configuration']['rules'] = [
                'index_violation' => [1, 2, 3],
                'zero_is_normal' => true,
                'angle_min' => 0,
                'angle_max' => 180,
                'pain_min' => 0,
                'pain_max' => 10,
            ];
        }
        if (isset($byKey['medical_test_031'])) {
            $byKey['medical_test_031']['configuration']['subtests'] = [
                [
                    'key' => '31.1',
                    'label' => 'Энергетический потенциал',
                    'type' => MedicalTestType::T12->value,
                    'range' => ['min' => 0, 'max' => 1000],
                ],
                [
                    'key' => '31.2',
                    'label' => 'Чакры',
                    'type' => MedicalTestType::T12->value,
                    'rows' => array_map(
                        static fn (array $row): array => [
                            ...$row,
                            'input_mode' => 'energy_chakra',
                            'index_enabled' => false,
                            'answer_options' => ['yes' => 'Да', 'no' => 'Нет'],
                            'tor_options' => ['R' => 'Вправо', 'L' => 'Влево'],
                            'tag_selection_enabled' => true,
                        ],
                        self::rows(array_map(static fn (int $n): string => 'Чакра '.$n, range(1, 7)), 'chakra'),
                    ),
                ],
                [
                    'key' => '31.3',
                    'label' => 'Тор вращения поля',
                    'type' => MedicalTestType::T12->value,
                    'choices' => ['R', 'L'],
                ],
            ];
            $byKey['medical_test_031']['configuration']['default_subtests'] = ['31.1'];
            $byKey['medical_test_031']['configuration']['rules'] = [
                'energy_threshold' => null,
                'normal_tor_direction' => 'R',
                'chakra_violation' => true,
            ];
        }

        unset($byKey['medical_test_032']);
        $byKey['medical_test_036'] = self::definition(36, 'Энергопотенциал', MedicalTestType::T12, 'main', [
            'range' => ['min' => 0, 'max' => 1000],
            'rules' => [
                'energy_threshold' => 500,
                'critical_energy_threshold' => 200,
                'critical_energy_warning' => 'Критически мало',
            ],
            'source_cause_slots' => 5,
        ]);
        $byKey['medical_test_037'] = self::definition(37, 'Специализированный тест по точке боли', MedicalTestType::T6, 'specialized', [
            'subtests' => [[
                'key' => '37.1',
                'label' => 'Регионы и провокации',
                'type' => MedicalTestType::T6->value,
                'rows' => self::rows(array_map(static fn (int $n): string => 'Регион '.$n, range(1, 12)), 'region'),
                'provoking_points' => self::rows(array_map(static fn (int $n): string => 'Провоцирующая точка '.$n, range(1, 14)), 'point'),
            ]],
            'default_subtests' => ['37.1'],
            'movement_options' => ['standing', 'bending', 'rising_from_chair', 'walking', 'rest'],
            'rules' => ['tl_reduction_percent' => true],
            'source_cause_slots' => 0,
        ]);

        $order = ['medical_test_035', 'medical_test_001', 'medical_test_005', 'medical_test_006', 'medical_test_002', 'medical_test_003', 'medical_test_004', 'medical_test_007', 'medical_test_009', 'medical_test_036'];
        foreach ($order as $sort => $key) {
            if (isset($byKey[$key])) {
                $byKey[$key]['sort_order'] = $sort;
            }
        }
        foreach ($byKey as $key => &$definition) {
            if (! in_array($key, $order, true) && (string) ($definition['set'] ?? '') === 'main') {
                $definition['set'] = 'specialized';
                $definition['section'] = 'Специализированные тесты';
                $definition['is_default'] = false;
            }
        }
        unset($definition);

        return array_values($byKey);
    }

    /** @return list<string> */
    public static function defaultSelection(): array
    {
        return [
            'medical_test_035',
            'medical_test_001',
            'medical_test_005',
            'medical_test_006',
            'medical_test_002',
            'medical_test_003',
            'medical_test_004',
            'medical_test_007',
            'medical_test_009',
            'medical_test_036',
        ];
    }

    /** @return array<string, string> */
    public static function firstCervicalTags(): array
    {
        return [
            'skull_base' => 'Основание черепа',
            'sphenoid_bone' => 'Клиновидная кость',
            'emotions' => 'Эмоции',
            'tmj' => 'ВНЧС',
            'lung_ligaments' => 'Связки лёгкого',
            'esophagus' => 'Пищевод',
            'heels' => 'Пятки',
            'pericardium' => 'Перикард',
            'pharynx_constrictors' => 'Констрикторы глотки',
            'thin_plane' => 'Тонкий план',
            'sbs' => 'СБС (сфенобазилярный сустав)',
        ];
    }

    /** @return array<string, string> */
    public static function violationDirections(): array
    {
        return [
            'mechanical' => 'Механические',
            'visceral' => 'Висцеральные',
            'psychosomatic' => 'Психосоматика',
            'biochemical' => 'Биохимические',
            'energetic' => 'Энергетические',
            'informational' => 'Информационные',
        ];
    }

    /** @return list<string> */
    public static function specializedSuggestionConditionKeys(): array
    {
        return [
            'test_35_direction',
            'test_35_direction_tag',
            'test_tag',
            'nested_tag',
            'entity_records',
            'violation_type',
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function specializedTestSuggestions(): array
    {
        $targets = [
            'mechanical' => ['medical_test_008', ...array_map(static fn (int $number): string => sprintf('medical_test_%03d', $number), range(10, 25)), 'medical_test_034'],
            'visceral' => array_map(static fn (int $number): string => sprintf('medical_test_%03d', $number), range(26, 28)),
            'psychosomatic' => ['medical_test_029'],
            'biochemical' => ['medical_test_038'],
            'energetic' => ['medical_test_031', 'medical_test_036'],
            'informational' => ['medical_test_030', 'medical_test_033', 'medical_test_019'],
        ];
        $suggestions = [];
        foreach ($targets as $direction => $testKeys) {
            foreach ($testKeys as $targetKey) {
                $suggestions[] = [
                    'key' => 'direction_'.$direction.'_to_'.$targetKey,
                    'enabled' => true,
                    'condition_type' => 'test_35_direction',
                    'source_test_key' => 'medical_test_035',
                    'source_scope_key' => null,
                    'target_test_key' => $targetKey,
                    'direction_key' => $direction,
                    'tag_ids' => [],
                    'violation_type_key' => null,
                ];
            }
        }

        return [
            ...$suggestions,
            [
                'key' => 'test_030_entities_to_033',
                'enabled' => false,
                'condition_type' => 'test_tag',
                'source_test_key' => 'medical_test_030',
                'source_scope_key' => null,
                'target_test_key' => 'medical_test_033',
                'direction_key' => null,
                'tag_ids' => [],
                'violation_type_key' => null,
            ],
            [
                'key' => 'test_031_chakra_entities_to_033',
                'enabled' => false,
                'condition_type' => 'nested_tag',
                'source_test_key' => 'medical_test_031',
                'source_scope_key' => '31.2',
                'target_test_key' => 'medical_test_033',
                'direction_key' => null,
                'tag_ids' => [],
                'violation_type_key' => null,
            ],
            [
                'key' => 'test_035_biochemical_tags_to_038',
                'enabled' => false,
                'condition_type' => 'test_35_direction_tag',
                'source_test_key' => 'medical_test_035',
                'source_scope_key' => null,
                'target_test_key' => 'medical_test_038',
                'direction_key' => 'biochemical',
                'tag_ids' => [],
                'violation_type_key' => null,
            ],
        ];
    }

    /** @return array<string, string> */
    public static function waveCategories(): array
    {
        return [
            'parasites_fungi_protozoa' => 'Паразиты, грибки и простейшие',
            'viruses' => 'Вирусы',
            'bacteria' => 'Бактерии',
            'ari_arvi' => 'ОРЗ и ОРВИ',
            'polychrests' => 'Полихресты',
            'miasms' => 'Миазмы',
            'allergies' => 'Аллергии',
            'pek' => 'ПЭК',
            'male_system' => 'Мужская система',
            'female_system' => 'Женская система',
            'musculoskeletal_skin' => 'Костно-мышечная и кожа',
            'digestive' => 'Пищеварительная',
            'cardiovascular' => 'Сердечно-сосудистая',
            'cns_endocrine' => 'ЦНС и эндокринная',
            'ent_lungs_vision' => 'ЛОР, лёгкие, зрение',
            'hypertension_hypotension' => 'Гипертония и гипотония',
            'autoimmune' => 'Аутоиммунные',
            'neoplasms' => 'Новообразования',
            'injuries_operations' => 'Травмы и операции',
            'poisoning' => 'Отравления',
            'genetics' => 'Генетика',
            'diabetes' => 'Сахарный диабет',
            'insomnia' => 'Бессонница',
        ];
    }

    /** @return list<array{name:string,group_name:string,sort_order:int}> */
    public static function c1CauseDirectory(): array
    {
        return array_map(
            static fn (string $name, int $sort): array => [
                'name' => $name,
                'group_name' => 'Сущности',
                'sort_order' => $sort,
            ],
            [
                'Родовые проклятия',
                'Грех в жизни',
                'Грех предков',
                'Магические ритуалы',
                'Психические травмы детства',
                'Татуировки',
            ],
            range(1, 6),
        );
    }

    /** @return list<array{name:string,group_name:string,sort_order:int}> */
    public static function c1ProblemTagDirectory(): array
    {
        return array_map(
            static fn (string $name, int $sort): array => [
                'name' => $name,
                'group_name' => 'Первый шейный позвонок',
                'sort_order' => $sort,
            ],
            array_values(self::firstCervicalTags()),
            range(1, count(self::firstCervicalTags())),
        );
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    private static function definition(int $number, string $name, MedicalTestType $type, string $set, array $configuration): array
    {
        $configuration = [
            'version' => 1,
            'general_index_enabled' => true,
            'rules' => $configuration['rules'] ?? [],
            ...$configuration,
        ];

        return [
            'key' => sprintf('medical_test_%03d', $number),
            'name' => $name,
            'section' => $set === 'main' ? 'Основные тесты' : 'Специализированные тесты',
            'type' => $type->value,
            'set' => $set,
            'is_default' => in_array(sprintf('medical_test_%03d', $number), self::defaultSelection(), true),
            'sort_order' => $number,
            'configuration' => $configuration,
            'values' => [
                ['key' => 'normal', 'label' => 'Норма', 'is_abnormal' => false, 'is_active' => true, 'sort_order' => 0],
                ['key' => 'violation', 'label' => 'Нарушение', 'is_abnormal' => true, 'is_active' => true, 'sort_order' => 1],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function testOneRows(): array
    {
        return [
            ['key' => 'standing_r', 'label' => 'Стоя, правая сторона', 'side' => 'R', 'dedupe_key' => 'shoulder:R'],
            ['key' => 'standing_l', 'label' => 'Стоя, левая сторона', 'side' => 'L', 'dedupe_key' => 'shoulder:L'],
            ['key' => 'lying_r', 'label' => 'Лёжа, правая сторона', 'side' => 'R', 'dedupe_key' => 'shoulder:R'],
            ['key' => 'lying_l', 'label' => 'Лёжа, левая сторона', 'side' => 'L', 'dedupe_key' => 'shoulder:L'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function visualSideRows(): array
    {
        $rows = self::rows(['Общий гравитационный вектор', 'Голова и шея', 'Грудная клетка', 'Таз', 'Колени', 'Стопы'], 'side');
        $rows[0]['index_enabled'] = false;

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function sideRows(string $label, string $key): array
    {
        return self::sideRowsForLabels([$label], $key);
    }

    /** @param list<string> $labels
     * @param  array<string, mixed>  $extra
     * @return list<array<string, mixed>>
     */
    private static function sideRowsForLabels(array $labels, string $key, array $extra = []): array
    {
        $rows = [];
        foreach ($labels as $label) {
            foreach (['R' => 'правая сторона', 'L' => 'левая сторона'] as $side => $sideLabel) {
                $rows[] = [
                    'key' => $key.'_'.strtolower($side).'_'.count($rows),
                    'label' => $label.', '.$sideLabel,
                    'side' => $side,
                    ...$extra,
                ];
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function biomechanicalSubtests(): array
    {
        $pain = static fn (array $row): array => [
            ...$row,
            'pain_enabled' => true,
            'pain_min' => 0,
            'pain_max' => 10,
        ];
        $sidePain = static fn (string $label, string $key, array $extra = []): array => array_map(
            static fn (array $row): array => $pain([...$row, ...$extra]),
            self::sideRows($label, $key),
        );
        $tagOptions = [
            'надостная', 'подостная', 'подлопаточная', 'малая грудная мышца', 'желчный пузырь',
            'латеральная цепь', 'череп', 'средняя дельта', 'эмоции', 'ВНЧС', 'шея',
            'грудная диафрагма', 'шрам', 'стопы', 'лопатка', 'передняя зубчатая мышца',
        ];
        $symptoms = [
            'spasm' => 'Спазм разгибателей или прострел в ногу',
            'board_back' => 'Спина «как доска»',
            'hip_groin_pain' => 'Ограничение в ТБС с болью в паху',
            'hamstring_tension' => 'Сильное натяжение под коленями',
        ];
        $lasegueSymptoms = [
            'posterior_thigh' => 'Тупое растяжение по задней поверхности бедра',
            'sacrum_or_groin' => 'Локальная боль в крестце или паху',
            'nerve_path' => 'Острая боль по ходу нерва',
            'healthy_leg' => 'Боль в больной ноге или пояснице при подъёме здоровой',
        ];

        return [
            ['key' => '25.1', 'label' => 'Колени', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Колени', 'knees', ['angle_enabled' => true, 'angle_min' => 0, 'angle_max' => 180])],
            ['key' => '25.2', 'label' => 'Тест Патрика (ТБС, КПС, подвздошно-поясничная мышца)', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Тест Патрика', 'patrick', ['symptom_options' => ['front_groin' => 'Спереди в паху', 'back_sacrum' => 'Сзади в крестец и ягодицу', 'inner_thigh' => 'По внутренней поверхности бедра', 'limited_without_pain' => 'Ограничение амплитуды без острой боли'], 'input_mode' => 'mobility'])],
            ['key' => '25.3.1', 'label' => 'Плечо: подъём руки в сторону', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Плечо: подъём руки в сторону', 'shoulder_abduction', ['angle_enabled' => true, 'angle_min' => 0, 'angle_max' => 180, 'answer_options' => ['yes' => 'Да', 'no' => 'Нет'], 'input_mode' => 'mobility', 'tag_hints' => $tagOptions])],
            ['key' => '25.3.2', 'label' => 'Плечо: заведение руки за спину', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Плечо: заведение руки за спину', 'shoulder_behind_back', ['input_mode' => 'yesno', 'answer_options' => ['yes' => 'Да', 'no' => 'Нет'], 'tag_hints' => array_values(array_diff($tagOptions, ['надостная']))])],
            ['key' => '25.3.3', 'label' => 'Плечо: ротация из положения рук в стороны', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Плечо: ротация из положения рук в стороны', 'shoulder_rotation', ['input_mode' => 'pain_point', 'index_enabled' => false, 'tag_hints' => array_values(array_diff($tagOptions, ['надостная']))])],
            ['key' => '25.3.4', 'label' => 'Плечо: разгибание лёжа на животе', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Плечо: разгибание лёжа на животе', 'shoulder_extension', ['angle_enabled' => true, 'angle_min' => 0, 'angle_max' => 90, 'tag_hints' => array_values(array_unique([...array_diff($tagOptions, ['надостная']), 'лопатка', 'передняя зубчатая мышца']))])],
            ['key' => '25.4', 'label' => 'Локтевые', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Локтевые', 'elbows', ['angle_enabled' => true, 'angle_min' => 0, 'angle_max' => 180])],
            ['key' => '25.5', 'label' => 'Лопатки', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Лопатки', 'scapulae')],
            ['key' => '25.6', 'label' => 'Тест Томайера (наклон вперёд)', 'type' => MedicalTestType::T9->value, 'rows' => [$pain(['key' => 'tomayer', 'label' => 'Расстояние до пола', 'input_mode' => 'measurement', 'unit_options' => ['cm'], 'measurement_min' => -100, 'measurement_max' => 100, 'symptom_options' => $symptoms])]],
            ['key' => '25.7', 'label' => 'Голеностоп', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Голеностоп', 'ankle', ['input_mode' => 'yesno', 'answer_options' => ['normal' => 'Пружинит', 'abnormal' => 'Не пружинит']])],
            ['key' => '25.8', 'label' => 'Тест Шобера (поясничный отдел)', 'type' => MedicalTestType::T9->value, 'rows' => [$pain(['key' => 'schober_flexion', 'label' => 'Расстояние между метками при сгибании (база 10 см)', 'input_mode' => 'measurement', 'unit_options' => ['cm'], 'phase_options' => ['flexion']]), $pain(['key' => 'schober_extension', 'label' => 'Расстояние между метками при разгибании (база 10 см)', 'input_mode' => 'measurement', 'unit_options' => ['cm'], 'phase_options' => ['extension']])]],
            ['key' => '25.9', 'label' => 'Тест Отто (грудной отдел)', 'type' => MedicalTestType::T9->value, 'rows' => [$pain(['key' => 'otto_flexion', 'label' => 'Расстояние между метками при сгибании (база 30 см)', 'input_mode' => 'measurement', 'unit_options' => ['cm'], 'phase_options' => ['flexion']]), $pain(['key' => 'otto_extension', 'label' => 'Расстояние между метками при разгибании (база 30 см)', 'input_mode' => 'measurement', 'unit_options' => ['cm'], 'phase_options' => ['extension']])]],
            ['key' => '25.10', 'label' => 'Тест Ласега (седалищный нерв и корешки)', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Тест Ласега', 'lasegue', ['angle_enabled' => true, 'symptom_options' => $lasegueSymptoms])],
            ['key' => '25.11', 'label' => 'Боковой наклон', 'type' => MedicalTestType::T9->value, 'rows' => $sidePain('Боковой наклон', 'lateral_bend', ['input_mode' => 'pain_point', 'index_enabled' => true, 'tag_hints' => ['спазм квадратной мышцы', 'фасеточные суставы', 'колено', 'стопа', 'ВНЧС', 'пищевод', 'перикард', 'грудная диафрагма', 'таз', 'латеральная цепь', 'передняя цепь', 'задняя цепь']])],
            ['key' => '25.12', 'label' => 'Разгибание поясницы назад', 'type' => MedicalTestType::T9->value, 'rows' => [$pain(['key' => 'lumbar_extension', 'label' => 'Разгибание поясницы назад', 'input_mode' => 'pain_point', 'tag_hints' => ['спазм квадратной мышцы', 'фасеточные суставы', 'колено', 'стопа', 'ВНЧС', 'пищевод', 'перикард', 'грудная диафрагма', 'таз', 'латеральная цепь', 'передняя цепь', 'задняя цепь']])]],
        ];
    }

    /** @param list<string> $labels
     * @return list<array<string, mixed>>
     */
    private static function muscleRows(array $labels): array
    {
        $rows = [];
        foreach ($labels as $label) {
            foreach (['R' => 'правая сторона', 'L' => 'левая сторона'] as $side => $sideLabel) {
                $rows[] = [
                    'key' => 'muscle_'.strtolower($side).'_'.count($rows),
                    'label' => $label.', '.$sideLabel,
                    'side' => $side,
                    'linked_segment' => $label,
                ];
            }
        }

        return $rows;
    }

    /** @param list<string> $labels
     * @param  array<string, mixed>  $extra
     * @return list<array<string, mixed>>
     */
    private static function rows(array $labels, string $prefix, array $extra = []): array
    {
        return array_map(
            static fn (string $label, int $index): array => [
                'key' => $prefix.'_'.$index,
                'label' => $label,
                ...$extra,
            ],
            $labels,
            array_keys($labels),
        );
    }

    /**
     * @param  list<string>  $sides
     * @param  list<string>  $units
     * @param  list<string>  $phases
     * @return list<array<string, mixed>>
     */
    private static function measurementRows(string $key, string $label, array $sides, array $units = ['cm', 'degree'], array $phases = ['flexion', 'extension']): array
    {
        if ($sides === []) {
            return [[
                'key' => $key,
                'label' => $label,
                'unit_options' => $units,
                'phase_options' => $phases,
            ]];
        }

        return array_map(
            static fn (string $side): array => [
                'key' => $key.'_'.strtolower($side),
                'label' => $label.', '.($side === 'R' ? 'правая сторона' : 'левая сторона'),
                'side' => $side,
                'unit_options' => $units,
                'phase_options' => $phases,
            ],
            $sides,
        );
    }

    /** @return list<array<string, mixed>> */
    private static function measurementPhaseRows(string $key, string $label, string $unit): array
    {
        return array_map(
            static fn (string $phase, string $phaseLabel): array => [
                'key' => $key.'_'.strtolower($phase),
                'label' => $label.', '.$phaseLabel,
                'unit_options' => [$unit],
                'phase_options' => ['flexion', 'extension'],
                'fixed_movement_phase' => $phase,
            ],
            ['flexion', 'extension'],
            ['сгибание', 'разгибание'],
        );
    }

    /** @return list<array<string, mixed>> */
    private static function methodYesNoRows(): array
    {
        $rows = [];
        foreach ([
            'A' => 'Толчковый способ',
            'B' => 'Способ со вдохом',
            'C' => 'Растирание',
        ] as $method => $methodLabel) {
            foreach ([
                'dome_l' => 'Купол L',
                'dome_r' => 'Купол R',
                'legs' => 'Ноги',
            ] as $key => $label) {
                $rows[] = [
                    'key' => 'method_'.strtolower($method).'_'.$key,
                    'label' => $method.'. '.$methodLabel.': '.$label,
                    'method' => $method,
                    'input_mode' => 'yesno',
                    'answer_options' => ['no' => 'Нет', 'yes' => 'Да'],
                ];
            }
        }

        return $rows;
    }
}
