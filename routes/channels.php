<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// Medium fixes (M23): the stock App.Models.User.{id} channel that
// used to sit here is DELETED. It was unused (nothing broadcasts
// on it) and its id-only check collided across models - a Client
// with id 5 and a User with id 5 are different people, but the
// callback could not tell them apart (it only compared ids).
//
// Phase 4: any authenticated user may listen to an auction's live
// bid channel (auction.{id}) and receive BidPlaced events. The bid
// itself is still protected by the place-bid endpoint (verified
// clients only); listening only reveals the public current price.
// Wave 1 (H7): the broadcasting auth endpoint (/broadcasting/auth)
// now runs under auth:site,api,seller (see bootstrap/app.php), so Sanctum
// token clients - site clients, admin users and sellers - can authorise this
// channel. The $user here is the authenticated Client (or User, or Seller).
Broadcast::channel('auction.{auctionId}', function ($user) {
    return $user !== null;
});
