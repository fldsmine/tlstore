<?php

/*
|--------------------------------------------------------------------------
| Administrator permissions
|--------------------------------------------------------------------------
|
| The single source of truth for what each administrator role may reach. Both
| the browser console (via EnsureAdminRole and the controllers, which read
| AdminPermissions) and the admin API (via the `admin.role:` route middleware)
| are derived from this file, so a new area is granted in one place only.
|
| `areas` are capabilities. `modules` maps a generic `/admin/modules/{module}`
| key to the area that guards it.
|
*/

$all = ['developer', 'super_admin', 'admin', 'content_admin', 'moderator', 'finance'];
$operators = ['developer','super_admin', 'admin'];
$contentTeam = ['developer','super_admin', 'admin', 'content_admin'];
$moderationTeam = ['developer','super_admin', 'admin', 'moderator'];
$financeTeam = ['developer','super_admin', 'admin', 'finance'];

return [

    // The canonical role list. AdminRole mirrors these values.
    'roles' => $all,

    'areas' => [

        // ---------------------------------------------------------- Workspace
        'dashboard' => [
            'label' => 'Overview',
            'group' => 'Workspace',
            'roles' => $all,
        ],
        // Who is using the product and on what: mobile app vs web app, daily
        // active members, sign-ins and registered devices. Read-only reporting.
        'app-usage' => [
            'label' => 'App usage & sign-in analytics',
            'group' => 'Workspace',
            'roles' => $operators,
        ],
        'users' => [
            'label' => 'Users & account pages',
            'group' => 'Workspace',
            'roles' => ['super_admin', 'admin', 'moderator', 'finance'],
        ],
        'users.wallet' => [
            'label' => 'Wallet adjustments',
            'group' => 'Workspace',
            'roles' => $financeTeam,
        ],
        'users.sanctions' => [
            'label' => 'Ban, message and revoke devices',
            'group' => 'Workspace',
            'roles' => $moderationTeam,
        ],
        'users.manage' => [
            'label' => 'Account status, email, sessions, passwords, profile, delete',
            'group' => 'Workspace',
            'roles' => $operators,
        ],
        'users.impersonate' => [
            'label' => 'Impersonate a user',
            'group' => 'Workspace',
            'roles' => ['super_admin'],
        ],
        'admins' => [
            'label' => 'Administrator accounts',
            'group' => 'Workspace',
            'roles' => ['developer','super_admin'],
        ],
        'admins.roles' => [
            'label' => 'Change an administrator role',
            'group' => 'Workspace',
            'roles' => ['super_admin'],
        ],

        // -------------------------------------------------------------- Money
        'gateway-payments' => [
            'label' => 'Gateway payments & manual settlement',
            'group' => 'Money',
            'roles' => ['developer'],
        ],
        'gateway-balances' => [
            'label' => 'Live gateway balances',
            'group' => 'Money',
            'roles' => ['developer'],
        ],
        'withdrawals' => [
            'label' => 'Withdrawals',
            'group' => 'Money',
            'roles' => $financeTeam,
        ],
        'payment-options' => [
            'label' => 'Deposit methods & banks',
            'group' => 'Money',
            'roles' => $financeTeam,
        ],
        'withdrawal-options' => [
            'label' => 'Withdrawal methods',
            'group' => 'Money',
            'roles' => $financeTeam,
        ],
        'campaigns' => [
            'label' => 'Campaign requests',
            'group' => 'Money',
            'roles' => $moderationTeam,
        ],
        'exchange-rates' => [
            'label' => 'Exchange rates (live reload & manual override)',
            'group' => 'Money',
            'roles' => $operators,
        ],
        'moderation.deposits' => [
            'label' => 'Manual deposit moderation',
            'group' => 'Money',
            'roles' => ['developer'],
        ],

        // ----------------------------------------------- Marketplace & content
        'content' => [
            'label' => 'Catalog, editorial, packages & locations',
            'group' => 'Marketplace & content',
            'roles' => $contentTeam,
        ],
        'content.rank-levels' => [
            'label' => 'Ranking levels',
            'group' => 'Marketplace & content',
            'roles' => $operators,
        ],
        'content.publishing' => [
            'label' => 'Questionnaire version links',
            'group' => 'Marketplace & content',
            'roles' => $operators,
        ],
        'social-platforms' => [
            'label' => 'Social platforms',
            'group' => 'Marketplace & content',
            'roles' => $contentTeam,
        ],
        'review-campaigns' => [
            'label' => 'Review campaigns',
            'group' => 'Marketplace & content',
            'roles' => $contentTeam,
        ],

        // --------------------------------------------------------- Moderation
        'moderation.reviews' => [
            'label' => 'App review moderation',
            'group' => 'Moderation',
            'roles' => $moderationTeam,
        ],
        'moderation.social' => [
            'label' => 'Ad shares & social-follow rewards',
            'group' => 'Moderation',
            'roles' => $moderationTeam,
        ],
        'moderation.reports' => [
            'label' => 'App reports',
            'group' => 'Moderation',
            'roles' => $moderationTeam,
        ],

        // ----------------------------------------------------- Messaging
        'notifications' => [
            'label' => 'Email & notification templates',
            'group' => 'Messaging',
            'roles' => $operators,
        ],
        'telegram' => [
            'label' => 'Telegram messaging',
            'group' => 'Messaging',
            'roles' => $operators,
        ],
        'support' => [
            'label' => 'Support tickets',
            'group' => 'Messaging',
            'roles' => $moderationTeam,
        ],

        // ----------------------------------------------------- Configuration
        'settings' => [
            'label' => 'System settings',
            'group' => 'Configuration',
            'roles' => ['super_admin'],
        ],
        'settings.api-keys' => [
            'label' => 'API keys & environment',
            'group' => 'Configuration',
            'roles' => ['super_admin'],
        ],
        'operations' => [
            'label' => 'Referrals, audit log & VAS orders',
            'group' => 'Configuration',
            'roles' => $operators,
        ],
        // Holiday breaks close the member task boards and write the message
        // every member reads, so they stay with the operators.
        'holidays' => [
            'label' => 'Public holidays (task breaks & holiday message)',
            'group' => 'Configuration',
            'roles' => $operators,
        ],
        // The AI listing generator spends provider credit and writes catalog
        // rows, so it stays with the operators rather than the content team.
        'listings-generator' => [
            'label' => 'AI listing generator (runs listings:generate)',
            'group' => 'Configuration',
            'roles' => $operators,
        ],
    ],

    /*
     | Generic `/admin/modules/{module}` screens: module key => guarding area.
     | A module missing from this map is a 404, exactly as before.
     */
    'modules' => [
        'apps' => 'content',
        'ads' => 'content',
        'sponsored-tasks' => 'content',
        'sponsored-submissions' => 'content',
        'subscription-plans' => 'content',
        'package-addons' => 'content',
        'review-questions' => 'content',
        'review-templates' => 'content',
        'review-template-versions' => 'content.publishing',
        'template-question-links' => 'content.publishing',
        'announcements' => 'content',
        'faqs' => 'content',
        'testimonials' => 'content',
        'legal-documents' => 'content',
        'rank-levels' => 'content.rank-levels',
        'countries' => 'content',
        'regions' => 'content',
        'region-countries' => 'content',
        'banks' => 'payment-options',
        'app-versions' => 'content',
        'app-reports' => 'moderation.reports',
        'referrals' => 'operations',
        'social-follow-activity' => 'moderation.social',
        'audit-logs' => 'operations',
        'system-settings' => 'settings',
        'vtu-orders' => 'operations',
    ],
];
