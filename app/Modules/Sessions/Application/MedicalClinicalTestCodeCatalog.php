<?php

namespace App\Modules\Sessions\Application;

final class MedicalClinicalTestCodeCatalog
{
    /** @var array<string, string> */
    private const array ParentCodes = [
        'medical_test_035' => 'О1',
        'medical_test_001' => 'О2',
        'medical_test_005' => 'О3',
        'medical_test_006' => 'О4',
        'medical_test_002' => 'О5',
        'medical_test_003' => 'О6',
        'medical_test_004' => 'О7',
        'medical_test_007' => 'О8',
        'medical_test_009' => 'О9',
        'medical_test_036' => 'О10',
        'medical_test_008' => 'С1',
        'medical_test_010' => 'С2',
        'medical_test_011' => 'С3',
        'medical_test_012' => 'С4',
        'medical_test_013' => 'С5',
        'medical_test_014' => 'С6',
        'medical_test_015' => 'С7',
        'medical_test_016' => 'С8',
        'medical_test_017' => 'С9',
        'medical_test_018' => 'С10',
        'medical_test_019' => 'С11',
        'medical_test_020' => 'С12',
        'medical_test_021' => 'С13',
        'medical_test_022' => 'С14',
        'medical_test_023' => 'С15',
        'medical_test_024' => 'С16',
        'medical_test_025' => 'С17',
        'medical_test_026' => 'С18',
        'medical_test_027' => 'С19',
        'medical_test_028' => 'С20',
        'medical_test_029' => 'С21',
        'medical_test_030' => 'С22',
        'medical_test_031' => 'С23',
        'medical_test_033' => 'С24',
        'medical_test_034' => 'С25',
        'medical_test_037' => 'С26',
        'medical_test_038' => 'С27',
    ];

    /** @var array<string, string> */
    private const array SubtestCodes = [
        'medical_test_007|7.1' => 'О8.1',
        'medical_test_007|7.2' => 'О8.2',
        'medical_test_007|7.3' => 'О8.3',
        'medical_test_007|7.4' => 'О8.4',
        'medical_test_007|7.5' => 'О8.5',
        'medical_test_015|15.1' => 'С7.1',
        'medical_test_015|15.2' => 'С7.2',
        'medical_test_015|15.3' => 'С7.3',
        'medical_test_019|19.1' => 'С11.1',
        'medical_test_019|19.2' => 'С11.2',
        'medical_test_019|19.3' => 'С11.3',
        'medical_test_023|23.1' => 'С15.1',
        'medical_test_023|23.2' => 'С15.2',
        'medical_test_023|23.3' => 'С15.3',
        'medical_test_024|24.1' => 'С16.1',
        'medical_test_024|24.2' => 'С16.2',
        'medical_test_024|24.3' => 'С16.3',
        'medical_test_024|24.4' => 'С16.4',
        'medical_test_025|25.1' => 'С17.1',
        'medical_test_025|25.2' => 'С17.2',
        'medical_test_025|25.3.1' => 'С17.3.1',
        'medical_test_025|25.3.2' => 'С17.3.2',
        'medical_test_025|25.3.3' => 'С17.3.3',
        'medical_test_025|25.3.4' => 'С17.3.4',
        'medical_test_025|25.4' => 'С17.4',
        'medical_test_025|25.5' => 'С17.5',
        'medical_test_025|25.6' => 'С17.6',
        'medical_test_025|25.7' => 'С17.7',
        'medical_test_025|25.8' => 'С17.8',
        'medical_test_025|25.9' => 'С17.9',
        'medical_test_025|25.10' => 'С17.10',
        'medical_test_025|25.11' => 'С17.11',
        'medical_test_025|25.12' => 'С17.12',
        'medical_test_031|31.2' => 'С23.1',
        'medical_test_031|31.3' => 'С23.2',
    ];

    /** @return array<string, string> */
    public static function parentCodes(): array
    {
        return self::ParentCodes;
    }

    /** @return array<string, string> */
    public static function subtestCodes(): array
    {
        return self::SubtestCodes;
    }

    public static function parentCode(string $testKey): ?string
    {
        return self::ParentCodes[$testKey] ?? null;
    }

    public static function subtestCode(string $testKey, string $subtestKey): ?string
    {
        return self::SubtestCodes[$testKey.'|'.$subtestKey] ?? null;
    }

    public static function prefixForSet(?string $catalogSet): ?string
    {
        return match ($catalogSet) {
            'main' => 'О',
            'specialized' => 'С',
            default => null,
        };
    }

    public static function codePrefix(string $code): ?string
    {
        $prefix = mb_substr($code, 0, 1);

        return in_array($prefix, ['О', 'С'], true) ? $prefix : null;
    }

    public static function isParentCode(string $code): bool
    {
        return preg_match('/^[ОС][1-9][0-9]*$/u', $code) === 1;
    }

    public static function isSubtestCode(string $code): bool
    {
        return preg_match('/^[ОС][1-9][0-9]*(?:\.[1-9][0-9]*)+$/u', $code) === 1;
    }

    /** @return array<string, true> */
    public static function fixedCodes(): array
    {
        $codes = [];
        foreach ([...self::ParentCodes, ...self::SubtestCodes] as $code) {
            $codes[$code] = true;
        }

        return $codes;
    }
}
