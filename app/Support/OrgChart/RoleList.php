<?php

namespace App\Support\OrgChart;

use App\Support\AccountRoles;

/**
 * Spec 419 amendment 2: the owner's role list and each role's "Sees all pages" as first set. Migration 419200 adds the
 * missing roles to the roles table (ADDED) and seeds every active company's RolePageAccess row from SEES_ALL (a role a
 * company already set keeps its value). The list lives here only; the seeding path (RolePageAccess::seed) takes it.
 */
final class RoleList
{
    /** The roles added when missing (global roles table, guard web). No permission or nav row is copied to them. */
    public const ADDED = [
        AccountRoles::MARKETING_STAFF_2, AccountRoles::MARKETING_STAFF_3, AccountRoles::SENIOR_MARKETING, AccountRoles::MARKETING_MANAGER,
        AccountRoles::MARKETING_ASSISTANT_1, AccountRoles::MARKETING_ASSISTANT_2, AccountRoles::MARKETING_ASSISTANT_3,
        AccountRoles::MARKETING_ASSISTANT_OIC, AccountRoles::SENIOR_DATA_ENCODER, AccountRoles::DATA_ENCODER_2,
        AccountRoles::QA, AccountRoles::SENIOR_QA, AccountRoles::QA_OIC,
    ];

    /**
     * "Sees all pages" per role: off for the marketing roles (their team's pages only), on for the marketing assistants
     * (encoding), the data encoders, QA, Admin and the CEO (the Owner and the CEO are always on anyway).
     *
     * @var array<string, bool>
     */
    public const SEES_ALL = [
        AccountRoles::MARKETING_OIC => false,
        AccountRoles::MARKETING => false,
        AccountRoles::MARKETING_STAFF_2 => false,
        AccountRoles::MARKETING_STAFF_3 => false,
        AccountRoles::SENIOR_MARKETING => false,
        AccountRoles::MARKETING_MANAGER => false,
        AccountRoles::MARKETING_ASSISTANT_1 => true,
        AccountRoles::MARKETING_ASSISTANT_2 => true,
        AccountRoles::MARKETING_ASSISTANT_3 => true,
        AccountRoles::MARKETING_ASSISTANT_OIC => true,
        AccountRoles::DATA_ENCODER => true,
        AccountRoles::DATA_ENCODER_OIC => true,
        AccountRoles::SENIOR_DATA_ENCODER => true,
        AccountRoles::DATA_ENCODER_2 => true,
        AccountRoles::QA => true,
        AccountRoles::SENIOR_QA => true,
        AccountRoles::QA_OIC => true,
        AccountRoles::ADMIN => true,
        AccountRoles::CEO => true,
    ];

    /**
     * Spec 419 amendment 3: each role's department and rank (higher = more senior), as migration 419400 first fills the
     * roles table's `department` and `rank` columns (the CEO edits them on /roles/index afterwards). Owner, CEO and Admin
     * have none. A branch editor gives only roles of their own department ranked below their own (RoleAssigner).
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const LADDER = [
        AccountRoles::MARKETING => ['Marketing', 1],
        AccountRoles::MARKETING_STAFF_2 => ['Marketing', 2],
        AccountRoles::MARKETING_STAFF_3 => ['Marketing', 3],
        AccountRoles::SENIOR_MARKETING => ['Marketing', 4],
        AccountRoles::MARKETING_OIC => ['Marketing', 5],
        AccountRoles::MARKETING_MANAGER => ['Marketing', 6],
        AccountRoles::MARKETING_ASSISTANT_1 => ['Marketing Assistant', 1],
        AccountRoles::MARKETING_ASSISTANT_2 => ['Marketing Assistant', 2],
        AccountRoles::MARKETING_ASSISTANT_3 => ['Marketing Assistant', 3],
        AccountRoles::MARKETING_ASSISTANT_OIC => ['Marketing Assistant', 5],
        AccountRoles::DATA_ENCODER => ['Data Encoder', 1],
        AccountRoles::DATA_ENCODER_2 => ['Data Encoder', 2],
        AccountRoles::SENIOR_DATA_ENCODER => ['Data Encoder', 4],
        AccountRoles::DATA_ENCODER_OIC => ['Data Encoder', 5],
        AccountRoles::QA => ['QA', 1],
        AccountRoles::SENIOR_QA => ['QA', 4],
        AccountRoles::QA_OIC => ['QA', 5],
    ];

    /** Seeds every active company's "Sees all pages" row (RolePageAccess::seed; idempotent, earlier choices kept). */
    public static function seedSeesAll(): void
    {
        RolePageAccess::seed(self::SEES_ALL, \App\Support\Company::active());
    }
}
