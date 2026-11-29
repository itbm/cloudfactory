<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Services\Notifications\Channels\ChannelFailed;
use App\Services\Notifications\Channels\ChannelTransport;
use App\Services\Notifications\Channels\Fanout;
use App\Services\Notifications\Channels\Texts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one message to a chat or webhook channel. When the channel does not accept the message,
 * the queue tries again after 1 minute and after 5 minutes. Then the delivery is "failed", and
 * the channel shows the error.
 */
class SendChannelNotification implements ShouldQueue
{
    use Queueable;

    public const ATTEMPTS = 3;

    public int $tries = self::ATTEMPTS;

    /**
     * The delivery has the title and the text of the message. A generic webhook also gets the
     * values of the template. They have no secret value: no channel gets a secret event.
     *
     * @param  array<string, string>  $values
     */
    public function __construct(public string $deliveryId, public array $values = []) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ChannelTransport $transport): void
    {
        $delivery = NotificationDelivery::find($this->deliveryId);
        if (! $delivery || $delivery->state !== 'queued') {
            return;
        }
        $channel = $delivery->channel;
        if (! $channel || ! $channel->enabled) {
            $delivery->update(['state' => 'skipped', 'error' => Texts::CHANNEL_OFF]);

            return;
        }
        $attempt = $delivery->attempts + 1;
        try {
            $transport->send($channel, Fanout::message($channel, $delivery->event, $delivery->subject, $delivery->body, $this->values, $delivery->id));
        } catch (Throwable $e) {
            $last = $attempt >= self::ATTEMPTS;
            $error = $e instanceof ChannelFailed ? $e->getMessage() : Texts::failed($channel->type);
            $delivery->update(['attempts' => $attempt, 'error' => $error, 'state' => $last ? 'failed' : 'queued']);
            if ($last) {
                $channel->forceFill(['last_error' => $error])->save();
            }
            if (! $e instanceof ChannelFailed) {
                report($e);
            }
            if (! $last) {
                $this->release($this->backoff()[$attempt - 1] ?? 300);
            }

            return;
        }
        $delivery->update(['attempts' => $attempt, 'state' => 'sent', 'error' => null, 'sent_at' => now()]);
        $channel->forceFill(['last_sent_at' => now(), 'last_error' => null])->save();
    }

    /** A delivery does not stay in the queue with no result. */
    public function failed(?Throwable $e): void
    {
        NotificationDelivery::where('id', $this->deliveryId)->where('state', 'queued')
            ->update(['state' => 'failed', 'error' => Texts::NOT_SENT]);
    }
}
