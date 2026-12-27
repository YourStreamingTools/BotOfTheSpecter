<?php
// The pages this site has: search, free games, and a channel's page, commands and store.
function members_is_page(string $path): bool
{
    return in_array($path, ['/', '/index.php', '/freegames.php'], true)
        || preg_match('#^/[A-Za-z0-9_]{1,64}(/(store|commands)?)?$#i', $path) === 1;
}

// Where to go after signing in. Anything that is not one of our pages goes to the search page.
function members_safe_return($raw): string
{
    if (!is_string($raw) || $raw === '' || $raw[0] !== '/') {
        return '/';
    }
    $path = strtok($raw, '?#');
    return $path !== false && members_is_page($path) ? $path : '/';
}
