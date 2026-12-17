<?php

/*
 * Spec 385 A.2 (CeoComparisonGrepTest): the lines that still name the CEO role, each reviewed. A line is listed by its
 * file and a piece of its text; the piece covers every line of that file that contains it. None of these lets a CEO in
 * where an Owner is kept out: they display a role name, name the CEO "view mode" of a page (not a role), are the CEO
 * column of the per-role rows the Owner reads too (AccountRoles::rowRole), or are role lists that name the Owner as well.
 */
return [
    'app/Boardroom/Orchestrator/ContextBuilder.php' => [
        "?? 'CEO')" => 'display: the fallback author name of an AI Boardroom brief',
    ],
    'app/Http/Controllers/CampaignAssignmentController.php' => [
        "'^(owner|ceo|marketing" => 'SQL list of the people a campaign can be assigned to: names the Owner and the CEO (and Marketing)',
        "LIKE 'owner%' OR LOWER(role) LIKE 'ceo%'" => 'SQL sort order of that list: the Owner and CEOs first (display)',
    ],
    'app/Http/Controllers/ChatbotInboxController.php' => [
        "array_merge(['CEO'], \$roles)" => 'the reply-roles list as stored and shown (it always names the CEO); who may send is canSend, which uses isCeoOrOwner',
    ],
    'app/Http/Controllers/ItemController.php' => [
        "in_array(\$viewAs, ['ceo', 'marketing'], true)) \$viewAs = 'ceo'" => "the /item page's view mode (ceo or marketing), not a role; who may use it is \$isCEO (isCeoOrOwner)",
        "\$isCEO && \$viewAs === 'ceo'" => 'the view mode, after the isCeoOrOwner check',
        "&& \$viewAs === 'ceo'" => 'the view mode, after the isCeoOrOwner check',
    ],
    'app/Http/Controllers/NavSettingsController.php' => [
        "        'CEO'," => "the CEO column of the nav matrix; the Owner reads the CEO's column (AccountRoles::rowRole), so it is the Owner's too",
    ],
    'app/Http/Controllers/OrderEncodeNotesController.php' => [
        "?? 'CEO')" => 'display: the name written on a note when the signed-in user has none',
    ],
    'app/Services/OwnerPrivate/OwnerPrivateRead.php' => [
        "in_array(\$viewAs, ['ceo', 'marketing'], true)) \$viewAs = 'ceo'" => "the /owner/private view mode (ceo or marketing), not a role; who may use it is \$isCEO (isCeoOrOwner)",
        "\$isCEO && \$viewAs === 'ceo'" => 'the view mode, after the isCeoOrOwner check',
    ],
    'app/Models/NavLink.php' => [
        "'visible'=>[" => "the factory nav rows per role (the CEO column included); the Owner reads the CEO's rows (AccountRoles::rowRole)",
    ],
    'app/Support/OrgChart/RoleList.php' => [
        'AccountRoles::CEO => true' => "spec 419 amendment 2: the CEO's \"Sees all pages\" as seeded; RolePageAccess::fixed (isCeoOrOwner) keeps the CEO and the Owner on whatever the row says",
    ],
    'app/Support/OrgChart/OrgChart.php' => [
        "['id' => 'ceo', 'name' => 'CEO']" => 'spec 389: the default name of the top org-chart level (display, editable)',
        "public const DEFAULT_ROLES = ['CEO' => 'ceo'" => "spec 389: the default role-to-level map; who sees every page is decided first by isCeoOrOwner (TeamPages), and the Owner is above every level",
    ],
    'resources/views/components/layout.blade.php' => [
        "canonical(\$actualRole) ?? 'CEO'" => 'display: the "(actual)" label of the view-as menu (only a CEO or the Owner sees the menu)',
    ],
    'resources/views/dashboard.blade.php' => [
        "hasRole('CEO')" => 'display: the welcome banner text on the home page (a Spatie role read, no access)',
    ],
    'resources/views/item/index.blade.php' => [
        "(\$viewAs ?? 'ceo') === 'ceo'" => 'the view mode, after $isCEO (isCeoOrOwner)',
        "viewAs === 'ceo'" => 'the view mode in the page script',
        "viewAs !== 'ceo'" => 'the view mode in the page script',
        "'noteLabel' => 'CEO'" => "display: the label of the CEO's own action note",
    ],
    'resources/views/owner/private-snapshots-index.blade.php' => [
        "\$va === 'ceo'" => 'display: the view mode a snapshot was taken in',
    ],
    'resources/views/owner/private.blade.php' => [
        "(\$viewAs ?? 'ceo') === 'ceo'" => 'the view mode, after $isCEO (isCeoOrOwner)',
        "viewAs === 'ceo'" => 'the view mode in the page script',
        "viewAs !== 'ceo'" => 'the view mode in the page script',
        "'noteLabel' => 'CEO'" => "display: the label of the CEO's own action note",
    ],
    'resources/views/owner/_claude_action_modal.blade.php' => [
        "\$noteLabel = 'Claude' | 'CEO'" => 'a Blade comment block naming the two notes',
        "\$note === 'ceo'" => "which of the two notes (claude or ceo) the partial draws, not a role",
    ],
    'resources/views/owner/_claude_action_modal_js.blade.php' => [
        "\$note === 'ceo'" => "which of the two notes (claude or ceo) the partial saves, not a role",
    ],
];
