<?php

/**
 * The Zones module. Zones are a second, funding-side pipeline that runs beside
 * the department pipeline without touching it - see docs/zones.md.
 *
 * Only one move happens on its own (the entry below), plus the NTP move a
 * parked NTP Approval chase makes; every other zone change is the Funding
 * Manager's manual decision and is never overridden by a department move.
 */
return [
    /*
     * The one move that pulls a project into the module: Engineering is done,
     * i.e. the project moves from Engineering into Permitting, and it has no
     * zone yet - it enters at Pre NTP. Departments are worked in order, so
     * every project passes this move once on its way forward. A project that
     * comes BACK into Permitting (from Installation) is not "Engineering done"
     * and is left alone.
     *
     * Until 2026-12-03 the entry was Deal Review, and reaching Site Survey
     * promoted Pre NTP -> NTP automatically. Both were dropped at the client's
     * request: the funding board starts once Engineering is complete, and a
     * project reaches NTP through the NTP Approval chase (follow_up_zones) or
     * the Funding Manager's own move.
     */
    'entry' => [
        'from_department_id' => 3,  // Engineering
        'department_id' => 4,       // Permitting
        'zone' => 'pre_ntp',
    ],

    /*
     * A paperwork chase whose document the FUNDING side owns moves the project
     * into that zone when it parks, so the tab that collects the field is the
     * project's own tab and the Funding Manager finds it on the right lane.
     *
     * One-directional: a project the Funding Manager
     * has already pushed further along is left exactly where it is.
     */
    'follow_up_zones' => [
        'ntp_approval' => 'ntp',
    ],

    /*
     * Fields the funding side fills in from a zone's own tab, keyed by zone
     * slug and then by the `projects` column they write. A field listed here
     * belongs to the funding side alone - keep it out of the department field
     * panels, so one owner writes it. The tab only offers them while the
     * project is actually in that zone (ZoneController::fields enforces it).
     */
    'zone_fields' => [
        // In the M1 tab since 2026-12-04 (was NTP): the client files a zone's
        // approval in the zone that comes after it, once the approval is in.
        'm1' => [
            'ntp_approval_date' => [
                'label' => 'NTP Approval Date',
                'type' => 'date',
            ],
        ],
    ],

    /*
     * Which tab collects a zone's approval date (project_zone_dates), when it is
     * not the zone's own tab. Keyed by the slug whose date it is, valued by the
     * slug of the tab that collects it. The date still belongs to its own zone,
     * so the finance milestones on "M1 Approval Date" fire exactly as before -
     * only where it is typed changes. Since 2026-12-04 M1's date is filed from
     * the M2 tab; M2's stays in M2.
     */
    'approval_date_tab' => [
        'm1' => 'm2',
    ],

    /*
     * A one-off catch-up: where a project that is already down the pipeline
     * belongs on the funding board, read from the department it sits in.
     *
     * This is NOT how projects get their zone from now on - the entry rule
     * above is. It exists only so `zones:backfill`
     * can place the existing backlog once, and it never touches a project the
     * Funding Manager has already put somewhere.
     */
    'backfill' => [
        'departments' => [
            1 => 'pre_ntp',   // Deal Review
            2 => 'ntp',       // Site Survey        - before installation
            3 => 'ntp',       // Engineering        - before installation
            4 => 'ntp',       // Permitting         - before installation
            5 => 'm1',        // Installation
            6 => 'm1',        // Inspection
            7 => 'm2',        // PTO                - after inspection
            8 => 'm2',        // Certificate of Completion
        ],

        /*
         * Departments the catch-up leaves alone. 9 is the operations Archive
         * lane: "active" means everything not sitting in it.
         */
        'skip_departments' => [9],
    ],

    /*
     * The lane that is kept off the board. It stays a valid move destination and
     * is read back through the board's Archived view.
     */
    'archived_zone' => 'archived',

    /*
     * The role the module is built for. A user holding only this role has no
     * Operations side at all, so they land on the board and see nothing else.
     */
    'role' => 'Funding Manager',
];
