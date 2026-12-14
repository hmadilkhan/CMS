<?php

namespace App\Livewire;

use App\Exports\DynamicReportExport;
use App\Livewire\Concerns\DescribesReportFields;
use App\Livewire\Concerns\GroupsReportRows;
use App\Livewire\Concerns\JoinsReportTables;
use App\Models\Customer;
use App\Models\SavedReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class ReportRunner extends Component
{
    use DescribesReportFields;
    use GroupsReportRows;
    use JoinsReportTables;

    #[Title('Run Saved Reports')]
    public $selectedReportId = '';

    public $selectedReport = null;

    public $filterValues = [];

    public $filterStartDate = [];

    public $filterEndDate = [];

    public $reportData = [];

    public $reportColumns = [];

    public $showResults = false;

    /** How many records the report matched, whatever is on this page. */
    public $rowCount = 0;

    #[Locked]
    public $page = 1;

    #[Locked]
    public $perPage = 50;

    /** @var array<int, array> the group tree behind the results */
    public $groups = [];

    /** @var array{count: int, aggregates: array} */
    public $totals = ['count' => 0, 'aggregates' => []];

    /** Bars for the summary chart: label, value and width, biggest first. */
    public $chart = [];

    // Available operators (same as DynamicReportBuilder)
    #[Locked]
    public $operators = [
        '=' => 'Equals',
        '!=' => 'Not Equals',
        '>' => 'Greater Than',
        '>=' => 'Greater Than or Equal',
        '<' => 'Less Than',
        '<=' => 'Less Than or Equal',
        'LIKE' => 'Contains',
        'NOT LIKE' => 'Does Not Contain',
        'IN' => 'In List',
        'NOT IN' => 'Not In List',
        'BETWEEN' => 'Between',
        'IS NULL' => 'Is Empty',
        'IS NOT NULL' => 'Is Not Empty',
    ];

    public function getUserReportsProperty()
    {
        return SavedReport::where('user_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function updatedSelectedReportId()
    {
        if ($this->selectedReportId) {
            // The dropdown only lists this user's own reports, and the id comes
            // back from the browser, so the lookup asks for the owner too.
            $this->selectedReport = SavedReport::where('id', $this->selectedReportId)
                ->where('user_id', auth()->id())
                ->first();
            $this->filterValues = [];
            $this->reportData = [];
            $this->showResults = false;
            $this->page = 1;
            $this->groups = [];
            $this->chart = [];

            // Initialize filter values for each filter in the saved report
            if ($this->selectedReport && ! empty($this->selectedReport->filters)) {
                foreach ($this->selectedReport->filters as $index => $filter) {
                    if (! in_array($filter['operator'], ['IS NULL', 'IS NOT NULL'])) {
                        $this->filterValues[$index] = $this->filterUsesPicker($filter) ? [] : '';
                        $this->filterStartDate[$index] = '';
                        $this->filterEndDate[$index] = '';
                    }
                }
            }
        }
    }

    public function runReport()
    {
        if (! $this->selectedReport) {
            session()->flash('error', 'Please select a report first.');

            return;
        }

        try {
            $this->page = 1;
            $this->getReportData();
            $this->showResults = true;
            session()->flash('success', 'Report executed successfully!');
        } catch (\Exception $e) {
            Log::error('Report execution failed', [
                'report_id' => $this->selectedReport->id,
                'error' => $e->getMessage(),
            ]);
            session()->flash('error', 'Failed to execute report. Please try again.');
        }
    }

    /**
     * Run the report for the screen: this page of rows, the true record count,
     * and - when the report is grouped - the groups, their subtotals and the
     * report's total, all measured over every matching record.
     */
    private function getReportData(bool $everyRow = false)
    {
        $query = $this->buildQueryFromSavedReport();
        $this->rowCount = (clone $query)->count();

        if (! $everyRow) {
            $query->limit($this->perPage)->offset(($this->page - 1) * $this->perPage);
        }

        $this->reportData = $query->get();
        $this->reportColumns = $this->buildColumnsFromSavedReport();
        $this->processCalculatedFields();
        $this->buildGroups();
        $this->buildChart();
    }

    /**
     * The fields this report groups by, outermost first - only the ones this
     * user may report on, and never the same field twice.
     *
     * @return array<int, string>
     */
    public function groupFields(): array
    {
        $allowed = $this->getAvailableFields();
        $fields = [];

        foreach ([$this->selectedReport->group_by ?? '', $this->selectedReport->group_by_2 ?? ''] as $field) {
            $field = (string) $field;

            if ($field !== '' && array_key_exists($field, $allowed) && ! in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }

        return array_slice($fields, 0, self::MAX_GROUP_LEVELS);
    }

    private function buildGroups(): void
    {
        $groupFields = $this->groupFields();

        if ($groupFields === []) {
            $this->groups = [];
            $this->totals = ['count' => 0, 'aggregates' => []];

            return;
        }

        $aggregates = $this->aggregatedColumns(
            $this->permittedFields(),
            (array) ($this->selectedReport->summaries ?? [])
        );
        $base = fn () => $this->baseQueryFromSavedReport();

        $this->groups = $this->attachRows(
            $this->groupTree($base, $groupFields, $aggregates),
            $this->reportData,
            count($groupFields)
        );
        $this->totals = $this->reportTotals($base, $aggregates);
    }

    /**
     * The chart above a grouped report: one bar per group, measuring its first
     * numeric column. Without a grouping or a number to measure there is
     * nothing honest to draw, so nothing is drawn.
     */
    private function buildChart(): void
    {
        $this->chart = [];

        if ($this->groups === []) {
            return;
        }

        $aggregates = $this->aggregatedColumns(
            $this->permittedFields(),
            (array) ($this->selectedReport->summaries ?? [])
        );

        if ($aggregates === []) {
            return;
        }

        $alias = array_key_first($aggregates);
        $field = $aggregates[$alias]['field'];
        $largest = max(array_map(fn ($group) => abs($group['aggregates'][$alias] ?? 0), $this->groups));

        if ($largest <= 0) {
            return;
        }

        $bars = [];

        foreach ($this->groups as $group) {
            $value = $group['aggregates'][$alias] ?? 0;
            $bars[] = [
                'label' => $this->groupLabel($group['value']),
                'value' => $value,
                'width' => round(abs($value) / $largest * 100, 2),
            ];
        }

        usort($bars, fn ($a, $b) => $b['value'] <=> $a['value']);

        $this->chart = [
            'measure' => ($this->getAvailableFields()[$field] ?? $field)
                .' ('.strtolower(static::summaryFunctions()[$aggregates[$alias]['function']]).')',
            'bars' => $bars,
        ];
    }

    public function gotoPage(int $page): void
    {
        $this->page = max(1, min($page, $this->lastPage()));
        $this->getReportData();
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->rowCount / max(1, $this->perPage)));
    }

    /** How a group is headed: the field of its level, then its value. */
    public function groupHeading($value, int $depth = 0): string
    {
        $field = $this->groupFields()[$depth] ?? '';
        $label = $this->getAvailableFields()[$field] ?? $field;

        return $label.': '.$this->groupLabel($value);
    }

    /** A summary figure as it is shown: two decimals, or a dash for nothing. */
    public function formatSummary($value): string
    {
        return $value === null ? '—' : number_format((float) $value, 2);
    }

    /**
     * A subtotal or total line as cells aligned with the report's columns, so
     * a summarised first column keeps its figure instead of losing it to the
     * label.
     *
     * @return array<int, string>
     */
    public function summaryCells(array $aggregates, string $label): array
    {
        return $this->summaryRowCells($this->reportColumns, $aggregates, $label);
    }

    /** A group's value as it is shown, for the subtotal line. */
    public function groupLabelFor($value): string
    {
        return $this->groupLabel($value);
    }

    /**
     * A saved report's fields are spliced into the query as raw SQL, and the
     * holdback column is only in the field list for users allowed to see it.
     * So the saved list is matched against what this user may report on -
     * anything else is dropped rather than queried.
     */
    private function permittedFields(): array
    {
        $allowed = array_keys($this->getAvailableFields());

        return array_values(array_filter(
            (array) ($this->selectedReport->selected_fields ?? []),
            fn ($field) => is_string($field) && in_array($field, $allowed, true)
        ));
    }

    private function permittedFilters(): array
    {
        $allowed = array_keys($this->getAvailableFields() + $this->filterOnlyFields());

        // Filters keep their saved position: the runner's inputs are indexed by
        // it, so a dropped filter must not renumber the ones after it.
        return array_filter(
            (array) ($this->selectedReport->filters ?? []),
            fn ($filter) => is_array($filter)
                && in_array($filter['field'] ?? null, $allowed, true)
                && is_string($filter['operator'] ?? null)
                && $this->operatorAllowedForField($filter['field'], $filter['operator'], $this->operators)
        );
    }

    /** Joins and filters, with nothing selected yet - the report's population. */
    private function baseQueryFromSavedReport()
    {
        $query = Customer::query();

        // Add joins based on selected fields
        $this->addJoins($query);

        // Apply user-provided filter values to the saved filters (only if value is provided)
        if (! empty($this->selectedReport->filters)) {
            foreach ($this->permittedFilters() as $index => $filter) {
                // Skip filters that don't have values (except IS NULL/IS NOT NULL)
                if (in_array($filter['operator'], ['IS NULL', 'IS NOT NULL']) ||
                    ! empty($this->filterValues[$index]) ||
                    (! empty($this->filterStartDate[$index]) && ! empty($this->filterEndDate[$index]))) {

                    // For BETWEEN operator with date fields, combine start and end dates
                    if (in_array($filter['operator'], ['BETWEEN', 'NOT BETWEEN']) &&
                        ! empty($this->filterStartDate[$index]) && ! empty($this->filterEndDate[$index])) {
                        $filterValue = $this->filterStartDate[$index].','.$this->filterEndDate[$index];
                    } else {
                        $filterValue = $this->filterValues[$index] ?? $filter['value'];
                    }

                    // A picker filter comes back as a list of picks; several of
                    // them mean IN (or NOT IN), since "= 3,7" matches nothing.
                    if (is_array($filterValue)) {
                        $filterValue = array_values(array_filter(
                            $filterValue,
                            fn ($value) => $value !== '' && $value !== null
                        ));

                        if (count($filterValue) > 1) {
                            $filter['operator'] = match ($filter['operator']) {
                                '=' => 'IN',
                                '!=' => 'NOT IN',
                                default => $filter['operator'],
                            };
                        }

                        $filterValue = implode(',', $filterValue);
                    }

                    $this->applyFilter($query, $filter, $filterValue);
                }
            }
        }

        return $query;
    }

    private function buildQueryFromSavedReport()
    {
        $query = $this->baseQueryFromSavedReport();

        // Select fields with proper aliasing
        $selectFields = [];
        foreach ($this->permittedFields() as $field) {
            $selectFields[] = DB::raw("{$field} as {$this->fieldAlias($field)}");
        }

        // Add customer ID for calculated fields processing
        if (! in_array('customers.id', $this->permittedFields(), true)) {
            $selectFields[] = DB::raw('customers.id as id');
        }

        // A grouped report carries each level's value on every row, so the rows
        // can be laid out under their group headers.
        foreach ($this->groupFields() as $depth => $groupField) {
            $selectFields[] = DB::raw($groupField.' as '.self::GROUP_ALIASES[$depth]);
            $query->orderBy(DB::raw($groupField));
        }

        $query->select($selectFields);

        return $query;
    }

    private function addJoins($query)
    {
        $fields = array_merge($this->permittedFields(), $this->groupFields());

        $this->applyReportJoins(
            $query,
            $this->reportJoinFields($fields, $this->permittedFilters())
        );
    }

    private function applyFilter($query, $filter, $value)
    {
        if ($this->applyAdderTypeFilter($query, $filter, $value)) {
            return;
        }

        switch ($filter['operator']) {
            case 'LIKE':
                $query->where($filter['field'], 'LIKE', '%'.$value.'%');
                break;
            case 'NOT LIKE':
                $query->where($filter['field'], 'NOT LIKE', '%'.$value.'%');
                break;
            case 'IN':
                $values = explode(',', $value);
                $query->whereIn($filter['field'], array_map('trim', $values));
                break;
            case 'NOT IN':
                $values = explode(',', $value);
                $query->whereNotIn($filter['field'], array_map('trim', $values));
                break;
            case 'BETWEEN':
                $values = explode(',', $value);
                if (count($values) === 2) {
                    $query->whereBetween($filter['field'], [trim($values[0]), trim($values[1])]);
                }
                break;
            case 'IS NULL':
                $query->whereNull($filter['field']);
                break;
            case 'IS NOT NULL':
                $query->whereNotNull($filter['field']);
                break;
            default:
                $query->where($filter['field'], $filter['operator'], $value);
        }
    }

    private function buildColumnsFromSavedReport()
    {
        $columns = [];

        // Get available fields (same logic as DynamicReportBuilder)
        $availableFields = $this->getAvailableFields();

        foreach ($this->permittedFields() as $field) {
            if ($field !== 'customers.id') {
                $columns[] = [
                    'field' => $this->fieldAlias($field),
                    'name' => $availableFields[$field] ?? $field,
                    'type' => 'data',
                    'numeric' => $this->getFieldType($field) === 'number',
                ];
            }
        }

        // Add calculated field columns
        if (! empty($this->selectedReport->calculated_fields)) {
            foreach ($this->selectedReport->calculated_fields as $calcField) {
                $columns[] = [
                    'field' => 'calc_'.Str::slug($calcField['name'], '_'),
                    'name' => $calcField['name'],
                    'type' => 'calculated',
                ];
            }
        }

        return $columns;
    }

    private function processCalculatedFields()
    {
        if (empty($this->selectedReport->calculated_fields)) {
            return;
        }

        $availableFields = $this->getAvailableFields();

        foreach ($this->reportData as $row) {

            foreach ($this->selectedReport->calculated_fields as $calcField) {

                $fieldKey = 'calc_'.Str::slug($calcField['name'], '_');

                $row->{$fieldKey} = $this->evaluateExpression($calcField['expression'], $row, $availableFields);
            }
        }
    }

    private function evaluateExpression($expression, $row, $availableFields)
    {

        $processedExpression = $expression;

        foreach ($availableFields as $field => $name) {
            $fieldValue = $this->getNestedProperty($row, $field);

            $processedExpression = str_replace(
                '{'.$field.'}',
                is_numeric($fieldValue) ? $fieldValue : 0,
                $processedExpression
            );

        }

        if (preg_match('/^[0-9+\-*\/.() ]+$/', $processedExpression)) {
            try {
                return eval("return $processedExpression;");
            } catch (\Exception $e) {
                return 'Error';
            }
        }

        return 'Invalid Expression';
    }

    private function getNestedProperty($object, $property)
    {
        // Same logic as DynamicReportBuilder
        $alias = $this->fieldAlias($property);
        if ($alias !== $property) {
            if (is_array($object) && isset($object[$alias])) {
                return $this->formatValue($object[$alias]);
            }
            if (is_object($object) && isset($object->{$alias})) {
                return $this->formatValue($object->{$alias});
            }
        }

        if (is_array($object) && isset($object[$property])) {
            return $this->formatValue($object[$property]);
        }
        if (is_object($object) && isset($object->{$property})) {
            return $this->formatValue($object->{$property});
        }

        // Special case for adders fields
        if ($property === 'adders_amount' || $property === 'customer_finances.adders') {
            return $this->formatValue($object->adders_amount ?? null);
        }

        // Try last segment if property contains dot
        if (strpos($property, '.') !== false) {
            $parts = explode('.', $property);
            $last = end($parts);
            if (is_array($object) && isset($object[$last])) {
                return $this->formatValue($object[$last]);
            }
            if (is_object($object) && isset($object->{$last})) {
                return $this->formatValue($object->{$last});
            }
        }

        return null;
    }

    private function formatValue($value)
    {
        if (is_null($value)) {
            return '';
        }

        return (string) $value;
    }

    private function getAvailableFields()
    {
        // Same available fields as DynamicReportBuilder
        $fields = [
            // Customer fields
            'customers.id' => 'Customer ID',
            'customers.first_name' => 'Customer First Name',
            'customers.last_name' => 'Customer Last Name',
            'customers.email' => 'Customer Email',
            'customers.phone' => 'Customer Phone',
            'customers.street' => 'Customer Street',
            'customers.city' => 'Customer City',
            'customers.state' => 'Customer State',
            'customers.zipcode' => 'Customer Zip Code',
            'customers.sold_date' => 'Sold Date',
            'customers.panel_qty' => 'Panel Quantity',
            'customers.inverter_qty' => 'Inverter Quantity',
            'customers.preferred_language' => 'Preferred Language',
            'customers.sold_production_value' => 'Sold Production Value',
            'customers.created_at' => 'Customer Created Date',

            // Project fields
            'projects.id' => 'Project ID',
            'projects.customer_id' => 'Project Customer ID',
            'projects.department_id' => 'Department ID',
            'projects.sub_department_id' => 'Sub Department ID',
            'projects.project_name' => 'Project Name',
            'projects.is_adu' => 'New Construction',
            'projects.start_date' => 'Start Date',
            'projects.end_date' => 'End Date',
            'projects.completion_date' => 'Completion Date',
            'projects.budget' => 'Budget',
            'projects.description' => 'Description',
            'projects.created_at' => 'Project Created Date',
            'projects.updated_at' => 'Project Updated Date',
            'projects.utility_company' => 'Utility Company',
            'projects.ntp_approval_date' => 'NTP Approval Date',
            'projects.site_survey_link' => 'Site Survey Link',
            'projects.hoa' => 'HOA',
            'projects.hoa_phone_number' => 'HOA Phone Number',
            'projects.ahj' => 'AHJ',
            'projects.ahj_website_url' => 'AHJ Website URL',
            'projects.adders_approve_checkbox' => 'Adders Approve Checkbox',
            'projects.mpu_required' => 'MPU Required',
            'projects.meter_spot_request_date' => 'Meter Spot Request Date',
            'projects.meter_spot_request_number' => 'Meter Spot Request Number',
            'projects.meter_spot_result' => 'Meter Spot Result',
            'projects.permitting_submittion_date' => 'Permitting Submission Date',
            'projects.permitting_approval_date' => 'Permitting Approval Date',
            'projects.hoa_approval_request_date' => 'HOA Approval Request Date',
            'projects.hoa_approval_date' => 'HOA Approval Date',
            'projects.solar_install_date' => 'Solar Install Date',
            'projects.battery_install_date' => 'Battery Install Date',
            'projects.mpu_install_date' => 'MPU Install Date',
            'projects.rough_inspection_date' => 'Rough Inspection Date',
            'projects.final_inspection_date' => 'Final Inspection Date',
            'projects.pto_submission_date' => 'PTO Submission Date',
            'projects.pto_approval_date' => 'PTO Approval Date',
            'projects.coc_packet_mailed_out_date' => 'COC Packet Mailed Out Date',
            'projects.system_activation_date' => 'System Activation Date',
            'projects.sales_partner_user_id' => 'Sales Partner User ID',
            'projects.overwrite_base_price' => 'Overwrite Base Price',
            'projects.overwrite_panel_price' => 'Overwrite Panel Price',
            'projects.placards_ordered' => 'Placards Ordered',
            'projects.placards_note' => 'Placards Note',
            'projects.fire_review_required' => 'Fire Review Required',
            'projects.fire_inspection_date' => 'Fire Inspection Date',
            'projects.actual_material_cost' => 'Actual Material Cost',
            'projects.actual_labor_cost' => 'Actual Labor Cost',
            'projects.actual_permit_fee' => 'Actual Permit Fee',
            'projects.office_cost' => 'Office Cost',
            'projects.code' => 'Project Code',
            'projects.inspection_approval_date' => 'Inspection Approval Date',
            'projects.utility_bill_required' => 'Utility Bill Required',
            'projects.monitoring_link' => 'Monitoring Link',
            'projects.production_value_achieved' => 'Production Value Achieved',
            'projects.zone_entered_at' => 'Zone Entered Date',

            // Zone fields (the funding pipeline lane)
            'zones.name' => 'Zone',

            // Sales Partner fields
            'sales_partners.name' => 'Sales Partner Name',
            'sales_partners.email' => 'Sales Partner Email',
            'sales_partners.phone' => 'Sales Partner Phone',
            'sales_partner_users.name' => 'Sales Partner User Name',

            // Sub Contractor fields
            'sub_contractors.name' => 'Sub Contractor Name',
            'sub_contractors.email' => 'Sub Contractor Email',
            'sub_contractors.phone' => 'Sub Contractor Phone',
            'sub_contractor_users.name' => 'Sub Contractor User Name',

            // Department fields
            'departments.name' => 'Department Name',
            'sub_departments.name' => 'Sub Department Name',

            // Module & Inverter Types
            'module_types.name' => 'Module Type',
            'module_types.value' => 'Module Wattage',
            'inverter_types.name' => 'Inverter Type',
            'inverter_types.inverter_efficiency_rating' => 'Inverter Efficiency Rating (%)',

            // CustomerFinance fields
            'customer_finances.id' => 'Customer Finance ID',
            'customer_finances.customer_id' => 'Customer Finance Customer ID',
            'customer_finances.finance_option_id' => 'Finance Option ID',
            'customer_finances.loan_term_id' => 'Loan Term ID',
            'customer_finances.loan_apr_id' => 'Loan APR ID',
            'finance_options.name' => 'Finance Option',
            'loan_terms.year' => 'Loan Term (Years)',
            'loan_aprs.apr' => 'Loan APR (%)',
            'customer_finances.contract_amount' => 'Contract Amount',
            'customer_finances.redline_costs' => 'Redline Costs',
            'customer_finances.adders' => 'Adders',
            'customer_finances.commission' => 'Commission',
            'customer_finances.dealer_fee' => 'Dealer Fee',
            'customer_finances.dealer_fee_amount' => 'Dealer Fee Amount',
            'customer_finances.third_party_credit' => 'Third Party Credit',
            'customer_finances.solar_tpo_credit' => 'Solar TPO Credit',
            'customer_finances.battery_tpo_credit' => 'Battery TPO Credit',
            'customer_finances.customer_portion' => 'Customer Portion',
            'customer_finances.module_type_cost' => 'Module Type Cost',
            'customer_finances.inverter_base_cost' => 'Inverter Base Cost',
            'customer_finances.total_overwrite_base_price' => 'Total Overwrite Base Price',
            'customer_finances.total_overwrite_panel_price' => 'Total Overwrite Panel Price',
            'customer_finances.created_at' => 'Customer Finance Created Date',
            'customer_finances.updated_at' => 'Customer Finance Updated Date',
        ];

        // The holdback amount sits behind its own permission on the project
        // page, so the report follows the same rule instead of publishing it
        // to everyone who can run a report.
        if (auth()->user()?->can('Holdback Amount')) {
            $fields['customer_finances.holdback_amount'] = 'Holdback Amount';
        }

        return $fields;
    }

    /** One cell of an export, formatted as the screen formats it. */
    private function exportCell($row, array $column): string
    {
        $value = $column['type'] === 'calculated'
            ? (is_object($row) ? ($row->{$column['field']} ?? 'N/A') : ($row[$column['field']] ?? 'N/A'))
            : $this->getNestedProperty($row, $column['field']);

        if (is_numeric($value) && ! is_string($value)) {
            $value = number_format($value, (is_float($value + 0) && floor($value + 0) != ($value + 0)) ? 2 : 0);
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            $value = '-';
        }

        return (string) $value;
    }

    /**
     * The whole report for an export - every row, not the page on screen, with
     * the group headings and subtotals it is read with.
     */
    private function exportRows(): array
    {
        $this->getReportData(everyRow: true);

        return $this->exportTable(
            $this->reportColumns,
            $this->reportData,
            $this->groups,
            $this->totals,
            fn ($row, $column) => $this->exportCell($row, $column)
        );
    }

    private function exportFilename(string $extension): string
    {
        return Str::slug($this->selectedReport->name ?? 'Report', '_').'_'.date('Y-m-d_H-i-s').'.'.$extension;
    }

    public function exportExcel()
    {
        if (! $this->selectedReport) {
            session()->flash('error', 'Please select a report first.');

            return;
        }

        return Excel::download(
            new DynamicReportExport($this->exportRows(), $this->reportColumns),
            $this->exportFilename('xlsx')
        );
    }

    public function exportPdf()
    {
        if (! $this->selectedReport) {
            session()->flash('error', 'Please select a report first.');

            return;
        }

        return Excel::download(
            new DynamicReportExport($this->exportRows(), $this->reportColumns),
            $this->exportFilename('pdf'),
            \Maatwebsite\Excel\Excel::DOMPDF
        );
    }

    public function editReport($reportId)
    {
        return redirect()->route('dynamic-report-builder', ['edit' => $reportId]);
    }

    public function deleteReport($reportId)
    {
        $report = SavedReport::where('id', $reportId)
            ->where('user_id', auth()->id())
            ->first();

        if ($report) {
            $report->delete();
            session()->flash('success', 'Report deleted successfully!');

            // Reset if the deleted report was selected
            if ($this->selectedReportId == $reportId) {
                $this->reset(['selectedReportId', 'selectedReport', 'filterValues', 'reportData', 'showResults']);
            }
        }
    }

    public function render()
    {
        return view('livewire.report-runner');
    }
}
