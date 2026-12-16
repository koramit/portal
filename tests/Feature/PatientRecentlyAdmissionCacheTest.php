<?php

namespace Tests\Feature;

use App\APIs\PatientAPI;
use App\APIs\PatientFHIR;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

/**
 * The AN of a patient's latest admission is remembered for 10 minutes, but
 * only while that admission is active. The hospital calls are mocked.
 */
class PatientRecentlyAdmissionCacheTest extends TestCase
{
    private const HN = 50000001;

    private const KEY = 'recently-an-of-hn-50000001';

    private const DISCHARGED_AT = '2026-12-10 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    public static function sources(): array
    {
        return [
            'WS' => [PatientAPI::class, false],
            'DSL' => [PatientFHIR::class, false],
            'DSL raw' => [PatientFHIR::class, true],
        ];
    }

    #[DataProvider('sources')]
    public function test_a_new_admission_is_found_at_once_after_a_discharged_one(string $class, bool $raw): void
    {
        $api = $this->api($class);
        $api->method('getAdmission')->willReturn($this->admission('60000001', self::DISCHARGED_AT, $raw));
        $api->expects($this->once())->method('getPatientAdmissions')->willReturn($this->admissions('60000002', null, $raw));
        Cache::put(self::KEY, '60000001', 600);

        $this->assertSame('60000002', $this->latestAn($api, $raw));
        $this->assertSame('60000002', Cache::get(self::KEY));
    }

    #[DataProvider('sources')]
    public function test_a_discharged_admission_is_not_remembered(string $class, bool $raw): void
    {
        $api = $this->api($class);
        $api->method('getPatientAdmissions')->willReturn($this->admissions('60000001', self::DISCHARGED_AT, $raw));

        $this->assertSame('60000001', $this->latestAn($api, $raw));
        $this->assertNull(Cache::get(self::KEY));
    }

    #[DataProvider('sources')]
    public function test_an_active_admission_is_still_answered_from_its_remembered_an(string $class, bool $raw): void
    {
        $api = $this->api($class);
        $api->method('getAdmission')->willReturn($this->admission('60000001', null, $raw));
        $api->expects($this->never())->method('getPatientAdmissions');
        Cache::put(self::KEY, '60000001', 600);

        $this->assertSame('60000001', $this->latestAn($api, $raw));
    }

    #[DataProvider('sources')]
    public function test_a_failed_call_is_returned_and_keeps_the_remembered_an(string $class, bool $raw): void
    {
        $api = $this->api($class);
        $api->method('getAdmission')->willReturn(['ok' => false, 'message' => 'Server Error']);
        $api->expects($this->never())->method('getPatientAdmissions');
        Cache::put(self::KEY, '60000001', 600);

        $this->assertFalse($this->latest($api, $raw)['ok']);
        $this->assertSame('60000001', Cache::get(self::KEY));
    }

    private function api(string $class): MockObject
    {
        return $this->createPartialMock($class, ['getAdmission', 'getPatientAdmissions', 'getPatient']);
    }

    private function latest(MockObject $api, bool $raw): array
    {
        return $api instanceof PatientFHIR
            ? $api->getPatientRecentlyAdmission(self::HN, $raw, true)
            : $api->getPatientRecentlyAdmission(self::HN, true);
    }

    private function latestAn(MockObject $api, bool $raw): string
    {
        return data_get($this->latest($api, $raw), $raw ? 'response.Response.0.Episode.0.EpisodeNumber' : 'an');
    }

    private function admission(string $an, ?string $dischargedAt, bool $raw): array
    {
        if ($raw) {
            $episode = ['EpisodeNumber' => $an, 'DischargeDateTime' => $dischargedAt ?? ''];

            return ['ok' => true, 'found' => true, 'response' => ['Response' => [['Episode' => [$episode]]]]];
        }

        return ['ok' => true, 'found' => true, 'an' => $an, 'discharged_at' => $dischargedAt];
    }

    private function admissions(string $an, ?string $dischargedAt, bool $raw): array
    {
        $admission = $this->admission($an, $dischargedAt, $raw);

        return $raw ? $admission : ['ok' => true, 'found' => true, 'patient' => [], 'admissions' => [$admission]];
    }
}
