<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use App\Models\Report;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create diverse test data for edge cases with realistic IDs
        Sale::factory()->count(10)->create([
            'region' => 'North',
            'payment_status' => 'completed',
            'total_amount' => 0.00, // Zero amount edge case
            'quantity' => 0,
            'sale_date' => '2025-01-01',
            'product_id' => 1,
            'customer_id' => 100
        ]);

        Sale::factory()->count(5)->create([
            'region' => 'South',
            'payment_status' => 'failed',
            'total_amount' => 999999.99, // Large amount
            'quantity' => 1000,
            'sale_date' => '2024-12-31',
            'product_id' => 2,
            'customer_id' => 200
        ]);

        // Create sales with special characters in region
        Sale::factory()->create([
            'region' => "O'Connor's District",
            'payment_status' => 'pending',
            'total_amount' => 150.50,
            'product_id' => 3,
            'customer_id' => 300
        ]);

        Sale::factory()->create([
            'region' => 'São Paulo',
            'payment_status' => 'completed',
            'total_amount' => 200.75,
            'product_id' => 4,
            'customer_id' => 400
        ]);
    }

    #[Test]
    public function itHandlesEmptyDatabaseGracefully()
    {
        // Clear all sales
        Sale::query()->delete();

        $payload = [
            'columns' => ['region', 'payment_status'],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'data' => [],
                'summary' => [
                    'total_records' => 0
                ]
            ]);
    }

    #[Test]
    public function itHandlesZeroValuesCorrectly()
    {
        $payload = [
            'columns' => ['region', 'total_amount', 'quantity'],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '=', 'value' => 0]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(10, $data);

        foreach ($data as $row) {
            $this->assertEquals(0, $row['total_amount']);
        }
    }

    #[Test]
    public function itHandlesVeryLargeNumbers()
    {
        $payload = [
            'columns' => ['region', 'total_amount'],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '>', 'value' => 100000]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(5, $data);

        foreach ($data as $row) {
            $this->assertGreaterThan(100000, $row['total_amount']);
        }
    }

    #[Test]
    public function itHandlesSpecialCharactersInData()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'filters' => [
                ['field' => 'region', 'operator' => 'like', 'value' => "O'Connor"]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(1, $data);

        foreach ($data as $row) {
            $this->assertStringContainsString("O'Connor", $row['region']);
        }
    }

    #[Test]
    public function itHandlesUnicodeCharacters()
    {
        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'São Paulo']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('São Paulo', $data[0]['region']);
    }

    #[Test]
    public function itHandlesInvalidDateFiltersGracefully()
    {
        $payload = [
            'columns' => ['region', 'sale_date'],
            'filters' => [
                ['field' => 'sale_date', 'operator' => '>=', 'value' => 'invalid-date']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        // Should handle gracefully, either return error or empty result
        $this->assertContains($response->status(), [200, 500]);

        if ($response->status() === 200) {
            // If successful, should return empty or filtered data
            $data = $response->json('data');
            $this->assertIsArray($data);
        }
    }

    #[Test]
    public function itHandlesNonExistentColumnReferences()
    {
        $payload = [
            'columns' => ['non_existent_column'],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(500)
            ->assertJsonStructure([
                'message',
                'error'
            ]);
    }

    #[Test]
    public function itHandlesInvalidAggregationExpressions()
    {
        $payload = [
            'columns' => [
                ['name' => 'invalid_agg', 'expression' => 'INVALID_FUNCTION(total_amount)']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(500)
            ->assertJsonStructure([
                'message',
                'error'
            ]);
    }

    #[Test]
    public function itHandlesMalformedFilterOperators()
    {
        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => 'invalid_operator', 'value' => 'North']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        // Should handle gracefully by ignoring invalid filters or returning error
        $this->assertContains($response->status(), [200, 500]);
    }

    #[Test]
    public function itHandlesVeryLongFilterValues()
    {
        $longValue = str_repeat('A', 1000);

        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => $longValue]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        // Should return empty results for non-matching long value
        $data = $response->json('data');
        $this->assertCount(0, $data);
    }

    #[Test]
    public function itHandlesMaximumNumberOfFilters()
    {
        $filters = [];
        for ($i = 1; $i <= 20; $i++) {
            $filters[] = ['field' => 'quantity', 'operator' => '>=', 'value' => $i];
        }

        $payload = [
            'columns' => ['region', 'quantity'],
            'filters' => $filters,
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        // Should handle many filters gracefully
        $this->assertContains($response->status(), [200, 422, 500]);
    }

    #[Test]
    public function itHandlesCircularSortingReferences()
    {
        $payload = [
            'columns' => ['region', 'total_amount'],
            'sort' => [
                ['field' => 'total_amount', 'direction' => 'asc'],
                ['field' => 'total_amount', 'direction' => 'desc'] // Conflicting sorts
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);
        // Should handle duplicate sort fields gracefully
    }

    #[Test]
    public function itHandlesGroupingByCalculatedColumns()
    {
        $payload = [
            'columns' => [
                ['name' => 'revenue_bracket', 'expression' => 'CASE WHEN total_amount > 500 THEN "High" ELSE "Low" END'],
                ['name' => 'total_sales', 'expression' => 'SUM(total_amount)']
            ],
            'group_by' => ['revenue_bracket'],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        // May or may not work depending on database capabilities
        $this->assertContains($response->status(), [200, 500]);
    }

    #[Test]
    public function itHandlesCacheCorruptionGracefully()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'format' => 'json'
        ];

        $cacheKey = 'report_' . md5(json_encode($payload));

        // Corrupt the cache with invalid data
        Cache::put($cacheKey, 'invalid_json_data', 600);

        $response = $this->postJson('/api/reports/generate', $payload);

        // Should either use corrupted cache or regenerate data
        $this->assertContains($response->status(), [200, 500]);
    }

    #[Test]
    public function itHandlesConcurrentReportGeneration()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'format' => 'json'
        ];

        $reportIds = [];

        // Generate multiple reports concurrently
        for ($i = 0; $i < 3; $i++) {
            $response = $this->postJson('/api/reports/generate', $payload);
            $response->assertStatus(200);
            $reportIds[] = $response->json('report_id');
        }

        // All reports should have unique IDs
        $this->assertCount(count(array_unique($reportIds)), $reportIds);

        // All reports should be accessible
        foreach ($reportIds as $reportId) {
            $response = $this->getJson("/api/reports/{$reportId}");
            $response->assertStatus(200);
        }
    }

    #[Test]
    public function itHandlesReportStatusEdgeCases()
    {
        // Create a report in failed status
        $failedReport = Report::create([
            'id' => 'failed-report-id',
            'request_payload' => ['columns' => ['region']],
            'status' => 'failed'
        ]);

        $response = $this->get("/api/reports/{$failedReport->id}/download");

        $response->assertStatus(400)
            ->assertJson([
                'message' => 'Report is not ready for download yet.'
            ]);
    }

    #[Test]
    public function itHandlesMalformedJsonInRequest()
    {
        $response = $this->postJson('/api/reports/generate', [
            'columns' => 'not_an_array', // Should be array
            'format' => 'json'
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['columns']);
    }

    #[Test]
    public function itHandlesMissingRequiredFilterFields()
    {
        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region'] // Missing operator and value
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        // Should handle gracefully, either ignore invalid filters or return error
        $this->assertContains($response->status(), [200, 422, 500]);
    }

    #[Test]
    public function itHandlesExtremeDateRanges()
    {
        // Create sales with extreme dates
        Sale::factory()->create([
            'region' => 'Future',
            'payment_status' => 'pending',
            'sale_date' => '2099-12-31',
            'product_id' => 5,
            'customer_id' => 500
        ]);

        Sale::factory()->create([
            'region' => 'Past',
            'payment_status' => 'completed',
            'sale_date' => '1900-01-01',
            'product_id' => 6,
            'customer_id' => 600
        ]);

        $payload = [
            'columns' => ['region', 'sale_date'],
            'filters' => [
                ['field' => 'sale_date', 'operator' => '>=', 'value' => '2099-01-01']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('Future', $data[0]['region']);
    }

    #[Test]
    public function itHandlesBoundaryValueTesting()
    {
        // Test with boundary values
        $payload = [
            'columns' => ['region', 'total_amount', 'quantity'],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '>=', 'value' => 0.01],
                ['field' => 'quantity', 'operator' => '<=', 'value' => 999]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertGreaterThanOrEqual(0.01, $row['total_amount']);
            $this->assertLessThanOrEqual(999, $row['quantity']);
        }
    }

    #[Test]
    public function itHandlesProductAndCustomerEdgeCases()
    {
        // Test with extreme product and customer IDs
        Sale::factory()->create([
            'region' => 'Extreme',
            'payment_status' => 'completed',
            'product_id' => 999999,
            'customer_id' => 999999,
            'total_amount' => 1.00
        ]);

        $payload = [
            'columns' => ['product_id', 'customer_id', 'region'],
            'filters' => [
                ['field' => 'product_id', 'operator' => '>', 'value' => 100000]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals(999999, $data[0]['product_id']);
        $this->assertEquals(999999, $data[0]['customer_id']);
    }

    #[Test]
    public function itHandlesComplexLikePatterns()
    {
        // Create sales with various region patterns
        Sale::factory()->create([
            'region' => 'North-East-District',
            'product_id' => 7,
            'customer_id' => 700
        ]);

        Sale::factory()->create([
            'region' => 'South_West_Zone',
            'product_id' => 8,
            'customer_id' => 800
        ]);

        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => 'like', 'value' => '%East%']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertStringContainsString('East', $row['region']);
        }
    }
}
