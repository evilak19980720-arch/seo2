<?php

// Alternatives for fixed site wording: each site uses one of them (ThemeContext::t), so the same
// sentence does not repeat word for word across sites. The first entry matches theme.php. An entry with
// "parts" is built from one piece of each list, joined by a space (an empty piece is left out).
return [
    'read_more' => ['Read more', 'Learn more', 'Keep reading', 'See details', 'Find out more', 'More info'],
    'view_all' => ['View all', 'See all', 'Show all', 'See the full list', 'Browse all', 'See more'],
    'get_started' => ['Get started', 'Start now', "Let's go", 'First steps', 'Begin'],
    'see_also' => ['See also', 'Read next', 'You may also like', 'Related pages', 'Keep exploring'],
    'pages' => ['Pages', 'Navigation', 'Explore', 'Menu', 'Quick links'],
    'more_pages' => ['More', 'Information', 'Learn more', 'Resources', 'Support'],
    'legal' => ['Legal', 'Terms & policies', 'Legal information', 'Policies', 'Legal notices'],
    'all_items' => ['All', 'Everything', 'Show all', 'All options'],
    'rights' => ['All rights reserved.', 'Rights reserved.', 'All rights protected.', 'No reproduction without permission.'],
    'latest' => ['Latest articles', 'Recent articles', "What's new", 'Recent posts', 'Just published'],
    'related' => ['Related articles', 'Read also', 'More on this topic', 'Similar reads'],
    'child_grid' => ['Explore', 'Browse', 'Discover', 'Take a look'],
    'back_home' => ['Back to home', 'Go to the home page', 'Return home', 'Home page'],
    'cookie_accept' => ['Accept', 'Accept cookies', 'I agree', 'Allow', 'OK, accept', 'Accept all', 'Sounds good', 'Got it, accept'],
    'cookie_reject' => ['Reject', 'Reject cookies', "Don't accept", 'Not now', 'Decline', 'Essential only', 'No thanks', 'Refuse'],
    'cookie_text' => ['parts' => [
        ['We use cookies to measure traffic and improve the site.', 'This site uses cookies to understand visits.', 'We use analytics and advertising cookies.', 'Cookies help us count visits and make the site better.', 'To measure traffic and improve our content, we use cookies.', 'We use cookies for visit statistics.', 'Some cookies on this site measure how pages are used.', 'Our pages use cookies for statistics and ads.'],
        ['', 'You can accept or decline.', 'The choice is yours.', 'You decide which ones we may use.', 'Accept them or keep only the essential ones.', 'You can change your choice at any time.'],
    ]],
    'responsible_notice' => ['parts' => [
        ['18+ only.', 'For adults 18 and over.', 'Adults only (18+).', 'Not for anyone under 18.', 'This site is for players aged 18+.', '18+.', 'Age limit: 18 years.', 'Only for people aged 18 or older.'],
        ['Play for fun and take breaks;', 'Play in moderation and take breaks;', 'Playing should be fun: set limits and pause often;', 'Play responsibly and keep it a pastime;', 'Take regular breaks and play for leisure;', 'Fun comes first, with limits and breaks;', 'Set yourself a time limit and stick to it;', 'Keep play light and stop when it stops being fun;'],
        ['no real-money gambling on this site.', 'we do not offer real-money betting.', 'this site does not accept real-money bets.', 'there is no real-money gambling here.', 'this site does not run real-money betting.', 'no bets with real money are taken here.', 'nothing on this site involves real-money wagers.', 'this is not a real-money betting site.'],
    ]],
];
