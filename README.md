# Dynamic Report Generator

A flexible Laravel-based report generation system that can process large datasets with custom filtering, grouping, and aggregation rules. The system handles dynamic column selection and supports multiple output formats (JSON and CSV).

## Features

-   **Dynamic Column Selection**: Select specific columns or create calculated fields
-   **Advanced Filtering**: Support for multiple filter operators (=, >=, <=, >, <, in, like)
-   **Grouping & Aggregation**: Group by multiple fields with SQL aggregations (SUM, AVG, COUNT)
-   **Multiple Output Formats**: JSON response and CSV download
-   **Memory Efficient**: Uses cursor-based streaming for large datasets
-   **Caching**: Redis-based caching for improved performance
-   **RESTful API**: Clean API endpoints for report generation and management

## Requirements

-   PHP 8.2+
-   Laravel 12+
-   MySQL 8.0+
-   Redis (optional, for caching)
-   Composer

## Installation

### 1. Clone the Repository

```bash
git clone git@github.com:awaisharal/laravel-apis-assessment.git
```

### 2. Install Dependencies

```bash
composer install
```

### 3. Environment Setup

Copy the environment file and configure your settings:

```bash
cp .env.example .env
```

### 4. Generate Application Key

```bash
php artisan key:generate
```

### 5. Database Configuration

Edit your `.env` file with your database credentials:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=your_database_name
DB_USERNAME=your_database_username
DB_PASSWORD=your_database_password
```

```env
DB_DATABASE_TESTING=your_test_database_name
DB_USERNAME_TESTING=your_test_database_username
DB_PASSWORD_TESTING=your_test_database_password
```

**Important**: Replace `your_database_name`, `your_database_username`, and `your_database_password` with your actual database credentials.

### 6. Create Database

Create the database in MySQL:

```bash
mysql -u your_username -p -e "CREATE DATABASE your_database_name;"
```

### 7. Run Migrations

```bash
php artisan migrate
```

### 8. Seed Database

The application includes sample sales data for testing. Run the seeder:

```bash
php artisan db:seed
```

This will create **5,000 sample sales records** with realistic data including:

-   Different regions (North, South, East, West)
-   Various payment statuses (pending, completed, failed)
-   Random amounts and quantities
-   Date ranges from the past year

### 9. Optional: Redis Setup (for caching)

If you want to use Redis for caching, install and configure Redis, then update your `.env`:

```env
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

### 10. Start Development Server

```bash
php artisan serve
```

The application will be available at `http://localhost:8000`

## API Endpoints

Refer to `/docs` for API documentation

### Generate Report

**POST** `/api/reports/generate`

Generate a new report with custom parameters.

**Request Body:**

```json
{
    "columns": [
        "region",
        "payment_status",
        {
            "name": "total_sales",
            "expression": "SUM(total_amount)"
        },
        {
            "name": "avg_quantity",
            "expression": "AVG(quantity)"
        }
    ],
    "filters": [
        {
            "field": "sale_date",
            "operator": ">=",
            "value": "2025-01-01"
        },
        {
            "field": "region",
            "operator": "in",
            "value": ["North", "South"]
        }
    ],
    "group_by": ["region", "payment_status"],
    "sort": [
        {
            "field": "total_sales",
            "direction": "desc"
        }
    ],
    "format": "json"
}
```

**Response:**

```json
{
    "report_id": "abc123-def456-ghi789",
    "data": [
        {
            "region": "North",
            "payment_status": "completed",
            "total_sales": "50000.00",
            "avg_quantity": "3.5"
        }
    ],
    "summary": {
        "total_records": 150
    }
}
```

### Get Report Details

**GET** `/api/reports/{id}`

Retrieve details of a specific report.

### Download Report

**GET** `/api/reports/{id}/download`

Download a report in CSV or JSON format.

### Get Available Columns

**GET** `/api/reports/columns`

Get a list of available columns for report generation.

**Response:**

```json
{
    "columns": [
        {
            "name": "region",
            "label": "Region"
        },
        {
            "name": "payment_status",
            "label": "Payment Status"
        },
        {
            "name": "total_amount",
            "label": "Total Amount"
        }
    ]
}
```

## Testing

### Setup Testing Environment

1. **Create test database:**

```bash
mysql -u your_username -p -e "CREATE DATABASE assessment_testing;"
```

2. **Run migrations for testing:**

```bash
php artisan migrate --database=testing
```

3. **Seed test database:**

```bash
php artisan db:seed --database=testing
```

### Test Coverage

The test suite includes:

-   **73 tests** with **4,240 assertions**
-   **Feature tests**: API endpoint testing
-   **Unit tests**: Service layer testing
-   **Performance tests**: Memory and execution time validation
-   **Edge case tests**: Error scenarios and boundary conditions

## Database Schema

### Sales Table

```sql
- id (bigint, primary key)
- product_id (bigint)
- customer_id (bigint)
- quantity (int)
- unit_price (decimal 10,2)
- total_amount (decimal 12,2)
- region (varchar)
- sale_date (date)
- payment_status (enum: pending, completed, failed)
- created_at (timestamp)
- updated_at (timestamp)
```

### Reports Table

```sql
- id (uuid, primary key)
- request_payload (json)
- result_summary (json)
- status (varchar)
- output_path (varchar)
- created_at (timestamp)
- updated_at (timestamp)
```

## Performance Considerations

### Indexing

The sales table includes strategic indexes for optimal query performance:

-   `sale_date` index
-   `region` index
-   `payment_status` index
-   Composite indexes for common filter combinations

### Memory Management

-   Uses Laravel's `cursor()` method for memory-efficient data streaming
-   Implements chunked processing for large datasets
-   Redis caching for frequently accessed reports

### Query Optimization

-   Proper SQL query building with prepared statements
-   Efficient aggregation queries
-   Optimized filtering and sorting

## Configuration

### Cache Configuration

```env
CACHE_STORE=redis  # or 'array' for development
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

### Database Configuration

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=your_database_name
DB_USERNAME=your_username
DB_PASSWORD=your_password
```

### Debug Commands

```bash
# Check database connection
php artisan tinker
>>> DB::connection()->getPdo();

# Check environment configuration
php artisan env

# Clear application cache
php artisan cache:clear
php artisan config:clear

# Check migration status
php artisan migrate:status
```

## Security

-   Database credentials are stored in `.env` file (not committed to version control)
-   Test credentials use separate environment variables
-   Proper input validation on all API endpoints
-   SQL injection protection through Laravel's query builder

## Merge requests

Before raising a merge request, run the following tests on your branch and make sure they pass:

1. Run all the unit tests: php artisan test
2. Run code sniffer to check your code meets certain coding standards

```bash
./vendor/bin/phpcs -sp --standard=phpcs.xml
```

If you get any failures, run PHP Beautifer & Fixer which should fix them:

```bash
./vendor/bin/phpcbf
```

3. Run the mess detector:

```bash
./vendor/bin/phpmd app/Http/Controllers,app/Models,tests text phpmd.xml
```

4. Run the security check to ensure that all packages are up-to-date: `composer audit` If this fails, update the packages using `composer update`
