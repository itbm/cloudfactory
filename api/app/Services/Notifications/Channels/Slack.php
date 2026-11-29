<?php

namespace App\Services\Notifications\Channels;

/**
 * Slack: an incoming webhook (https://hooks.slack.com/services/...). The message has the
 * title in a header block and each paragraph in a section block. A section uses mrkdwn, so the
 * text escapes "&", "<" and ">": a value cannot make a link or a mention (<!channel>). "text"
 * is the short form for the notification of the phone.
 */
class Slack extends UrlChannel
{
    protected function refusal(array $url): ?string
    {
        return $url['host'] === 'hooks.slack.com' && in_array($url['port'], [null, 443], true) && preg_match('#^/services/[A-Za-z0-9/_-]+$#', $url['path'])
            ? null
            : Texts::wrongHost('slack', 'https://hooks.slack.com/services/');
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        $blocks = [['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => self::escape(Message::cut($message->title, 140)), 'emoji' => true]]];
        foreach (array_slice($message->paragraphs(), 0, 45) as $paragraph) {
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => self::section($paragraph)]];
        }

        return new ChannelRequest($config['url'], [
            'text' => self::escape(Message::cut($message->title, 300)),
            'blocks' => $blocks,
        ]);
    }

    /** Slack answers an error with a short code as text, for example "no_service". */
    public function reason(int $status, string $body): ?string
    {
        $code = trim($body);

        return preg_match('/^[a-z_]{2,60}$/', $code) ? Texts::said($code) : null;
    }

    public static function escape(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }

    /** A section has 3000 characters at most, after the escape. */
    private static function section(string $text): string
    {
        $escaped = self::escape(Message::cut($text, 2900));

        return mb_strlen($escaped) <= 3000 ? $escaped : self::escape(Message::cut($text, 590));
    }
}
