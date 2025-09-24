<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use App\Models\Report;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportControllerTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    protected function setUp(): void
    {
        parent::setUp();

        // Create sample sales data for testing with realistic data
        Sale::factory()->count(50)->create([
            'region' => 'North',
            'payment_status' => 'completed',
            'sale_date' => '2025-01-15',
            'product_id' => 1,
            'customer_id' => 100,
        ]);

        Sale::factory()->count(30)->create([
            'region' => 'South',
            'payment_status' => 'pending',
            'sale_date' => '2025-02-10',
            'product_id' => 2,
            'customer_id' => 200,
        ]);

        Sale::factory()->count(25)->create([
            'region' => 'East',
            'payment_status' => 'failed',
            'sale_date' => '2025-03-05',
            'product_id' => 3,
            'customer_id' => 300,
        ]);

        Sale::factory()->count(20)->create([
            'region' => 'West',
            'payment_status' => 'completed',
            'sale_date' => '2025-01-20',
            'product_id' => 4,
            'customer_id' => 400,
        ]);
    }

    #[Test]
    public function itCanGenerateABasicReport()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'quantity', 'total_amount'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'North']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'report_id',
                'data' => [
                    '*' => [
                        'region',
                        'payment_status',
                        'quantity',
                        'total_amount'
                    ]
                ],
                'summary' => [
                    'total_records'
                ]
            ]);

        $this->assertDatabaseHas('reports', [
            'id' => $response->json('report_id'),
            'status' => 'ready'
        ]);

        // Verify data filtering worked
        $data = $response->json('data');
        $this->assertCount(50, $data);
        foreach ($data as $row) {
            $this->assertEquals('North', $row['region']);
        }
    }

    #[Test]
    public function itCanGenerateReportWithCalculatedColumns()
    {
        $payload = [
            'columns' => [
                'region',
                ['name' => 'total_sales', 'expression' => 'SUM(total_amount)'],
                ['name' => 'avg_quantity', 'expression' => 'AVG(quantity)']
            ],
            'group_by' => ['region'],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'report_id',
                'data' => [
                    '*' => [
                        'region',
                        'total_sales',
                        'avg_quantity'
                    ]
                ],
                'summary'
            ]);

        // Verify aggregated data
        $data = $response->json('data');
        $this->assertCount(4, $data); // 4 regions

        foreach ($data as $row) {
            $this->assertArrayHasKey('total_sales', $row);
            $this->assertArrayHasKey('avg_quantity', $row);
            $this->assertIsNumeric($row['total_sales']);
            $this->assertIsNumeric($row['avg_quantity']);
            $this->assertContains($row['region'], ['North', 'South', 'East', 'West']);
        }
    }

    #[Test]
    public function itCanFilterWithMultipleOperators()
    {
        $payload = [
            'columns' => ['region', 'payment_status', 'sale_date', 'total_amount'],
            'filters' => [
                ['field' => 'sale_date', 'operator' => '>=', 'value' => '2025-02-01'],
                ['field' => 'region', 'operator' => 'in', 'value' => ['South', 'East']],
                ['field' => 'total_amount', 'operator' => '>', 'value' => 100]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertGreaterThanOrEqual('2025-02-01', $row['sale_date']);
            $this->assertContains($row['region'], ['South', 'East']);
            $this->assertGreaterThan(100, $row['total_amount']);
        }
    }

    #[Test]
    public function itCanSortResults()
    {
        $payload = [
            'columns' => ['region', 'total_amount'],
            'sort' => [
                ['field' => 'total_amount', 'direction' => 'desc'],
                ['field' => 'region', 'direction' => 'asc']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertGreaterThan(0, count($data));

        // Verify sorting (check first few records)
        if (count($data) > 1) {
            $this->assertGreaterThanOrEqual(
                $data[1]['total_amount'],
                $data[0]['total_amount']
            );
        }
    }

    #[Test]
    public function itValidatesRequiredFields()
    {
        $response = $this->postJson('/api/reports/generate', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['columns']);
    }

    #[Test]
    public function itValidatesFormatField()
    {
        $payload = [
            'columns' => ['region'],
            'format' => 'invalid_format'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['format']);
    }

    #[Test]
    public function itCanRetrieveReportById()
    {
        // First generate a report
        $payload = [
            'columns' => ['region', 'payment_status'],
            'format' => 'json'
        ];

        $generateResponse = $this->postJson('/api/reports/generate', $payload);
        $reportId = $generateResponse->json('report_id');

        // Then retrieve it
        $response = $this->getJson("/api/reports/{$reportId}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'report_id',
                'request_payload',
                'result_summary',
                'status',
                'output_path'
            ])
            ->assertJson([
                'report_id' => $reportId,
                'status' => 'ready'
            ]);
    }

    #[Test]
    public function itReturns404ForNonExistentReport()
    {
        $response = $this->getJson('/api/reports/non-existent-id');

        $response->assertStatus(404)
            ->assertJson([
                'message' => 'Report not found'
            ]);
    }

    #[Test]
    public function itCanDownloadJsonReport()
    {
        // Generate a report first
        $payload = [
            'columns' => ['region', 'payment_status'],
            'format' => 'json'
        ];

        $generateResponse = $this->postJson('/api/reports/generate', $payload);
        $reportId = $generateResponse->json('report_id');

        // Download the report
        $response = $this->get("/api/reports/{$reportId}/download");

        $response->assertStatus(200)
            ->assertHeader('content-type', 'application/json; charset=UTF-8')
            ->assertHeader('content-disposition', "attachment; filename=\"report-{$reportId}.json\"");

        // Verify JSON content
        $content = $response->streamedContent();
        $this->assertJson($content);

        $data = json_decode($content, true);
        $this->assertIsArray($data);
        $this->assertCount(125, $data); // Total test records
    }

    #[Test]
    public function itCanDownloadCsvReport()
    {
        // Generate a CSV report first
        $payload = [
            'columns' => ['region', 'payment_status', 'total_amount'],
            'format' => 'csv'
        ];

        $generateResponse = $this->postJson('/api/reports/generate', $payload);
        $reportId = $generateResponse->json('report_id');

        // Download the report
        $response = $this->get("/api/reports/{$reportId}/download");

        $response->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertHeader('content-disposition', "attachment; filename=\"report-{$reportId}.csv\"");

        // Verify CSV content structure
        $content = $response->streamedContent();
        $lines = explode("\n", trim($content));
        $this->assertGreaterThan(125, count($lines)); // Header + 125 records

        // Check header row (remove BOM if present)
        $firstLine = $lines[0];
        if (substr($firstLine, 0, 3) === "\xEF\xBB\xBF") {
            $firstLine = substr($firstLine, 3);
        }
        $header = str_getcsv($firstLine);
        $this->assertContains('region', $header);
        $this->assertContains('payment_status', $header);
        $this->assertContains('total_amount', $header);
    }

    #[Test]
    public function itPreventsDownloadOfNonReadyReports()
    {
        // Create a report with processing status
        $report = Report::create([
            'id' => 'test-processing-id',
            'request_payload' => ['columns' => ['region']],
            'status' => 'processing'
        ]);

        $response = $this->get("/api/reports/{$report->id}/download");

        $response->assertStatus(400)
            ->assertJson([
                'message' => 'Report is not ready for download yet.'
            ]);
    }

    #[Test]
    public function itCanGetAvailableColumns()
    {
        $response = $this->getJson('/api/reports/columns');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'columns' => [
                    '*' => [
                        'name',
                        'label'
                    ]
                ]
            ]);

        $columns = $response->json('columns');
        $this->assertGreaterThan(0, count($columns));

        // Verify expected columns exist
        $columnNames = array_column($columns, 'name');
        $this->assertContains('region', $columnNames);
        $this->assertContains('payment_status', $columnNames);
        $this->assertContains('total_amount', $columnNames);
        $this->assertContains('product_id', $columnNames);
        $this->assertContains('customer_id', $columnNames);
    }

    #[Test]
    public function itHandlesLikeOperatorFiltering()
    {
        // Create some sales with specific regions for testing
        Sale::factory()->create([
            'region' => 'Northern District',
            'product_id' => 5,
            'customer_id' => 500
        ]);
        Sale::factory()->create([
            'region' => 'Southern Valley',
            'product_id' => 6,
            'customer_id' => 600
        ]);

        $payload = [
            'columns' => ['region'],
            'filters' => [
                ['field' => 'region', 'operator' => 'like', 'value' => 'North']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertStringContainsString('North', $row['region']);
        }
    }

    #[Test]
    public function itCachesIdenticalRequests()
    {
        Cache::flush(); // Clear cache first

        $payload = [
            'columns' => ['region', 'payment_status'],
            'format' => 'json'
        ];

        // First request
        $response1 = $this->postJson('/api/reports/generate', $payload);
        $response1->assertStatus(200);

        // Second identical request should use cache
        $response2 = $this->postJson('/api/reports/generate', $payload);
        $response2->assertStatus(200);

        // Both should have same data
        $this->assertEquals(
            $response1->json('data'),
            $response2->json('data')
        );
    }

    #[Test]
    public function itHandlesEmptyResultsGracefully()
    {
        $payload = [
            'columns' => ['region', 'payment_status'],
            'filters' => [
                ['field' => 'region', 'operator' => '=', 'value' => 'NonExistentRegion']
            ],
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
    public function itHandlesServiceExceptionsGracefully()
    {
        // Test with invalid column to trigger an exception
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

        // Verify report status was updated to failed
        $this->assertDatabaseHas('reports', [
            'status' => 'failed'
        ]);
    }

    #[Test]
    public function itHandlesDateRangeFiltering()
    {
        $payload = [
            'columns' => ['region', 'sale_date', 'payment_status'],
            'filters' => [
                ['field' => 'sale_date', 'operator' => '>=', 'value' => '2025-01-01'],
                ['field' => 'sale_date', 'operator' => '<=', 'value' => '2025-01-31']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertGreaterThanOrEqual('2025-01-01', $row['sale_date']);
            $this->assertLessThanOrEqual('2025-01-31', $row['sale_date']);
        }
    }

    #[Test]
    public function itHandlesComplexGroupingAndSorting()
    {
        $payload = [
            'columns' => [
                'region',
                'payment_status',
                ['name' => 'total_revenue', 'expression' => 'SUM(total_amount)'],
                ['name' => 'order_count', 'expression' => 'COUNT(*)']
            ],
            'group_by' => ['region', 'payment_status'],
            'sort' => [
                ['field' => 'total_revenue', 'direction' => 'desc'],
                ['field' => 'order_count', 'direction' => 'asc']
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertGreaterThan(0, count($data));

        foreach ($data as $row) {
            $this->assertArrayHasKey('region', $row);
            $this->assertArrayHasKey('payment_status', $row);
            $this->assertArrayHasKey('total_revenue', $row);
            $this->assertArrayHasKey('order_count', $row);
            $this->assertIsNumeric($row['total_revenue']);
            $this->assertIsNumeric($row['order_count']);
        }
    }

    #[Test]
    public function itHandlesProductAndCustomerFiltering()
    {
        $payload = [
            'columns' => ['product_id', 'customer_id', 'region', 'total_amount'],
            'filters' => [
                ['field' => 'product_id', 'operator' => 'in', 'value' => [1, 2]],
                ['field' => 'customer_id', 'operator' => '>=', 'value' => 100]
            ],
            'format' => 'json'
        ];

        $response = $this->postJson('/api/reports/generate', $payload);

        $response->assertStatus(200);

        $data = $response->json('data');
        foreach ($data as $row) {
            $this->assertContains($row['product_id'], [1, 2]);
            $this->assertGreaterThanOrEqual(100, $row['customer_id']);
        }
    }
}
