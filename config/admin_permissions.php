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

$all = ['super_admin', 'admin', 'content_admin', 'moderator', 'finance'];
$operators = ['super_admin', 'admin'];
$contentTeam = ['super_admin', 'admin', 'content_admin'];
$moderationTeam = ['super_admin', 'admin', 'moderator'];
$financeTeam = ['super_admin', 'admin', 'finance'];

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
            'roles' => ['super_admin'],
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
            'roles' => $financeTeam,
        ],
        'gateway-balances' => [
            'label' => 'Live gateway balances',
            'group' => 'Money',
            'roles' => ['super_admin'],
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
        'moderation.deposits' => [
            'label' => 'Manual deposit moderation',
            'group' => 'Money',
            'roles' => $financeTeam,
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
            'label' => 'Referrals, audit log, VAS orders & exchange rates',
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
        'subscription-groups' => 'content',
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
        'review-moderation' => 'moderation.reviews',
        'share-moderation' => 'moderation.social',
        'social-follow-activity' => 'moderation.social',
        'deposit-moderation' => 'moderation.deposits',
        'audit-logs' => 'operations',
        'system-settings' => 'settings',
        'vtu-orders' => 'operations',
        'exchange-rates' => 'operations',
    ],
];
