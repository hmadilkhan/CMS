<?php

/**
 * Finance option milestones - the payments a finance option raises as a
 * project moves along. The rows themselves are data (Operations -> Finance
 * Options); this file only lists what a row may point at.
 *
 * Zone triggers are NOT listed here: every zone with `has_approval_date` offers
 * "<Zone> Approval Date", and every zone but the archive offers "Moved into
 * <Zone>", straight from the `zones` table. Adding a zone adds its triggers.
 */
return [
    /*
     * The `projects` date columns a milestone may fire on, with the label the
     * trigger dropdown shows. A column is only ever read here, never written,
     * so adding one is safe - but it must be a real date column that some form
     * saves, or the milestone can never fire.
     */
    'project_dates' => [
        'ntp_approval_date' => 'NTP Approval Date',
        'permitting_approval_date' => 'Permitting Approval Date',
        'solar_install_date' => 'Solar Install Date',
        'inspection_approval_date' => 'Inspection Approval Date',
        'pto_approval_date' => 'PTO Approval Date',
    ],

    /*
     * The `projects` date columns a milestone's EMAIL may wait for (the
     * "Email Trigger" column): every date the project's department fields
     * collect. The transaction is raised by the row's own trigger; its
     * accounting email goes once the chosen date is entered. Read only, like
     * project_dates - a column here must be one a project form saves.
     */
    'email_project_dates' => [
        'ntp_approval_date' => 'NTP Approval Date',
        'meter_spot_request_date' => 'Meter Spot Request Date',
        'permitting_submittion_date' => 'Permit Submission Date',
        'permitting_approval_date' => 'Permit Approval Date',
        'hoa_approval_request_date' => 'HOA Approval Request Date',
        'hoa_approval_date' => 'HOA Approval Date',
        'solar_install_date' => 'Solar Install Date',
        'battery_install_date' => 'Battery Install Date',
        'mpu_install_date' => 'MPU Install Date',
        'rough_inspection_date' => 'Rough Inspection Date',
        'final_inspection_date' => 'Final Inspection Date',
        'fire_inspection_date' => 'Fire Inspection Date',
        'inspection_approval_date' => 'Inspection Approval Date',
        'pto_submission_date' => 'PTO Submission Date',
        'pto_approval_date' => 'PTO Approval Date',
        'coc_packet_mailed_out_date' => 'COC Packet Mailed Out Date',
        'system_activation_date' => 'System Activation Date',
    ],

    /*
     * The `customer_finances` figures a percent / remaining milestone is a share
     * of. "Remaining" is the base minus what earlier milestones on the SAME base
     * already raised, so a TPO credit payment never eats into the customer's.
     *
     * The TPO bases never overlap (FinanceMilestoneService::baseAmount): the
     * Solar / Battery credits count only on a customer saved with the split,
     * and the single Third Party Credit only on one saved before it. A finance
     * option can carry rows on all three; each project raises only its own.
     *
     * Commission is the sales partner's commission entered on the customer
     * (customer_finances.commission) - usually paid from "When milestones
     * close" rows, e.g. once the TPO credit milestones are in.
     */
    'amount_bases' => [
        'contract_amount' => 'Contract Amount',
        'customer_portion' => 'Customer Portion',
        'solar_tpo_credit' => 'Solar TPO Credit',
        'battery_tpo_credit' => 'Battery TPO Credit',
        'single_third_party_credit' => 'Third Party Credit (pre-split customers)',
        'commission' => 'Commission',
    ],
];
