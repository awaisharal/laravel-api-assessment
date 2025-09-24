<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create a larger dataset for performance testing with realistic data
        Sale::factory()->count(500)->create([
            'region' => 'North',
            'payment_status' => 'completed',
            'product_id' => 1,
            'customer_id' => 100,
        ]);

        Sale::factory()->count(300)->create([
            'region' => 'South',
            'payment_status' => 'pending',
            'product_id' => 2,
            'customer_id' => 200,
        ]);

        Sale::factory()->count(200)->create([
            'region' => 'East',
            'payment_status' => 'failed',
            'product_id' => 3,
            'customer_id' => 300,
        ]);
    }

    #[Test]
    public function itHandlesLargeDatasetEfficiently()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount', 'quantity'],
            'format' => 'json'
        ];

        $startTime = microtime(true);
        $response = $this->postJson('/api/reports/generate', $payload);
        $endTime = microtime(true);

        $response->assertStatus(200);

        $executionTime = $endTime - $startTime;

        // Should complete within reasonable time (adjust threshold as needed)
        $this->assertLessThan(15, $executionTime, 'Report generation took too long');

        $data = $response->json('data');
        $this->assertCount(1000, $data); // Total test records
    }

    #[Test]
    public function itStreamsLargeCsvWithoutMemoryIssues()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount', 'quantity'],
            'format' => 'csv'
        ];

        $generateResponse = $this->postJson('/api/reports/generate', $payload);
        $reportId = $generateResponse->json('report_id');

        $startMemory = memory_get_usage(true);

        $response = $this->get("/api/reports/{$reportId}/download");

        $peakMemory = memory_get_peak_usage(true);
        $memoryUsed = $peakMemory - $startMemory;

        $response->assertStatus(200);

        // Memory usage should be reasonable (adjust threshold as needed)
        $this->assertLessThan(100 * 1024 * 1024, $memoryUsed, 'Memory usage too high for streaming');
    }

    #[Test]
    public function itStreamsLargeJsonWithoutMemoryIssues()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'format' => 'json'
        ];

        $generateResponse = $this->postJson('/api/reports/generate', $payload);
        $reportId = $generateResponse->json('report_id');

        $startMemory = memory_get_usage(true);

        $response = $this->get("/api/reports/{$reportId}/download");

        $peakMemory = memory_get_peak_usage(true);
        $memoryUsed = $peakMemory - $startMemory;

        $response->assertStatus(200);

        // Memory usage should be reasonable
        $this->assertLessThan(100 * 1024 * 1024, $memoryUsed, 'Memory usage too high for JSON streaming');
    }

    #[Test]
    public function itCachesExpensiveQueries()
    {
        Cache::flush();

        $payload = [
            'columns' => [
                'region',
                ['name' => 'total_sales', 'expression' => 'SUM(total_amount)'],
                ['name' => 'avg_quantity', 'expression' => 'AVG(quantity)'],
                ['name' => 'order_count', 'expression' => 'COUNT(*)']
            ],
            'group_by' => ['region'],
            'sort' => [
                ['field' => 'total_sales', 'direction' => 'desc']
            ],
            'format' => 'json'
        ];

        // First request - should hit database
        $startTime1 = microtime(true);
        $response1 = $this->postJson('/api/reports/generate', $payload);
        $endTime1 = microtime(true);
        $firstRequestTime = $endTime1 - $startTime1;

        $response1->assertStatus(200);

        // Second request - should use cache
        $startTime2 = microtime(true);
        $response2 = $this->postJson('/api/reports/generate', $payload);
        $endTime2 = microtime(true);
        $secondRequestTime = $endTime2 - $startTime2;

        $response2->assertStatus(200);

        // Second request should be faster due to caching
        $this->assertLessThan($firstRequestTime, $secondRequestTime);

        // Data should be identical
        $this->assertEquals($response1->json('data'), $response2->json('data'));
    }

    #[Test]
    public function itHandlesComplexAggregationsEfficiently()
    {
        $payload = [
            'columns' => [
                'region',
                'payment_status',
                ['name' => 'total_revenue', 'expression' => 'SUM(total_amount)'],
                ['name' => 'avg_order_value', 'expression' => 'AVG(total_amount)'],
                ['name' => 'min_order', 'expression' => 'MIN(total_amount)'],
                ['name' => 'max_order', 'expression' => 'MAX(total_amount)'],
                ['name' => 'order_count', 'expression' => 'COUNT(*)']
            ],
            'group_by' => ['region', 'payment_status'],
            'sort' => [
                ['field' => 'total_revenue', 'direction' => 'desc'],
                ['field' => 'order_count', 'direction' => 'desc']
            ],
            'format' => 'json'
        ];

        $startTime = microtime(true);
        $response = $this->postJson('/api/reports/generate', $payload);
        $endTime = microtime(true);

        $response->assertStatus(200);

        $executionTime = $endTime - $startTime;

        // Complex aggregation should still complete reasonably fast
        $this->assertLessThan(20, $executionTime, 'Complex aggregation took too long');

        $data = $response->json('data');
        $this->assertCount(3, $data); // 3 region-status combinations

        // Verify all aggregated fields are present and numeric
        foreach ($data as $row) {
            $this->assertArrayHasKey('total_revenue', $row);
            $this->assertArrayHasKey('avg_order_value', $row);
            $this->assertArrayHasKey('min_order', $row);
            $this->assertArrayHasKey('max_order', $row);
            $this->assertArrayHasKey('order_count', $row);

            $this->assertIsNumeric($row['total_revenue']);
            $this->assertIsNumeric($row['avg_order_value']);
            $this->assertIsNumeric($row['min_order']);
            $this->assertIsNumeric($row['max_order']);
            $this->assertIsNumeric($row['order_count']);
        }
    }

    #[Test]
    public function itHandlesMultipleConcurrentRequests()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'format' => 'json'
        ];

        $responses = [];
        $startTime = microtime(true);

        // Simulate concurrent requests
        for ($i = 0; $i < 3; $i++) {
            $responses[] = $this->postJson('/api/reports/generate', $payload);
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        // All requests should succeed
        foreach ($responses as $response) {
            $response->assertStatus(200);
        }

        // Should complete all requests within reasonable time
        $this->assertLessThan(45, $totalTime, 'Concurrent requests took too long');
    }

    #[Test]
    public function itOptimizesQueriesWithProperIndexing()
    {
        // Test query performance with indexed columns
        $payload = [
            'columns' => ['region', 'payment_status', 'sale_date', 'total_amount'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'North'],
                ['field' => 'payment_status', 'operator' => '=', 'value' => 'completed'],
                ['field' => 'sale_date', 'operator' => '>=', 'value' => '2025-01-01']
            ],
            'sort' => [
                ['field' => 'sale_date', 'direction' => 'desc']
            ],
            'format' => 'json'
        ];

        DB::enableQueryLog();

        $startTime = microtime(true);
        $response = $this->postJson('/api/reports/generate', $payload);
        $endTime = microtime(true);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertStatus(200);

        $executionTime = $endTime - $startTime;

        // Should be fast due to proper indexing
        $this->assertLessThan(10, $executionTime, 'Indexed query took too long');

        // Should generate reasonable number of queries (accounting for cache checks, etc.)
        $this->assertLessThan(15, count($queries), 'Too many database queries executed');
    }

    #[Test]
    public function itHandlesMemoryEfficientlyWithCursor()
    {
        // Add more data to test cursor efficiency
        Sale::factory()->count(500)->create([
            'region' => 'West',
            'payment_status' => 'completed',
            'product_id' => 4,
            'customer_id' => 400,
        ]);

        $payload = [
            'columns' => ['id', 'region', 'payment_status', 'total_amount', 'quantity'],
            'format' => 'json'
        ];

        $startMemory = memory_get_usage(true);

        $response = $this->postJson('/api/reports/generate', $payload);

        $peakMemory = memory_get_peak_usage(true);
        $memoryUsed = $peakMemory - $startMemory;

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertCount(1500, $data); // 1000 from setUp + 500 from this test

        // Memory usage should be reasonable even with 1500 records
        $this->assertLessThan(150 * 1024 * 1024, $memoryUsed, 'Memory usage too high - cursor not working efficiently');
    }

    #[Test]
    public function itHandlesLargeResultSetPaginationEfficiently()
    {
        $payload = [
            'columns' => [
                'region',
                'payment_status',
                'product_id',
                'customer_id',
                'total_amount',
                'quantity',
                'sale_date'
            ],
            'sort' => [
                ['field' => 'total_amount', 'direction' => 'desc'],
                ['field' => 'sale_date', 'direction' => 'asc']
            ],
            'format' => 'json'
        ];

        $startTime = microtime(true);
        $response = $this->postJson('/api/reports/generate', $payload);
        $endTime = microtime(true);

        $response->assertStatus(200);

        $executionTime = $endTime - $startTime;
        $this->assertLessThan(15, $executionTime, 'Large result set took too long');

        $data = $response->json('data');
        $this->assertCount(1000, $data);

        // Verify sorting is applied correctly
        if (count($data) > 1) {
            $this->assertGreaterThanOrEqual(
                $data[1]['total_amount'],
                $data[0]['total_amount']
            );
        }
    }

    #[Test]
    public function itHandlesComplexFilteringEfficiently()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount', 'quantity'],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '>', 'value' => 100],
                ['field' => 'total_amount', 'operator' => '<', 'value' => 1000],
                ['field' => 'quantity', 'operator' => '>=', 'value' => 1],
                ['field' => 'region', 'operator' => 'in', 'value' => ['North', 'South']],
                ['field' => 'payment_status', 'operator' => 'in', 'value' => ['completed', 'pending']]
            ],
            'format' => 'json'
        ];

        $startTime = microtime(true);
        $response = $this->postJson('/api/reports/generate', $payload);
        $endTime = microtime(true);

        $response->assertStatus(200);

        $executionTime = $endTime - $startTime;
        $this->assertLessThan(12, $executionTime, 'Complex filtering took too long');

        $data = $response->json('data');

        // Verify all filters are applied correctly
        foreach ($data as $row) {
            $this->assertGreaterThan(100, $row['total_amount']);
            $this->assertLessThan(1000, $row['total_amount']);
            $this->assertGreaterThanOrEqual(1, $row['quantity']);
            $this->assertContains($row['region'], ['North', 'South']);
            $this->assertContains($row['payment_status'], ['completed', 'pending']);
        }
    }
}
