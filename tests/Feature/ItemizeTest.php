<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ItemizeTest extends TestCase
{
    private const HEALTHCARE_URL = 'https://dsl.test/HealthcareService';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'si_dsl.healthcare_service_endpoint' => self::HEALTHCARE_URL,
            'itemize.service_url' => 'https://master.test/',
            'itemize.id' => 'test-client',
            'itemize.secret' => 'test-secret',
        ]);
        cache()->put('si-med-client-token', 'dsl-token');
        cache()->put('item-master-auth-token', 'master-token');
        Http::preventStrayRequests();
        Sanctum::actingAs(new User, ['item:master', 'rate-limit:none']);
        $this->withToken('test-caller');
        $this->withoutMiddleware(InvokeDeferredCallbacks::class);
    }

    public static function healthcareLookups(): array
    {
        return [
            ['clinic', 'C', null],
            ['clinic', 'C', '1102'],
            ['pharmacy', 'PH', null],
            ['pharmacy', 'PH', '0012'],
        ];
    }

    #[DataProvider('healthcareLookups')]
    public function test_healthcare_lookup_returns_the_full_bundle(string $category, string $type, ?string $id): void
    {
        $entries = [['resource' => ['id' => 'first']]];
        if ($id === null) {
            $entries[] = ['resource' => ['id' => 'second']];
        }
        $bundle = ['resourceType' => 'Bundle', 'total' => count($entries), 'entry' => $entries];
        $query = array_filter(['service-type' => $type, 'identifier' => $id]);
        $url = self::HEALTHCARE_URL.'?'.http_build_query($query);
        Http::fake([$url => Http::response($bundle)]);

        $this->postJson('/api/itemize', array_filter(['category' => $category, 'id' => $id]))
            ->assertOk()->assertExactJson(['ok' => true, 'found' => true, 'response' => $bundle]);

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === $url && $request->hasHeader('Authorization', 'Bearer dsl-token'));
    }

    public function test_empty_bundle_omits_response(): void
    {
        Http::fake([self::HEALTHCARE_URL.'*' => Http::response(['resourceType' => 'Bundle', 'total' => 0])]);

        $this->postJson('/api/itemize', ['category' => 'clinic'])
            ->assertOk()->assertExactJson(['ok' => true, 'found' => false]);
    }

    public function test_invalid_identifier_returns_the_full_operation_outcome(): void
    {
        $outcome = ['resourceType' => 'OperationOutcome', 'issue' => [['diagnostics' => 'Invalid identifier value']]];
        Http::fakeSequence()->push($outcome, 400)->push($outcome, 200);

        foreach (['clinic', 'pharmacy'] as $category) {
            $this->postJson('/api/itemize', ['category' => $category, 'id' => 'invalid'])
                ->assertOk()->assertExactJson(['ok' => false, 'found' => false, 'response' => $outcome]);
        }
    }

    public function test_existing_categories_use_the_item_master_and_keep_the_items_field(): void
    {
        $items = [['name' => 'Example']];
        Http::fake(function (Request $request) use ($items) {
            $category = basename(parse_url($request->url(), PHP_URL_PATH));
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer master-token'));
            if (in_array($category, ['drug', 'supply'])) {
                $this->assertSame('POST', $request->method());
                $this->assertSame(['search_text' => 'sample', 'item_status' => 'Enable'], $request->data());
            } else {
                $this->assertSame('GET', $request->method());
                $this->assertSame('date_in='.now()->firstOfYear()->format('Ymd'), parse_url($request->url(), PHP_URL_QUERY));
            }

            return Http::response([$category => $items]);
        });

        foreach (['drug', 'supply', 'department', 'doctor', 'title'] as $category) {
            $this->postJson('/api/itemize', ['category' => $category, 'search' => 'sample', 'item_status' => 'Enable', 'id' => 123])
                ->assertOk()->assertExactJson(['ok' => true, 'found' => true, 'items' => $items]);
        }
    }
}
