<?php

namespace App\Support;

use App\Models\User;
use App\Models\World;

/**
 * The only definition of the application's top navigation. The Blade header renders it directly and
 * the React top bar receives the same arrays in the /api/auth/user payload.
 */
class AppNavigation
{
    /** Views name their section with the old header keys; both spellings stay valid. */
    private const ACTIVE_ALIASES = ['write' => 'books', 'reviews' => 'feedback'];

    /** @return array{items: list<array>, account: list<array>, search_world_url: ?string} */
    public static function for(User $user): array
    {
        return ['items' => self::items($user), 'account' => self::accountMenu($user), 'search_world_url' => self::searchWorldUrl($user)];
    }

    /** React has no world search of its own, so it links to the home of the world the author last opened. */
    private static function searchWorldUrl(User $user): ?string
    {
        if (! $user->can('worlds.view')) {
            return null;
        }
        $lastWorldId = $user->profile?->last_opened['world_id'] ?? null;
        $worlds = World::where('author_id', $user->id);
        $world = $lastWorldId ? (clone $worlds)->whereKey($lastWorldId)->first() : null;
        $world ??= $worlds->latest('updated_at')->first();

        return $world ? route('studio.world', $world, false) : null;
    }

    public static function activeKey(?string $active): ?string
    {
        return self::ACTIVE_ALIASES[$active] ?? $active;
    }

    private static function items(User $user): array
    {
        // A reviewer-only account has no books or worlds of its own, only what was shared with it.
        $reviewerOnly = $user->can('reviews.view') && ! $user->can('manuscripts.view');

        return array_values(array_filter([
            $user->can('dashboard.access') ? self::item('home', 'Home', '/dashboard', 'home') : null,
            $user->can('manuscripts.view') ? self::item('books', 'Books', '/studio', 'book-open') : null,
            $user->can('worlds.view') ? self::item('worlds', 'Worlds', '/studio/worlds', 'globe-alt') : null,
            $user->canAny(['poems.view', 'collections.view']) ? self::item('poems', 'Poems', '/dashboard/poems', 'document-text') : null,
            $reviewerOnly ? self::item('feedback', 'Feedback', '/studio/reviews', 'document-magnifying-glass') : null,
        ]));
    }

    private static function accountMenu(User $user): array
    {
        return array_values(array_filter([
            $user->can('account.view') ? self::item('settings', 'Settings', '/account', 'cog-6-tooth') : null,
            $user->can('reviews.view') ? self::item('reviews', 'Editorial feedback', '/studio/reviews', 'document-magnifying-glass') : null,
            $user->can('incidents.manage') ? [...self::item('incidents', 'System problems', '/studio/incidents', 'exclamation-triangle'), 'divider' => true] : null,
            [...self::item('sign-out', 'Sign out', '/logout', 'arrow-right-start-on-rectangle'), 'divider' => true, 'action' => 'sign-out'],
        ]));
    }

    private static function item(string $key, string $label, string $href, string $icon): array
    {
        return ['key' => $key, 'label' => $label, 'href' => $href, 'icon' => $icon];
    }
}
