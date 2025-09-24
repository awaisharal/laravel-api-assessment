<?php 
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReportService
{
    protected int $cacheTtl = 600; // 10 minutes

    public function generate(array $payload): array
    {
        try {
            $cacheKey = 'report_' . md5(json_encode($payload));

            return Cache::remember($cacheKey, $this->cacheTtl, function () use ($payload) {
                $query = DB::table('sales');

                // Filters
                if (!empty($payload['filters'])) {
                    foreach ($payload['filters'] as $filter) {
                        $field    = $filter['field'];
                        $operator = strtolower($filter['operator']);
                        $value    = $filter['value'];

                        switch ($operator) {
                            case '=': 
                            case '>=': 
                            case '<=': 
                            case '<': 
                            case '>': 
                                $query->where($field, $operator, $value);
                                break;
                            case 'in':
                                $query->whereIn($field, (array) $value);
                                break;
                            case 'like':
                                $query->where($field, 'like', "%{$value}%");
                                break;
                        }
                    }
                }

                // Columns
                $selects = [];
                foreach ($payload['columns'] as $col) {
                    if (is_array($col) && isset($col['expression'])) {
                        $selects[] = DB::raw("{$col['expression']} as {$col['name']}");
                    } else {
                        $selects[] = $col;
                    }
                }
                $query->select($selects);

                // Group by
                if (!empty($payload['group_by'])) {
                    $query->groupBy($payload['group_by']);
                }

                // Sorting
                if (!empty($payload['sort'])) {
                    foreach ($payload['sort'] as $sort) {
                        $query->orderBy($sort['field'], $sort['direction'] ?? 'asc');
                    }
                }

                // Use cursor() for memory-efficient streaming
                return $query->cursor()->map(fn($row) => (array) $row)->toArray();
            });
        } catch (Throwable $e) {
            Log::error("ReportService generate() failed: " . $e->getMessage(), [
                'payload' => $payload,
                'trace'   => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function stream(array $payload, callable $callback): void
    {
        try {
            $query = DB::table('sales');

            // Filters
            if (!empty($payload['filters'])) {
                foreach ($payload['filters'] as $filter) {
                    $field    = $filter['field'];
                    $operator = strtolower($filter['operator']);
                    $value    = $filter['value'];

                    switch ($operator) {
                        case '=': 
                        case '>=':
                        case '<=':
                        case '<':
                        case '>':
                            $query->where($field, $operator, $value);
                            break;
                        case 'in':
                            $query->whereIn($field, (array)$value);
                            break;
                        case 'like':
                            $query->where($field, 'like', "%{$value}%");
                            break;
                    }
                }
            }

            // Columns
            $selects = [];
            foreach ($payload['columns'] as $col) {
                if (is_array($col) && isset($col['expression'])) {
                    $selects[] = DB::raw("{$col['expression']} as {$col['name']}");
                } else {
                    $selects[] = $col;
                }
            }
            $query->select($selects);

            // Group by
            if (!empty($payload['group_by'])) {
                $query->groupBy($payload['group_by']);
            }

            // Sorting
            if (!empty($payload['sort'])) {
                foreach ($payload['sort'] as $sort) {
                    $query->orderBy($sort['field'], $sort['direction'] ?? 'asc');
                }
            }

            // Stream rows with cursor
            foreach ($query->cursor() as $row) {
                $callback((array)$row);
            }

        } catch (Throwable $e) {
            Log::error("ReportService stream() failed: " . $e->getMessage(), [
                'payload' => $payload,
                'trace'   => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function getAvailableColumns(): array
    {
        try {
            $columns = Schema::getColumnListing('sales');

            return collect($columns)->map(fn($col) => [
                'name'  => $col,
                'label' => ucwords(str_replace('_', ' ', $col)),
            ])->toArray();
        } catch (Throwable $e) {
            Log::error("Fetching schema columns failed: " . $e->getMessage());
            throw $e;
        }
    }
}