<?php

namespace App\Support;

use App\Models\User;

/**
 * Sidebar items people may hide (Preferences > Menu). Until a user chooses,
 * their roles decide: a site engineer does not need supplier rankings, for
 * example. Permissions still decide what can be shown at all; hiding an item
 * never blocks the page, and an item is always shown while it is open.
 */
final class Navigation
{
    /** @var array<string, string> key => label (translated in the view) */
    public const HIDEABLE = [
        'projects' => 'Projects',
        'boqs' => 'BOQs',
        'expenses' => 'Expenses & Receipts',
        'reports' => 'Reports',
        'team' => 'Team Invitations',
        'prices' => 'Get Prices',
        'price-changes' => 'Price Changes',
        'top-suppliers' => 'Top Suppliers',
        'faqs' => 'FAQs',
    ];

    /** @var array<string, list<string>> role => items hidden by default */
    public const ROLE_DEFAULTS = [
        'site-engineer' => ['price-changes', 'top-suppliers', 'team'],
        'civil-engineer' => ['top-suppliers', 'team'],
        'contractor' => ['price-changes', 'top-suppliers', 'team'],
        'client' => ['prices', 'price-changes', 'top-suppliers', 'team', 'expenses'],
        'consultant' => ['top-suppliers', 'team'],
        'finance' => ['top-suppliers', 'price-changes'],
        'translator' => ['expenses', 'prices', 'price-changes', 'top-suppliers', 'team'],
    ];

    /** @return list<string> */
    public static function hiddenFor(User $user): array
    {
        $chosen = ($user->preferences ?? [])['hidden_nav'] ?? null;
        if (is_array($chosen)) {
            return array_values(array_intersect($chosen, array_keys(self::HIDEABLE)));
        }

        $roles = $user->roles()->pluck('slug')->all();
        // Owners and administrators see everything unless they choose otherwise.
        if ($roles === [] || array_intersect($roles, ['super-admin', 'administrator', 'admin', 'user', 'project-manager']) !== []) {
            return [];
        }

        $hidden = null;
        foreach ($roles as $role) {
            $defaults = self::ROLE_DEFAULTS[$role] ?? [];
            // With several roles, hide only what every role would hide.
            $hidden = $hidden === null ? $defaults : array_values(array_intersect($hidden, $defaults));
        }

        return $hidden ?? [];
    }

    /** Whether the user has chosen their own menu (rather than role defaults). */
    public static function customised(User $user): bool
    {
        return is_array(($user->preferences ?? [])['hidden_nav'] ?? null);
    }
}
