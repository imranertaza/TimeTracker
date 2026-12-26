<?php

namespace App\Support;

class Permissions
{
    /**
     * Every permission that can be granted to a role, grouped for the admin UI.
     *
     * @var array<string, array<string, string>>
     */
    public const GROUPS = [
        'Workspace' => [
            'dashboard.view' => 'View the dashboard',
            'reports.mine.view' => 'View own daily and monthly reports',
        ],
        'Reports' => [
            'reports.daily.view' => 'View daily reports for all staff',
            'reports.monthly.view' => 'View monthly reports for all staff',
            'reports.export' => 'Export report CSV files',
            'reports.door_open.review' => 'Accept or reject door-open claims',
            'sessions.view_all' => 'Open any staff member\'s session details',
            'screenshots.view_all' => 'View any staff member\'s screenshots',
        ],
        'Manual time' => [
            'manual_time.add' => 'Add manual time for themselves',
            'manual_time.add_others' => 'Add manual time for other staff',
            'manual_time.view_all' => 'View manual time for all staff',
            'manual_time.edit_any' => 'Edit any staff member\'s manual time',
            'manual_time.approve' => 'Approve, unapprove or reject manual time',
            'manual_time.permit' => 'Allow or block staff from adding manual time',
        ],
        'Staff and settings' => [
            'staff.view' => 'View staff accounts',
            'staff.manage' => 'Create and edit staff accounts',
            'settings.manage' => 'Change office settings',
            'roles.manage' => 'Create roles and change role permissions',
        ],
    ];

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return array_keys(self::labels());
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];

        foreach (self::GROUPS as $group) {
            $labels += $group;
        }

        return $labels;
    }

    public static function label(string $permission): string
    {
        return self::labels()[$permission] ?? $permission;
    }

    /**
     * @return array<int, string>
     */
    public static function defaultsFor(string $slug): array
    {
        return match ($slug) {
            'admin' => self::all(),
            'manager' => [
                'dashboard.view',
                'reports.daily.view',
                'reports.monthly.view',
                'reports.export',
                'reports.door_open.review',
                'sessions.view_all',
                'screenshots.view_all',
                'manual_time.add',
                'manual_time.add_others',
                'manual_time.view_all',
                'manual_time.edit_any',
                'manual_time.approve',
                'manual_time.permit',
                'staff.view',
            ],
            'staff' => [
                'dashboard.view',
                'reports.mine.view',
            ],
            default => [
                'dashboard.view',
                'reports.mine.view',
            ],
        };
    }
}
