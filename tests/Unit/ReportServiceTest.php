<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use App\Services\ReportService;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReportServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ReportService $reportService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reportService = new ReportService();

        // Create test data with realistic product and customer IDs
        Sale::factory()->count(20)->create([
            'region' => 'North',
            'payment_status' => 'completed',
            'total_amount' => 1000.00,
            'quantity' => 5,
            'product_id' => 1,
            'customer_id' => 100,
            'sale_date' => '2025-01-15'
        ]);

        Sale::factory()->count(15)->create([
            'region' => 'South',
            'payment_status' => 'pending',
            'total_amount' => 500.00,
            'quantity' => 2,
            'product_id' => 2,
            'customer_id' => 200,
            'sale_date' => '2025-02-10'
        ]);

        Sale::factory()->count(10)->create([
            'region' => 'East',
            'payment_status' => 'failed',
            'total_amount' => 750.00,
            'quantity' => 3,
            'product_id' => 3,
            'customer_id' => 300,
            'sale_date' => '2025-03-05'
        ]);
    }

    #[Test]
    public function itCanGenerateBasicReport()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount']
        ];

        $result = $this->reportService->generate($payload);

        $this->assertIsArray($result);
        $this->assertCount(45, $result); // Total test records

        foreach ($result as $row) {
            $this->assertArrayHasKey('region', $row);
            $this->assertArrayHasKey('payment_status', $row);
            $this->assertArrayHasKey('total_amount', $row);
        }
    }

    #[Test]
    public function itPpliesEqualityFiltersCorrectly()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'North']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(20, $result); // North region records

        foreach ($result as $row) {
            $this->assertEquals('North', $row['region']);
        }
    }

    #[Test]
    public function itAppliesComparisonFiltersCorrectly()
    {
        $payload = [
            'columns' => ['region', 'total_amount'],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '>', 'value' => 750]
            ]
        ];

        $result = $this->reportService->generate($payload);

        foreach ($result as $row) {
            $this->assertGreaterThan(750, $row['total_amount']);
        }
    }

    #[Test]
    public function itAppliesInFiltersCorrectly()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'filters' => [
                ['field' => 'payment_status', 'operator' => 'in', 'value' => ['completed', 'pending']]
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(35, $result); // completed (20) + pending (15)

        foreach ($result as $row) {
            $this->assertContains($row['payment_status'], ['completed', 'pending']);
        }
    }

    #[Test]
    public function itAppliesLikeFiltersCorrectly()
    {
        // Create a sale with a specific region for testing
        Sale::factory()->create([
            'region' => 'Northern District',
            'product_id' => 4,
            'customer_id' => 400
        ]);

        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => 'like', 'value' => 'North']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertGreaterThan(20, count($result)); // At least the North region + Northern District

        foreach ($result as $row) {
            $this->assertStringContainsString('North', $row['region']);
        }
    }

    #[Test]
    public function itAppliesMultipleFilters()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'North'],
                ['field' => 'total_amount', 'operator' => '>=', 'value' => 500]
            ]
        ];

        $result = $this->reportService->generate($payload);

        foreach ($result as $row) {
            $this->assertEquals('North', $row['region']);
            $this->assertGreaterThanOrEqual(500, $row['total_amount']);
        }
    }

    #[Test]
    public function itHandlesCalculatedColumns()
    {
        $payload = [
            'columns' => [
                'region',
                ['name' => 'total_sales', 'expression' => 'SUM(total_amount)'],
                ['name' => 'avg_quantity', 'expression' => 'AVG(quantity)']
            ],
            'group_by' => ['region']
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(3, $result); // 3 regions in test data

        foreach ($result as $row) {
            $this->assertArrayHasKey('region', $row);
            $this->assertArrayHasKey('total_sales', $row);
            $this->assertArrayHasKey('avg_quantity', $row);
            $this->assertIsNumeric($row['total_sales']);
            $this->assertIsNumeric($row['avg_quantity']);
            $this->assertContains($row['region'], ['North', 'South', 'East']);
        }
    }

    #[Test]
    public function itAppliesGroupByCorrectly()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'group_by' => ['region', 'payment_status']
        ];

        $result = $this->reportService->generate($payload);

        // Should have unique combinations of region and payment_status
        $combinations = [];
        foreach ($result as $row) {
            $key = $row['region'] . '|' . $row['payment_status'];
            $this->assertNotContains($key, $combinations, 'Duplicate group combination found');
            $combinations[] = $key;
        }

        $this->assertCount(3, $result); // North-completed, South-pending, East-failed
    }

    #[Test]
    public function itAppliesSortingCorrectly(): void
    {
        $payload = [
            'columns' => ['region', 'total_amount'],
            'sort' => [
                ['field' => 'total_amount', 'direction' => 'desc']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(45, $result);

        $count = count($result);

        // Verify descending order
        for ($i = 1; $i < $count; $i++) {
            $this->assertGreaterThanOrEqual(
                $result[$i]['total_amount'],
                $result[$i - 1]['total_amount']
            );
        }
    }

    #[Test]
    public function itAppliesMultipleSortFields()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'sort' => [
                ['field' => 'region', 'direction' => 'asc'],
                ['field' => 'total_amount', 'direction' => 'desc']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(45, $result);

        // Basic verification that sorting was applied
        $this->assertIsArray($result);

        // Check that regions are sorted alphabetically
        $regions = array_column($result, 'region');
        $uniqueRegions = array_unique($regions);
        $sortedRegions = $uniqueRegions;
        sort($sortedRegions);
        $this->assertEquals($sortedRegions, array_values($uniqueRegions));
    }

    #[Test]
    public function itCachesResults()
    {
        Cache::flush();

        $payload = [
            'columns' => ['region', 'payment_status']
        ];

        // First call should hit database
        $result1 = $this->reportService->generate($payload);

        // Second call should use cache
        $result2 = $this->reportService->generate($payload);

        $this->assertEquals($result1, $result2);

        // Verify cache key exists
        $cacheKey = 'report_' . md5(json_encode($payload));
        $this->assertTrue(Cache::has($cacheKey));
    }

    #[Test]
    public function itCanStreamResults()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount']
        ];

        $streamedData = [];

        $this->reportService->stream($payload, function ($row) use (&$streamedData) {
            $streamedData[] = $row;
        });

        $this->assertCount(45, $streamedData);

        foreach ($streamedData as $row) {
            $this->assertArrayHasKey('region', $row);
            $this->assertArrayHasKey('payment_status', $row);
            $this->assertArrayHasKey('total_amount', $row);
        }
    }

    #[Test]
    public function itStreamsWithFilters()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'North']
            ]
        ];

        $streamedData = [];

        $this->reportService->stream($payload, function ($row) use (&$streamedData) {
            $streamedData[] = $row;
        });

        $this->assertCount(20, $streamedData);

        foreach ($streamedData as $row) {
            $this->assertEquals('North', $row['region']);
        }
    }

    #[Test]
    public function itCanGetAvailableColumns()
    {
        $columns = $this->reportService->getAvailableColumns();

        $this->assertIsArray($columns);
        $this->assertGreaterThan(0, count($columns));

        foreach ($columns as $column) {
            $this->assertArrayHasKey('name', $column);
            $this->assertArrayHasKey('label', $column);
            $this->assertIsString($column['name']);
            $this->assertIsString($column['label']);
        }

        // Verify expected columns exist
        $columnNames = array_column($columns, 'name');
        $this->assertContains('region', $columnNames);
        $this->assertContains('payment_status', $columnNames);
        $this->assertContains('total_amount', $columnNames);
        $this->assertContains('product_id', $columnNames);
        $this->assertContains('customer_id', $columnNames);
    }

    #[Test]
    public function itHandlesEmptyResults()
    {
        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'NonExistentRegion']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    #[Test]
    public function itThrowsExceptionForInvalidColumn()
    {
        $this->expectException(\Exception::class);

        $payload = [
            'columns' => ['non_existent_column']
        ];

        $this->reportService->generate($payload);
    }

    #[Test]
    public function itHandlesComplexQueries()
    {
        $payload = [
            'columns' => [
                'region',
                ['name' => 'total_revenue', 'expression' => 'SUM(total_amount)'],
                ['name' => 'order_count', 'expression' => 'COUNT(*)'],
                ['name' => 'avg_order_value', 'expression' => 'AVG(total_amount)']
            ],
            'filters' => [
                ['field' => 'total_amount', 'operator' => '>', 'value' => 100]
            ],
            'group_by' => ['region'],
            'sort' => [
                ['field' => 'total_revenue', 'direction' => 'desc']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(3, $result); // 3 regions

        foreach ($result as $row) {
            $this->assertArrayHasKey('region', $row);
            $this->assertArrayHasKey('total_revenue', $row);
            $this->assertArrayHasKey('order_count', $row);
            $this->assertArrayHasKey('avg_order_value', $row);

            $this->assertIsNumeric($row['total_revenue']);
            $this->assertIsNumeric($row['order_count']);
            $this->assertIsNumeric($row['avg_order_value']);
            $this->assertContains($row['region'], ['North', 'South', 'East']);
        }
    }

    #[Test]
    public function itHandlesDateFiltering()
    {
        $payload = [
            'columns' => ['region', 'sale_date', 'total_amount'],
            'filters' => [
                ['field' => 'sale_date', 'operator' => '>=', 'value' => '2025-02-01']
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(25, $result); // South (15) + East (10)

        foreach ($result as $row) {
            $this->assertGreaterThanOrEqual('2025-02-01', $row['sale_date']);
        }
    }

    #[Test]
    public function itHandlesProductAndCustomerFiltering()
    {
        $payload = [
            'columns' => ['product_id', 'customer_id', 'region', 'total_amount'],
            'filters' => [
                ['field' => 'product_id', 'operator' => 'in', 'value' => [1, 2]]
            ]
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(35, $result); // North (20) + South (15)

        foreach ($result as $row) {
            $this->assertContains($row['product_id'], [1, 2]);
        }
    }

    #[Test]
    public function itHandlesQuantityAggregations()
    {
        $payload = [
            'columns' => [
                'payment_status',
                ['name' => 'total_quantity', 'expression' => 'SUM(quantity)'],
                ['name' => 'avg_quantity', 'expression' => 'AVG(quantity)'],
                ['name' => 'max_quantity', 'expression' => 'MAX(quantity)']
            ],
            'group_by' => ['payment_status']
        ];

        $result = $this->reportService->generate($payload);

        $this->assertCount(3, $result); // completed, pending, failed

        foreach ($result as $row) {
            $this->assertArrayHasKey('payment_status', $row);
            $this->assertArrayHasKey('total_quantity', $row);
            $this->assertArrayHasKey('avg_quantity', $row);
            $this->assertArrayHasKey('max_quantity', $row);

            $this->assertIsNumeric($row['total_quantity']);
            $this->assertIsNumeric($row['avg_quantity']);
            $this->assertIsNumeric($row['max_quantity']);
            $this->assertContains($row['payment_status'], ['completed', 'pending', 'failed']);
        }
    }
}
