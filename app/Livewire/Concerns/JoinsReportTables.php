<?php

namespace App\Livewire\Concerns;

/**
 * The report query starts from customers and joins in whatever the selected
 * fields and filters need. Both report screens build that query, so the joins
 * live here once - they were two copies of the same code, with the same two
 * bugs:
 *
 *  - a table was joined once per reason to join it. 'departments.' also matches
 *    the tail of 'sub_departments.', so a report with a project field and a
 *    department (or sub-department) field joined projects two or three times
 *    and MySQL refused the whole query: "Not unique table/alias: 'projects'".
 *  - every one of these tables soft-deletes, and nothing filtered deleted rows,
 *    so a customer whose finance row had been replaced was reported twice, once
 *    with the old figures. The condition belongs in the ON clause rather than a
 *    WHERE: a customer whose only project is deleted keeps their row with empty
 *    project columns instead of dropping out of the report.
 */
trait JoinsReportTables
{
    /**
     * @param  array<int, string>  $fields  qualified "table.column" names
     * @param  array<int, string>  $extraTables  tables to join regardless
     */
    protected function applyReportJoins($query, array $fields, array $extraTables = []): void
    {
        $tables = $extraTables;

        foreach ($fields as $field) {
            if (is_string($field) && str_contains($field, '.')) {
                $tables[] = substr($field, 0, strpos($field, '.'));
            }
        }

        $needs = fn (string $table) => in_array($table, $tables, true);

        $joined = [];
        $join = function (string $table, string $first, string $second) use ($query, &$joined) {
            if (isset($joined[$table])) {
                return;
            }

            $joined[$table] = true;

            // A deleted finance option (and its terms / APRs) is retired, not
            // gone: the customers who carry it keep it, so its name still shows.
            $retired = in_array($table, ['finance_options', 'loan_terms', 'loan_aprs'], true);

            $query->leftJoin($table, function ($join) use ($table, $first, $second, $retired) {
                $join->on($first, '=', $second);

                if (! $retired) {
                    $join->whereNull($table.'.deleted_at');
                }
            });
        };

        // Departments and sub-departments hang off the project, so the project
        // join comes first and is shared with them.
        if ($needs('projects') || $needs('departments') || $needs('sub_departments')
            || $needs('sales_partner_users') || $needs('sub_contractor_users') || $needs('zones')) {
            $join('projects', 'customers.id', 'projects.customer_id');
        }

        // zones has no soft delete, so it cannot go through $join().
        if ($needs('zones') && ! isset($joined['zones'])) {
            $joined['zones'] = true;
            $query->leftJoin('zones', 'projects.zone_id', '=', 'zones.id');
        }

        // The project's sales partner / sub contractor USER (projects.*_user_id)
        // is a login, not the sales_partners / sub_contractors company the
        // customer belongs to, so it is the users table under its own alias. A
        // deleted user is still named, as everywhere else in the CRM
        // (Project::salesPartnerUser / subContractorUser are withTrashed).
        foreach (['sales_partner_users' => 'sales_partner_user_id', 'sub_contractor_users' => 'sub_contractor_user_id'] as $alias => $column) {
            if ($needs($alias) && ! isset($joined[$alias])) {
                $joined[$alias] = true;
                $query->leftJoin('users as '.$alias, 'projects.'.$column, '=', $alias.'.id');
            }
        }

        if ($needs('departments')) {
            $join('departments', 'projects.department_id', 'departments.id');
        }

        if ($needs('sub_departments')) {
            $join('sub_departments', 'projects.sub_department_id', 'sub_departments.id');
        }

        if ($needs('sales_partners')) {
            $join('sales_partners', 'customers.sales_partner_id', 'sales_partners.id');
        }

        // Like Customer::subcontractor(), a deleted sub contractor is still named.
        if ($needs('sub_contractors') && ! isset($joined['sub_contractors'])) {
            $joined['sub_contractors'] = true;
            $query->leftJoin('sub_contractors', 'customers.sub_contractor_id', '=', 'sub_contractors.id');
        }

        if ($needs('module_types')) {
            $join('module_types', 'customers.module_type_id', 'module_types.id');
        }

        if ($needs('inverter_types')) {
            $join('inverter_types', 'customers.inverter_type_id', 'inverter_types.id');
        }

        // The finance plan, term and APR are names hanging off the customer's
        // finance row, so that row is joined for them too.
        if ($needs('customer_finances') || $needs('finance_options') || $needs('loan_terms') || $needs('loan_aprs')) {
            $join('customer_finances', 'customers.id', 'customer_finances.customer_id');
        }

        if ($needs('finance_options')) {
            $join('finance_options', 'customer_finances.finance_option_id', 'finance_options.id');
        }

        if ($needs('loan_terms')) {
            $join('loan_terms', 'customer_finances.loan_term_id', 'loan_terms.id');
        }

        if ($needs('loan_aprs')) {
            $join('loan_aprs', 'customer_finances.loan_apr_id', 'loan_aprs.id');
        }
    }

    /** The tables a report touches: its columns plus the ones it filters on. */
    protected function reportJoinFields(array $fields, array $filters): array
    {
        foreach ($filters as $filter) {
            if (is_array($filter) && ! empty($filter['field'])) {
                $fields[] = $filter['field'];
            }
        }

        return $fields;
    }
}
