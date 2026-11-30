<?php

namespace App\Events;

use App\Models\Auction;
use App\Models\Bid;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 4: broadcast when a bid is placed on an auction.
 *
 * Dispatched from AuctionController::placeBid() after a successful
 * bid. While BROADCAST_CONNECTION=log (the default) the event is
 * only written to the log — a no-op for clients. Once Reverb is
 * enabled (BROADCAST_CONNECTION=reverb + `php artisan reverb:start`)
 * any authenticated user subscribed to the private channel
 * `auction.{id}` receives it (see routes/channels.php) and the
 * frontend can update the current price live with Laravel Echo.
 *
 * Note: channel authorisation for API clients goes through the
 * broadcasting auth endpoint; if the frontend authenticates with a
 * Sanctum token, the auth route must use a Sanctum guard — see the
 * Reverb section of README.md before going live with this.
 */
class BidPlaced implements ShouldBroadcast
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Bid $bid,
        public Auction $auction,
        // High fixes (H6): how many auto-bid rounds ran after the
        // manual bid (0 when none did). The broadcast is ONE
        // aggregated event per manual bid - not one event per round
        // (deliberate choice: subscribers see the final price and
        // the round count, without a burst of events).
        public int $autoBidRounds = 0,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('auction.'.$this->auction->id),
        ];
    }

    /**
     * The data that is broadcast with the event.
     *
     * High fixes (H6): $this->bid is the FINAL (highest) bid -
     * the manual bid when no auto-bid round ran, the last
     * auto-bid row otherwise - so bid_id/bid_amount always match
     * current_price. Before this fix the event carried the manual
     * bid with the post-auto-bid price, two values that never
     * agreed whenever an auto-bid fired.
     *
     * Medium fixes (M26): client_id is REMOVED from the payload -
     * it leaked the bidder's identity to every subscriber of the
     * public auction channel. bid_id / bid_amount / current_price
     * stay (H6 requires bid_id and bid_amount to match the final
     * price); the frontend never needed the client id to render a
     * live price update.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'bid_id' => $this->bid->id,
            'bid_amount' => (float) $this->bid->bid_value,
            'current_price' => (float) $this->auction->current_price,
            'is_auto_bid' => (bool) $this->bid->is_auto_bid,
            'auto_bid_rounds' => $this->autoBidRounds,
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'bid.placed';
    }
}
