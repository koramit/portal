<?php

namespace App\APIs;

use App\Traits\ADFSTokenAuthenticable;
use App\Traits\PatientSensitiveDataRemovable;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PatientFHIR
{
    use ADFSTokenAuthenticable;
    use PatientSensitiveDataRemovable;

    private ?string $API_TOKEN;

    public function __construct()
    {
        $this->API_TOKEN = $this->manageADFSToken();
    }

    public function getPatient(string $keyName, string $keyValue, bool $raw, bool $withSensitiveInfo): array
    {
        $identifier = match ($keyName) {
            'hn' => "http://si.mahidol.ac.th/eHIS/MP_PATIENT|$keyValue",
            'cid' => "https://terms.sil-th.org/id/th-cid|$keyValue",
            'passport' => "https://terms.sil-th.org/id/passport-number|$keyValue",
            default => null,
        };

        try {
            $response = Http::withToken($this->API_TOKEN)
                ->withOptions(['verify' => false])
                ->get(
                    config('si_dsl.patient_endpoint'),
                    ['identifier' => $identifier]
                );
        } catch (Exception $e) {
            Log::error('patient-fhir@'.$e->getMessage());

            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }

        if ($response->status() !== 200) {
            return [
                'ok' => true,
                'found' => false,
                'status' => $response->status(),
                'body' => $response->body(),
            ];
        }

        $response = $response->json();
        if ($response['total'] !== 1) {
            return [
                'ok' => true,
                'found' => false,
            ];
        }

        if ($raw && $withSensitiveInfo) {
            return [
                'ok' => true,
                'found' => true,
                'response' => $response,
            ];
        }

        $resource = $response['entry'][0]['resource'];

        $dateDeath = null;
        if (array_key_exists('deceasedDateTime', $resource)) {
            $alive = false;
            $dateDeath = $resource['deceasedDateTime'];
        } elseif (array_key_exists('deceasedBoolean', $resource)) {
            $alive = ! $resource['deceasedBoolean'];
        } else {
            $alive = true;
        }

        $hn = null;
        $thaiId = null;
        $passport = null;
        foreach ($resource['identifier'] as $identifier) {
            if ($identifier['system'] === 'http://si.mahidol.ac.th/eHIS/MP_PATIENT') {
                $hn = $identifier['value'];
            }
            if ($identifier['system'] === 'https://terms.sil-th.org/id/th-cid') {
                $thaiId = $identifier['value'];
            }
            if ($identifier['system'] === 'https://terms.sil-th.org/id/passport-number') {
                $passport = $identifier['value'];
            }
        }

        $title = null;
        $firstName = null;
        $lastName = null;
        $patientName = null;
        foreach ($resource['name'] as $name) {
            foreach ($name['extension'] as $extension) {
                if ($extension['valueCode'] === 'th') {
                    $title = trim(implode(' ', $name['prefix']));
                    $firstName = trim(implode(' ', $name['given']));
                    $lastName = trim($name['family']);
                    $patientName = trim($name['text']);
                    break;
                }
            }
        }
        $middleName = null;
        $firstNameSplit = explode(' ', $firstName);
        if (count($firstNameSplit) > 1) {
            $middleName = array_pop($firstNameSplit);
        }

        $race = null;
        $nation = null;
        foreach ($resource['extension'] as $extension) {
            if ($extension['url'] === 'http://hl7.org/fhir/StructureDefinition/patient-nationality') {
                foreach ($extension['extension'] as $item) {
                    foreach ($item['valueCodeableConcept']['coding'] as $code) {
                        if ($code['system'] === 'http://si.mahidol.ac.th/eHIS/MP_PATIENT') {
                            $nation = $code['display'];
                        }
                        break;
                    }
                    if ($nation) {
                        break;
                    }
                }
            }

            if ($extension['url'] === 'https://dsl.org/fhir/StructureDefinition/Patient-race') {
                foreach ($extension['valueCodeableConcept']['coding'] as $code) {
                    if ($code['system'] === 'http://si.mahidol.ac.th/eHIS/MP_RACE') {
                        $race = $code['display'];
                        break;
                    }
                }
            }
        }

        $telNo = null;
        if (array_key_exists('telecom', $resource)) {
            foreach ($resource['telecom'] as $telecom) {
                if ($telecom['system'] === 'phone') {
                    $telNo = $telecom['value'];
                }
            }
        }

        $presentAddress = $resource['address'][0] ?? [];
        $address = trim(implode(' ', $presentAddress['line'] ?? []));
        $subdistrict = $presentAddress['city'] ?? null;
        $district = $presentAddress['district'] ?? null;
        $province = $presentAddress['state'] ?? null;
        $postcode = $presentAddress['postalCode'] ?? null;

        $maritalStatus = null;
        if (array_key_exists('maritalStatus', $resource)) {
            foreach ($resource['maritalStatus']['coding'] as $code) {
                if ($code['system'] === 'http://si.mahidol.ac.th/eHIS/MP_PATIENT') {
                    $maritalStatus = $code['display'];
                }
            }
        }

        $altContact = [];
        if (array_key_exists('contact', $resource)) {
            foreach ($resource['contact'] as $contact) {
                $contactText = null;
                $relate = null;
                foreach ($contact['relationship'] as $relationship) {
                    foreach ($relationship['coding'] as $code) {
                        if ($code['system'] === 'http://si.mahidol.ac.th/eHIS/MP_PAT_REL_CONTACTS') {
                            $relate = $code['display'];
                            break;
                        }
                    }
                    if ($relate) {
                        break;
                    }
                }
                $contactText .= $relate;
                if (array_key_exists('name', $contact)) {
                    $contactText .= (' '.$contact['name']['text'] ?? '');
                }
                if (array_key_exists('address', $contact)) {
                    $contactText .= (' '.$contact['address']['text'] ?? '');
                }
                if (array_key_exists('telecom', $contact)) {
                    foreach ($contact['telecom'] as $telecom) {
                        $contactText .= (' '.$telecom['value'] ?? '');
                    }
                }

                $altContact[] = trim($contactText);
            }
        }
        $altContact = trim(implode(' | ', $altContact));

        $photoDataUrl = [];
        if (array_key_exists('photo', $resource)) {
            foreach ($resource['photo'] as $photo) {
                $photoDataUrl[] = 'data:'.$photo['contentType'].';base64,'.$photo['data'];
            }
        }

        $patient = [
            'ok' => true,
            'found' => true,
            'alive' => $alive,
            'date_death' => $dateDeath,
            'hn' => (int) $hn,
            'patient_name' => $patientName,
            'title' => $title,
            'first_name' => $firstName,
            'middle_name' => $middleName,
            'last_name' => $lastName,
            'document_id' => $thaiId ?? $passport,
            'dob' => $resource['birthDate'],
            'gender' => $resource['gender'],
            'race' => $race,
            'nation' => $nation,
            'tel_no' => $telNo,
            'spouse' => null,
            'address' => $address,
            'subdistrict' => $subdistrict,
            'district' => $district,
            'postcode' => $postcode,
            'province' => $province,
            'insurance_name' => null,
            'marital_status' => $maritalStatus ?: null,
            'alternative_contact' => $altContact ?: null,
            'photo' => $photoDataUrl,
        ];

        if ($withSensitiveInfo) {
            return $patient;
        }

        $patient['age'] = $patient['dob']
            ? (int) abs(now()->diffInYears($patient['dob']))
            : null;

        $this->removeSensitiveData($patient);

        return $patient;
    }

    public function getAdmission(int $an, bool $raw, bool $withSensitiveInfo): array
    {
        $body = ['request' => ['_format' => 'json', 'subsystem' => 'SYS_1', 'EpisodeNumber' => (string) $an]];
        $response = $this->callAdmissionDSL($body, 'admission-dsl');

        if ($raw && $withSensitiveInfo) {
            return $response;
        }

        $resource = $response['response']['Response'][0];
        $patient = $this->getPatient('hn', $resource['HospitalNumber'], false, $withSensitiveInfo);
        if (! $patient['ok'] || ! $patient['found']) {
            return $patient;
        }
        $episode = $resource['Episode'][0];

        $admission = $this->transformEpisode($episode, $patient, $withSensitiveInfo);
        $admission['patient'] = $patient;

        return $admission;
    }

    public function getPatientAdmissions(int $hn, bool $raw, bool $withSensitiveInfo): array
    {
        $body = ['request' => ['_format' => 'json', 'subsystem' => 'SYS_1', 'HospitalNumber' => (string) $hn]];
        $response = $this->callAdmissionDSL($body, 'patient-admissions-dsl');
        if (! $response['ok'] || ! $response['found']) {
            return $response;
        }

        // double check DSL result
        $firstEpisode = $response['response']['Response'][0]['Episode'][0];
        if ($firstEpisode['EpisodeNumber'] === '') {
            $response['found'] = false;
        }

        if ($raw && $withSensitiveInfo) {
            return $response;
        }

        $patient = $this->getPatient('hn', (string) $hn, false, $withSensitiveInfo);
        if (! $patient['ok'] || ! $patient['found']) {
            return $patient;
        }
        if ($response['found'] === false) {
            $response['patient'] = $patient;

            return $response;
        }

        $resource = $response['response']['Response'][0];
        $admissions = [];
        foreach ($resource['Episode'] as $episode) {
            $admissions[] = $this->transformEpisode($episode, $patient, $withSensitiveInfo);
        }

        return [
            'ok' => true,
            'found' => true,
            'patient' => $patient,
            'admissions' => $admissions,
        ];
    }

    /**
     * The AN is remembered only while its admission is active. After a
     * discharge the patient can be admitted again at any time, so the new AN
     * must not wait for the cache to expire.
     */
    public function getPatientRecentlyAdmission(int $hn, bool $raw, bool $withSensitiveInfo): array
    {
        $cacheKey = 'recently-an-of-hn-'.$hn;
        $rawDischargedAt = 'response.Response.0.Episode.0.DischargeDateTime';
        if ($an = Cache::get($cacheKey)) {
            $admission = $this->getAdmission($an, $raw, $withSensitiveInfo);
            $dischargedAt = data_get($admission, $raw && $withSensitiveInfo ? $rawDischargedAt : 'discharged_at');
            $isActive = ($admission['found'] ?? false) && blank($dischargedAt);
            if (! $admission['ok'] || $isActive) {
                return $admission;
            }
            Cache::forget($cacheKey);
        }

        if ($raw && $withSensitiveInfo) {
            $admissions = $this->getPatientAdmissions($hn, true, true);
            if (! $admissions['found']) {
                return $admissions;
            }
            $admissions['response']['Response'][0]['Episode'] = [$admissions['response']['Response'][0]['Episode'][0]];
            if (blank(data_get($admissions, $rawDischargedAt))) {
                Cache::put($cacheKey, $admissions['response']['Response'][0]['Episode'][0]['EpisodeNumber'], 600);
            }

            return $admissions;
        }

        $admissions = $this->getPatientAdmissions($hn, false, $withSensitiveInfo);
        if ($admissions['found'] ?? false) {
            $admission = array_shift($admissions['admissions']);
            $admission['patient'] = $admissions['patient'];
            if (blank($admission['discharged_at'])) {
                Cache::put($cacheKey, $admission['an'], 600);
            }

            return $admission;
        } else {
            $admissions['patient'] = $this->getPatient('hn', $hn, false, $withSensitiveInfo);

            return $admissions;
        }
    }

    public function getAdmissionPagination(string $dateRef, int $pageNo, int $itemsPerPage): array
    {
        $body = [
            'request' => [
                '_format' => 'json',
                'subsystem' => 'SYS_1',
                'AdmittedDateTime' => $dateRef,
                'Pagenumber' => $pageNo,
                'Rowspage' => $itemsPerPage,
            ],
        ];

        return $this->callAdmissionDSL($body, 'admission-pagination');
    }

    protected function callAdmissionDSL(array $body, string $debugLabel): array
    {
        try {
            $response = Http::withToken($this->API_TOKEN)
                ->withOptions(['verify' => false])
                ->post(config('si_dsl.admission_endpoint'), $body);
        } catch (Exception $e) {
            Log::error($debugLabel.'@'.$e->getMessage());

            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }

        if ($response->status() !== 200) {
            return [
                'ok' => true,
                'found' => false,
                'status' => $response->status(),
                'body' => $response->body(),
            ];
        }

        $response = $response->json();
        $resource = $response['Response'][0];
        if (array_key_exists('Response_No', $resource)) {
            return [
                'ok' => true,
                'found' => false,
            ];
        }

        return [
            'ok' => true,
            'found' => true,
            'response' => $response,
        ];
    }

    protected function transformEpisode(array $episode, array $patient, bool $withSensitiveInfo): array
    {
        return [
            'ok' => true,
            'found' => true,
            'alive' => $patient['alive'],
            'hn' => $patient['hn'],
            'an' => $episode['EpisodeNumber'],
            'dob' => $withSensitiveInfo ? $patient['dob'] : null,
            'gender' => $patient['gender'],
            'patient_name' => $patient['patient_name'],
            'ward_number' => $episode['AdmittedWardCode'],
            'ward_name' => $episode['AdmittedWardName'],
            'ward_name_short' => null,
            'admitted_at' => $episode['AdmittedDateTime'],
            'discharged_at' => $episode['DischargeDateTime'],
            /*'attending_admit' => $episode['PhysicianAdmitName'],
            'attending_license_no_admit' => $episode['PhysicianAdmitCode'],*/
            'attending' => $episode['PhysicianMasterName'],
            'attending_license_no' => $episode['PhysicianMasterCode'],
            'discharge_type' => $episode['DischargeTypeLongName'] ? strtoupper($episode['DischargeTypeLongName']) : null,
            'discharge_status' => $episode['DischargeStatusLongName'] ? strtoupper($episode['DischargeStatusLongName']) : null,
            'department' => null,
            'division' => null,
        ];
    }
}
