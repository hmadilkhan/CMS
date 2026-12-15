<?php

/*
|--------------------------------------------------------------------------
| System Email Templates
|--------------------------------------------------------------------------
|
| Every automatic email the CRM sends is registered here with its default
| subject/body and the placeholders it can fill. Admins edit these on
| Operations > Email Scripts; an edited copy is stored in the
| `notification_templates` table and overrides the default below.
|
| Placeholders use single curly braces: {customer_first_name}. Only the
| placeholders listed for a template, plus the tags of every record under
| 'records', are available to it. 'placeholders' are the values the sending
| code passes itself (who triggered it, the note text...); 'records' are the
| things the email is about, and their tags (project_url, customer_phone,
| ...) come from config/notification_tags.php - add a tag there and every
| email about that record can use it. An unknown placeholder is rejected
| when saving, so a typo can never ship an email reading "Hello {frist_name}".
|
| Bodies are HTML (the editor produces HTML) and are wrapped in the branded
| mail layout, so no header, footer or signature is needed here.
|
| A template flagged 'per_user' => true goes to one specific user, so it shows
| on that user's profile as an on/off switch (see User::wantsEmail). Leave the
| flag off for an email sent to a fixed address or a recipient list.
|
*/

return [

    'project_assigned' => [
        'per_user' => true,
        'name' => 'Project Assigned',
        'group' => 'Projects',
        'description' => 'Sent to an employee when a project is assigned to them in a department.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the employee receiving the email',
            'project_name' => 'Project name',
            'project_code' => 'Project code, e.g. 1001',
            'customer_name' => 'Customer full name',
            'department_name' => 'Department the project moved into',
            'assigned_by' => 'Name of the user who assigned it',
            'notes' => 'Assignment notes (blank when none were entered)',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'Project Assigned: {project_name}',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>You have been assigned a project in the CRM.</p>'
            .'<p><strong>Project:</strong> {project_name}<br>'
            .'<strong>Customer:</strong> {customer_name}<br>'
            .'<strong>Department:</strong> {department_name}<br>'
            .'<strong>Assigned by:</strong> {assigned_by}<br>'
            .'<strong>Notes:</strong> {notes}</p>'
            .'<p><a href="{project_url}">View Project</a></p>'
            .'<p>Please review the project and take the necessary next steps.</p>',
    ],

    'project_date_updated' => [
        'per_user' => true,
        'name' => 'Project Milestone Date Updated',
        'group' => 'Projects',
        'description' => 'Sent to the sales person when the Permit, Installation, Inspection or PTO date is entered or changed. {milestone_details} expands to one headline and sentence per changed date.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the sales person receiving the email',
            'project_name' => 'Project name',
            'project_code' => 'Project code, e.g. 1001',
            'customer_name' => 'Customer full name',
            'milestone_headline' => 'Short headline of the first change, e.g. "PTO Approved"',
            'milestone_details' => 'The changed dates, each as a headline and a sentence',
            'updated_by' => 'Name of the user who changed the date',
            'updated_at' => 'Date the change was made',
            'project_url' => 'Link to the project page',
        ],
        'subject' => '{milestone_headline} - {project_name} [{project_code}]',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>Here are the latest updates on your project <strong>{project_name}</strong> ({project_code}).</p>'
            .'{milestone_details}'
            .'<p><strong>Customer:</strong> {customer_name}<br>'
            .'<strong>Updated by:</strong> {updated_by} on {updated_at}</p>'
            .'<p><a href="{project_url}">View Project</a></p>'
            .'<p>If anything here looks incorrect, please reply to this email or reach out to the project team.</p>',
    ],

    'project_guest_link' => [
        'name' => 'Project Guest Link',
        'group' => 'Projects',
        'description' => 'Sent from a project page to an outside sub-contractor (no CRM user) with a read-only link to that project\'s notes, fields and files.',
        // No records: the recipient is outside the company, so record tags
        // (customer phone, ...) must not be available to this email.
        'records' => [],
        'placeholders' => [
            'guest_name' => 'Name entered for the guest ("there" when none was entered)',
            'sender_name' => 'Name of the user who sent the link',
            'project_name' => 'Project name',
            'project_code' => 'Project code, e.g. 1001',
            'guest_link_url' => 'The guest link',
            'expires_on' => 'Date the link stops working, or "no expiry date"',
        ],
        'subject' => 'Project access: {project_name} (#{project_code})',
        'body' => '<p>Hello {guest_name},</p>'
            .'<p>{sender_name} has shared project <strong>{project_name}</strong> (#{project_code}) with you. '
            .'The link below shows the project\'s notes, details and files. It is read-only and needs no login.</p>'
            .'<p><a href="{guest_link_url}">Open the project</a></p>'
            .'<p>The link works until {expires_on}. Please do not forward it.</p>',
    ],

    'ntp_submittal_ready' => [
        'per_user' => true,
        'name' => 'Project Ready for NTP Submittal',
        'group' => 'Projects',
        'description' => 'Sent to every Funding Manager when a project\'s Permit Approval Date is first entered. A revised date does not send it again.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the Funding Manager receiving the email',
            'finance_option' => 'The deal\'s finance option, e.g. Cash or Prepaid PPA',
        ],
        'subject' => 'Project Ready for NTP Submittal - {project_name}',
        'body' => '<p>{project_name} is ready for NTP submittal - {finance_option}</p>'
            .'<p><a href="{project_url}">View Project</a></p>',
    ],

    'm1_submittal_ready' => [
        'per_user' => true,
        'name' => 'Project Ready for M1 Submittal',
        'group' => 'Projects',
        'description' => 'Sent to every Funding Manager when a project\'s Inspection Approval Date is first entered. A revised date does not send it again.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the Funding Manager receiving the email',
            'finance_option' => 'The deal\'s finance option, e.g. Cash or Prepaid PPA',
        ],
        'subject' => 'Project Ready for M1 Submittal - {project_name}',
        'body' => '<p>{project_name} is ready for M1 submittal - {finance_option}</p>'
            .'<p><a href="{project_url}">View Project</a></p>',
    ],

    'm2_submittal_ready' => [
        'per_user' => true,
        'name' => 'Project Ready for M2 Submittal',
        'group' => 'Projects',
        'description' => 'Sent to every Funding Manager when a project\'s PTO Approval Date is first entered. A revised date does not send it again.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the Funding Manager receiving the email',
            'finance_option' => 'The deal\'s finance option, e.g. Cash or Prepaid PPA',
        ],
        'subject' => 'Project Ready for M2 Submittal - {project_name}',
        'body' => '<p>{project_name} is ready for M2 submittal - {finance_option}</p>'
            .'<p><a href="{project_url}">View Project</a></p>',
    ],

    'daily_follow_ups' => [
        'per_user' => true,
        'name' => 'Daily Follow Ups (6 AM)',
        'group' => 'Projects',
        'description' => 'Sent at 6 AM Pacific to each employee with open follow ups due that day or overdue. Not sent when there are none.',
        'records' => [],
        'placeholders' => [
            'recipient_name' => 'Name of the employee receiving the email',
            'digest_date' => 'The day, e.g. Tuesday, Dec 15',
            'due_today_count' => 'How many follow ups are due today',
            'overdue_count' => 'How many older follow ups are still open',
            'total_count' => 'Due today + overdue',
            'follow_ups' => 'The two tables (Due today, Overdue): project link, lane, what to do, due',
            'dashboard_url' => 'Link to the employee\'s dashboard',
            'settings_url' => 'Link to the profile page, where this email is switched off',
        ],
        'subject' => 'Your follow ups for {digest_date} ({total_count})',
        'body' => '<p>Good morning {recipient_name},</p>'
            .'<p>You have <strong>{due_today_count} follow up(s) due today</strong> and <strong>{overdue_count} overdue</strong>.</p>'
            .'{follow_ups}'
            .'<p>Mark a follow up resolved from your dashboard once it is done.</p>'
            .'<p><a href="{dashboard_url}">Open my dashboard</a></p>'
            .'<p style="font-size:12px;color:#888;">You get this email because Daily Follow Ups is on in your profile. <a href="{settings_url}">Turn this email off in your notification settings</a>.</p>',
    ],

    'note_mentioned' => [
        'per_user' => true,
        'name' => 'Mentioned in a Project Note',
        'group' => 'Projects',
        'description' => 'Sent to an employee tagged with @ in a project note.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the employee receiving the email',
            'mentioned_by' => 'Name of the user who wrote the note',
            'project_name' => 'Project name',
            'note' => 'The note text',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'You were mentioned in a project note',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>{mentioned_by} mentioned you in a note on project: {project_name}</p>'
            .'<p><strong>Note:</strong> {note}</p>'
            .'<p><a href="{project_url}">View Project</a></p>'
            .'<p>Thank you for using our application!</p>',
    ],

    'email_received' => [
        'per_user' => true,
        'name' => 'New Email Received for a Project',
        'group' => 'Projects',
        'description' => 'Sent to the assigned employee when a customer replies to a project email.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the employee receiving the email',
            'project_name' => 'Project name',
            'email_subject' => 'Subject of the received email',
            'sender' => 'Who the email came from',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'New Email Received for Project: {project_name}',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>A new email was received for the project: {project_name}</p>'
            .'<p><strong>Subject:</strong> {email_subject}<br>'
            .'<strong>From:</strong> {sender}</p>'
            .'<p><a href="{project_url}">View Project</a></p>'
            .'<p>Thank you for using our application!</p>',
    ],

    'service_ticket_created' => [
        'per_user' => true,
        'name' => 'Service Ticket Assigned',
        'group' => 'Service Tickets',
        'description' => 'Sent to the assigned user when a new service ticket is created.',
        'records' => ['ticket', 'project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the user receiving the email',
            'ticket_id' => 'Ticket number',
            'ticket_subject' => 'Ticket subject',
            'priority' => 'Ticket priority',
            'project_name' => 'Project the ticket belongs to',
            'notes' => 'Ticket notes',
            'ticket_url' => 'Link to the service dashboard',
        ],
        'subject' => 'New Service Ticket Assigned - #{ticket_id}',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>A new service ticket has been assigned to you.</p>'
            .'<p><strong>Subject:</strong> {ticket_subject}<br>'
            .'<strong>Priority:</strong> {priority}<br>'
            .'<strong>Project:</strong> {project_name}<br>'
            .'<strong>Notes:</strong> {notes}</p>'
            .'<p><a href="{ticket_url}">View Ticket</a></p>'
            .'<p>Please review and take necessary action.</p>',
    ],

    'service_ticket_resolved' => [
        'per_user' => true,
        'name' => 'Service Ticket Resolved',
        'group' => 'Service Tickets',
        'description' => 'Sent to the person who raised the ticket once it is resolved.',
        'records' => ['ticket', 'project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the user receiving the email',
            'ticket_id' => 'Ticket number',
            'ticket_subject' => 'Ticket subject',
            'project_name' => 'Project the ticket belongs to',
            'priority' => 'Ticket priority',
            'resolved_by' => 'Name of the user who resolved it',
            'ticket_url' => 'Link to the service dashboard',
        ],
        'subject' => 'Ticket Resolved - #{ticket_id}',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>Great news! Your service ticket has been resolved.</p>'
            .'<p><strong>Ticket Subject:</strong> {ticket_subject}<br>'
            .'<strong>Project:</strong> {project_name}<br>'
            .'<strong>Priority:</strong> {priority}<br>'
            .'<strong>Resolved by:</strong> {resolved_by}</p>'
            .'<p><a href="{ticket_url}">View Ticket</a></p>'
            .'<p>Thank you for using our service!</p>',
    ],

    'service_ticket_comment' => [
        'per_user' => true,
        'name' => 'New Comment on a Service Ticket',
        'group' => 'Service Tickets',
        'description' => 'Sent to the person who raised the ticket when someone comments on it.',
        'records' => ['ticket', 'project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the user receiving the email',
            'ticket_id' => 'Ticket number',
            'ticket_subject' => 'Ticket subject',
            'comment_by' => 'Name of the user who commented',
            'comment' => 'The comment text',
            'ticket_url' => 'Link to the service dashboard',
        ],
        'subject' => 'New Comment on Ticket #{ticket_id}',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>A new comment has been added to your ticket.</p>'
            .'<p><strong>Ticket Subject:</strong> {ticket_subject}<br>'
            .'<strong>Comment by:</strong> {comment_by}<br>'
            .'<strong>Comment:</strong> {comment}</p>'
            .'<p><a href="{ticket_url}">View Ticket</a></p>'
            .'<p>Thank you for using our service!</p>',
    ],

    'site_survey_scheduled' => [
        'per_user' => true,
        'name' => 'Site Survey Scheduled',
        'group' => 'Site Surveys',
        'description' => 'Sent to the technician when a site survey is booked for them.',
        'records' => ['survey', 'project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the technician receiving the email',
            'survey_date' => 'Survey date',
            'start_time' => 'Start time',
            'end_time' => 'End time',
            'customer_address' => 'Address of the survey',
            'survey_url' => 'Link to the survey',
        ],
        'subject' => 'New Site Survey Scheduled',
        'body' => '<p>Hello {recipient_name},</p>'
            .'<p>A new site survey has been scheduled for you.</p>'
            .'<p><strong>Date:</strong> {survey_date}<br>'
            .'<strong>Time:</strong> {start_time} - {end_time}<br>'
            .'<strong>Address:</strong> {customer_address}</p>'
            .'<p><a href="{survey_url}">View Details</a></p>',
    ],

    'acceptance_review_sent' => [
        'per_user' => true,
        'name' => 'Acceptance Review Sent',
        'group' => 'Acceptance',
        'description' => 'Sent to the sales person when a Project Acceptance Review is submitted for their approval.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the sales person receiving the email',
            'customer_name' => 'Customer full name',
            'project_name' => 'Project name',
            'project_url' => 'Link to the project page',
            'support_email' => 'Support address shown in the closing line',
        ],
        'subject' => 'Project Acceptance Review - {customer_name}',
        'body' => '<p>Hi {recipient_name}</p>'
            .'<p>The Project Acceptance Review for the project {customer_name} is ready to be approved.</p>'
            .'<p>Please login to the CRM and navigate to the &ldquo;Acceptance&rdquo; tab within the project to approve or dispute the commission amount.</p>'
            .'<p>Project URL: <a href="{project_url}">{project_url}</a></p>'
            .'<p>We look forward to getting a reply within the next 24 hours, after which we will assume the commission as approved.</p>'
            .'<p>If you have any questions, please reach out to us at {support_email}</p>'
            .'<p>Thank you for your continued support!</p>'
            .'<p>The Solen Energy Construction Engineering Team</p>',
    ],

    'acceptance_review_status' => [
        'name' => 'Acceptance Review Approved / Rejected',
        'group' => 'Acceptance',
        'description' => 'Sent to the engineering team once the sales person approves or rejects an Acceptance Review. {status} becomes "approved" or "rejected".',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'recipient_name' => 'Name of the assigned employee',
            'customer_name' => 'Customer full name',
            'project_name' => 'Project name',
            'status' => 'Either "approved" or "rejected"',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'Project Acceptance Review Status - {customer_name}',
        'body' => '<p>Hi {recipient_name}</p>'
            .'<p>The Project Acceptance Review for {customer_name} has been {status}</p>'
            .'<p>Project URL: <a href="{project_url}">{project_url}</a></p>'
            .'<p>Please take the necessary steps to continue moving the job forward.</p>'
            .'<p>Thank you!.</p>',
    ],
    'finance_milestone_triggered' => [
        'name' => 'Finance Milestone Triggered',
        'group' => 'Finance',
        'description' => 'Sent to the accounting recipients when a finance milestone payment becomes collectable.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'project_name' => 'Project name',
            'milestone_label' => 'Milestone that was triggered',
            'customer_name' => 'Customer full name',
            'amount' => 'Amount to collect, formatted, e.g. 1,250.00',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'Finance Milestone Triggered: {project_name} - {milestone_label}',
        'body' => '<p>Dear Accounting Team,</p>'
            .'<p>Please collect ${amount} from <a href="{project_url}">{customer_name}</a>.</p>'
            .'<p>Thank you</p>',
    ],

    'finance_milestone_payable' => [
        'name' => 'Finance Milestone Payable',
        'group' => 'Finance',
        'description' => 'Sent to the accounting recipients when a Payable finance milestone (e.g. Commission 1 / 2 to the Sales Partner) becomes due.',
        'records' => ['project', 'customer'],
        'placeholders' => [
            'project_name' => 'Project name',
            'milestone_label' => 'Milestone that was triggered',
            'customer_name' => 'Customer full name',
            'payee_name' => 'Who is paid, e.g. the sales partner',
            'amount' => 'Amount to pay, formatted, e.g. 1,250.00',
            'project_url' => 'Link to the project page',
        ],
        'subject' => 'Finance Milestone Payable: {project_name} - {milestone_label}',
        'body' => '<p>Dear Accounting Team,</p>'
            .'<p>Please pay ${amount} to {payee_name} for <a href="{project_url}">{customer_name}</a> ({milestone_label}).</p>'
            .'<p>Thank you</p>',
    ],

];
