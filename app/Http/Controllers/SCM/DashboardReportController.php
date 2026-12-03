<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardReportController extends Controller
{
    /**
     * Monthly forecast chart data for the SCM dashboard.
     *
     * Returns one row per month for the requested year. Past sales are read
     * from sales orders, and the forecast is derived from the same month of
     * the previous year (falling back to the current value / average).
     */
    public function getMonthlyForecasts(Request $request)
    {
        try {
            $year = (int) ($request->input('forecastYear') ?: now()->year);
            $search = strtolower(trim((string) $request->input('search', '')));

            $current = $this->monthlySalesTotals($year);
            $previous = $this->monthlySalesTotals($year - 1);

            $average = $current->filter(fn ($value) => (float) $value > 0)->avg();

            $rows = [];
            for ($month = 1; $month <= 12; $month++) {
                $monthName = Carbon::create($year, $month, 1)->format('M');

                if ($search !== '' && !str_contains(strtolower($monthName), $search)) {
                    continue;
                }

                $pastSalesData = (float) ($current[$month] ?? 0);

                $forecastedDemand = (float) ($previous[$month] ?? 0);
                if ($forecastedDemand <= 0) {
                    $forecastedDemand = $pastSalesData > 0
                        ? $pastSalesData
                        : (float) ($average ?? 0);
                }

                $rows[] = [
                    'id' => $month,
                    'sl' => count($rows) + 1,
                    'month' => $monthName,
                    'forecastedDemand' => round($forecastedDemand, 2),
                    'pastSalesData' => round($pastSalesData, 2),
                ];
            }

            return response()->json($rows);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Top suppliers by total payment value.
     */
    public function getTopSuppliers(Request $request)
    {
        try {
            $limit = (int) ($request->input('pageSize', 10) ?: 10);
            $search = trim((string) $request->input('search', ''));

            $query = DB::table('fm_payments')
                ->where('party_type', 'Supplier')
                ->select(
                    'party_name',
                    DB::raw('COUNT(*) as totalOrders'),
                    DB::raw('SUM(payment_amount) as totalValue'),
                    DB::raw('MIN(id) as minId'),
                    DB::raw('MAX(party_id) as partyId')
                )
                ->groupBy('party_name')
                ->orderByDesc('totalValue');

            if ($search !== '') {
                $query->where('party_name', 'like', "%{$search}%");
            }

            $rows = $query->limit($limit)->get()->map(function ($row, $index) {
                return [
                    'id' => $row->minId,
                    'sl' => $index + 1,
                    'supplierId' => is_numeric($row->partyId) ? (int) $row->partyId : (int) $row->minId,
                    'supplier_name' => $row->party_name ?? 'N/A',
                    'avatar' => null,
                    'totalOrders' => (int) $row->totalOrders,
                    'totalValue' => round((float) $row->totalValue, 2),
                ];
            })->values();

            return response()->json($rows);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Invoice amount and material cost comparison cards.
     */
    public function getInvoiceMaterialCosts(Request $request)
    {
        try {
            [$start, $end, $previousStart, $previousEnd] = $this->referencePeriod();
            $monthLabel = $start->format('M Y');

            $hasInvoices = DB::table('invoices')->exists();

            if ($hasInvoices) {
                $invoiceCurrent = (float) DB::table('invoices')
                    ->whereBetween('created_at', [$start, $end])
                    ->sum('total_amount');
                $invoicePrevious = (float) DB::table('invoices')
                    ->whereBetween('created_at', [$previousStart, $previousEnd])
                    ->sum('total_amount');

                $materialCurrent = $this->invoiceMaterialCost($start, $end);
                $materialPrevious = $this->invoiceMaterialCost($previousStart, $previousEnd);
            } else {
                $invoiceCurrent = (float) DB::table('sales_orders')
                    ->whereBetween('posting_date', [$start, $end])
                    ->sum('total');
                $invoicePrevious = (float) DB::table('sales_orders')
                    ->whereBetween('posting_date', [$previousStart, $previousEnd])
                    ->sum('total');

                $materialCurrent = $this->salesOrderMaterialCost($start, $end);
                $materialPrevious = $this->salesOrderMaterialCost($previousStart, $previousEnd);
            }

            [$invoiceIncreased, $invoicePercentage] = $this->percentageChange($invoiceCurrent, $invoicePrevious);
            [$materialIncreased, $materialPercentage] = $this->percentageChange($materialCurrent, $materialPrevious);

            return response()->json([
                [
                    'id' => 1,
                    'sl' => 1,
                    'title' => 'Invoice Amount',
                    'month' => $monthLabel,
                    'total_amount' => round($invoiceCurrent, 2),
                    'increased' => $invoiceIncreased,
                    'percentage' => $invoicePercentage,
                ],
                [
                    'id' => 2,
                    'sl' => 2,
                    'title' => 'Material Cost',
                    'month' => $monthLabel,
                    'total_amount' => round($materialCurrent, 2),
                    'increased' => $materialIncreased,
                    'percentage' => $materialPercentage,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Most produced / sold products by total quantity.
     */
    public function getMostProducedProducts(Request $request)
    {
        try {
            $limit = (int) ($request->input('pageSize', 10) ?: 10);

            $hasInvoices = DB::table('invoice_details')->exists();

            $query = $hasInvoices
                ? DB::table('invoice_details')
                    ->join('products', 'products.id', '=', 'invoice_details.productId')
                    ->select(
                        'products.id as productId',
                        'products.name as productName',
                        'products.thumbnail as productImage',
                        DB::raw('SUM(invoice_details.quantity) as totalQuantity')
                    )
                : DB::table('sales_order_details')
                    ->join('products', 'products.id', '=', 'sales_order_details.productId')
                    ->select(
                        'products.id as productId',
                        'products.name as productName',
                        'products.thumbnail as productImage',
                        DB::raw('SUM(sales_order_details.quantity) as totalQuantity')
                    );

            $rows = $query
                ->groupBy('products.id', 'products.name', 'products.thumbnail')
                ->orderByDesc('totalQuantity')
                ->limit($limit)
                ->get()
                ->map(function ($row, $index) {
                    return [
                        'id' => $row->productId,
                        'sl' => $index + 1,
                        'productId' => (int) $row->productId,
                        'productName' => $row->productName ?? 'N/A',
                        'productImage' => $row->productImage ?: null,
                        'totalQuantity' => round((float) $row->totalQuantity, 2),
                    ];
                })->values();

            return response()->json($rows);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Primary KPI cards for the dashboard.
     */
    public function getMainStaticCard(Request $request)
    {
        try {
            [$start, $end, $previousStart, $previousEnd] = $this->referencePeriod();
            $monthLabel = $start->format('M Y');

            $salesCurrent = (float) DB::table('sales_orders')
                ->whereBetween('posting_date', [$start, $end])->sum('total');
            $salesPrevious = (float) DB::table('sales_orders')
                ->whereBetween('posting_date', [$previousStart, $previousEnd])->sum('total');

            $ordersCurrent = (int) DB::table('sales_orders')
                ->whereBetween('posting_date', [$start, $end])->count();
            $ordersPrevious = (int) DB::table('sales_orders')
                ->whereBetween('posting_date', [$previousStart, $previousEnd])->count();

            $customersCurrent = (int) DB::table('sales_orders')
                ->whereBetween('posting_date', [$start, $end])
                ->distinct()->count('customerId');
            $customersPrevious = (int) DB::table('sales_orders')
                ->whereBetween('posting_date', [$previousStart, $previousEnd])
                ->distinct()->count('customerId');

            $stockQuantity = (float) DB::table('stocks')->sum('stockQuantity');

            $cards = [
                ['title' => 'Total Sales', 'metric' => round($salesCurrent, 2), 'percentage' => $this->percentageChange($salesCurrent, $salesPrevious)],
                ['title' => 'Total Orders', 'metric' => $ordersCurrent, 'percentage' => $this->percentageChange($ordersCurrent, $ordersPrevious)],
                ['title' => 'Active Customers', 'metric' => $customersCurrent, 'percentage' => $this->percentageChange($customersCurrent, $customersPrevious)],
                ['title' => 'Stock Quantity', 'metric' => round($stockQuantity, 2), 'percentage' => [true, 0]],
            ];

            $rows = collect($cards)->map(function ($card, $index) use ($monthLabel) {
                [$increased, $percentage] = $card['percentage'];

                return [
                    'id' => $index + 1,
                    'sl' => $index + 1,
                    'title' => $card['title'],
                    'month' => $monthLabel,
                    'metric' => $card['metric'],
                    'increased' => $increased,
                    'percentage' => $percentage,
                ];
            })->values();

            return response()->json($rows);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Secondary statistic cards for the dashboard.
     */
    public function getOtherStaticCard(Request $request)
    {
        try {
            [$start, $end, $previousStart, $previousEnd] = $this->referencePeriod();
            $monthLabel = $start->format('M Y');

            $metrics = [
                [
                    'title' => 'Products',
                    'table' => 'products',
                ],
                [
                    'title' => 'Requisitions',
                    'table' => 'quotations',
                ],
                [
                    'title' => 'Return Orders',
                    'table' => 'invoices',
                    'extra' => fn ($query) => $query->where('isReturn', 1),
                ],
            ];

            $rows = collect($metrics)->map(function ($metric, $index) use ($start, $end, $previousStart, $previousEnd, $monthLabel) {
                $currentQuery = DB::table($metric['table']);
                $previousQuery = DB::table($metric['table']);

                if (isset($metric['extra'])) {
                    $currentQuery = ($metric['extra'])($currentQuery);
                    $previousQuery = ($metric['extra'])($previousQuery);
                }

                $current = (int) $currentQuery
                    ->whereBetween('created_at', [$start, $end])->count();
                $previous = (int) $previousQuery
                    ->whereBetween('created_at', [$previousStart, $previousEnd])->count();

                [$increased, $percentage] = $this->percentageChange($current, $previous);

                return [
                    'id' => $index + 1,
                    'sl' => $index + 1,
                    'title' => $metric['title'],
                    'month' => $monthLabel,
                    'quantity' => $current,
                    'increased' => $increased,
                    'percentage' => $percentage,
                ];
            })->values();

            return response()->json($rows);
        } catch (\Exception $e) {
            return response()->json([], 500);
        }
    }

    /**
     * Sum of sales order totals per calendar month for a given year.
     */
    private function monthlySalesTotals(int $year)
    {
        return DB::table('sales_orders')
            ->selectRaw('MONTH(posting_date) as month, SUM(total) as total')
            ->whereYear('posting_date', $year)
            ->groupByRaw('MONTH(posting_date)')
            ->pluck('total', 'month');
    }

    /**
     * Determine the reporting period. Uses the latest posting month that has
     * sales data, falling back to the current month when there is none.
     *
     * @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon}
     */
    private function referencePeriod(): array
    {
        $latest = DB::table('sales_orders')->max('posting_date');

        $reference = $latest ? Carbon::parse($latest) : now();

        $start = $reference->copy()->startOfMonth();
        $end = $reference->copy()->endOfMonth();

        $previousStart = $start->copy()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();

        return [$start, $end, $previousStart, $previousEnd];
    }

    /**
     * Material cost based on invoice lines and product unit cost.
     */
    private function invoiceMaterialCost(Carbon $start, Carbon $end): float
    {
        return (float) DB::table('invoice_details')
            ->join('invoices', 'invoices.id', '=', 'invoice_details.invoiceId')
            ->join('products', 'products.id', '=', 'invoice_details.productId')
            ->whereBetween('invoices.created_at', [$start, $end])
            ->selectRaw('SUM(invoice_details.quantity * COALESCE(NULLIF(products.unitCost, ""), products.actualPrice, 0)) as cost')
            ->value('cost');
    }

    /**
     * Material cost based on sales order lines and product unit cost.
     */
    private function salesOrderMaterialCost(Carbon $start, Carbon $end): float
    {
        return (float) DB::table('sales_order_details')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_details.salesOrderId')
            ->join('products', 'products.id', '=', 'sales_order_details.productId')
            ->whereBetween('sales_orders.posting_date', [$start, $end])
            ->selectRaw('SUM(sales_order_details.quantity * COALESCE(NULLIF(products.unitCost, ""), products.actualPrice, 0)) as cost')
            ->value('cost');
    }

    /**
     * Compute whether a metric increased and its absolute percentage change.
     *
     * @return array{0: bool, 1: float}
     */
    private function percentageChange($current, $previous): array
    {
        $current = (float) $current;
        $previous = (float) $previous;

        if ($previous == 0.0) {
            return [$current >= 0, $current > 0 ? 100.0 : 0.0];
        }

        $change = (($current - $previous) / abs($previous)) * 100;

        return [$change >= 0, round(abs($change), 2)];
    }
}
