<?php

namespace App\Services\Notifications\Channels;

/**
 * Discord: a webhook of a channel (https://discord.com/api/webhooks/{id}/{token}). The message
 * is one embed with the title, the text and the colour of the brand. "allowed_mentions" is
 * empty, so that no value of a message can ping a person or a role.
 */
class Discord extends UrlChannel
{
    private const HOSTS = ['discord.com', 'discordapp.com', 'canary.discord.com', 'ptb.discord.com'];

    /** The longest description of an embed. */
    public const MAX_DESCRIPTION = 4096;

    protected function refusal(array $url): ?string
    {
        return self::hostIn($url['host'], self::HOSTS) && in_array($url['port'], [null, 443], true) && preg_match('#^/api(/v\d+)?/webhooks/\d+/[A-Za-z0-9_-]+$#', $url['path'])
            ? null
            : Texts::wrongHost('discord', 'https://discord.com/api/webhooks/');
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        $colour = preg_match('/^#?([0-9a-f]{6})$/i', $message->colour, $m) ? hexdec($m[1]) : 0x1D5FD6;

        return new ChannelRequest($config['url'], [
            'embeds' => [[
                'title' => Message::cut($message->title, 256),
                'description' => Message::cut(implode("\n\n", $message->paragraphs()), self::MAX_DESCRIPTION),
                'color' => $colour,
                'timestamp' => $message->sentAt->toIso8601String(),
            ]],
            'allowed_mentions' => ['parse' => []],
        ]);
    }

    /** Discord answers an error with JSON, for example {"message": "Unknown Webhook"}. */
    public function reason(int $status, string $body): ?string
    {
        $text = self::json($body)['message'] ?? null;

        return is_string($text) && preg_match('/^[A-Za-z0-9 .,\'()-]{2,100}$/', $text) ? Texts::said($text) : null;
    }
}
