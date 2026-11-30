<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Wave 1 (E1): master switch for the notification system (win /
    | outbid / ending-soon). When false, no notification is dispatched
    | from any dispatch point (BidService, CloseExpiredAuctions,
    | NotifyEndingSoonAuctions) - the auctions themselves keep working
    | exactly as before. Default true.
    |
    */
    'enabled' => env('NOTIFICATIONS_ENABLED', true),
];
