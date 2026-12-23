<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/**
 * Reads a webhook body and keeps what has to be processed: new leads and text
 * messages written by a person. Echoes, messages from the page itself, read and
 * delivery notices and attachments without text are left out.
 */
final class MetaEventParser
{
    private const MAX_TEXT = 4000;

    /** Longest identifier kept as it is; a longer one is replaced by its hash. */
    private const MAX_ID = 70;

    /**
     * @param array<mixed> $body
     * @return list<IncomingEvent>
     */
    public function parse(array $body): array
    {
        $object = $body['object'] ?? null;
        if ($object !== 'page' && $object !== 'instagram') {
            return [];
        }
        $platform = $object === 'instagram' ? IncomingEvent::PLATFORM_INSTAGRAM : IncomingEvent::PLATFORM_PAGE;

        $events = [];
        foreach ($this->list($body['entry'] ?? null) as $entry) {
            foreach ($this->list($entry['changes'] ?? null) as $change) {
                if (($change['field'] ?? null) === 'leadgen' && ($event = $this->lead($platform, $change['value'] ?? null)) !== null) {
                    $events[] = $event;
                }
            }
            foreach ($this->list($entry['messaging'] ?? null) as $messaging) {
                if (($event = $this->message($platform, $this->scalar($entry['id'] ?? null), $messaging)) !== null) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    private function lead(string $platform, mixed $value): ?IncomingEvent
    {
        $leadId = is_array($value) ? $this->scalar($value['leadgen_id'] ?? null) : '';
        if ($leadId === '') {
            return null;
        }

        return new IncomingEvent(
            IncomingEvent::KIND_LEADGEN,
            $platform,
            $this->key('leadgen', $leadId),
            $this->key('lead', $leadId),
            (int) ($value['created_time'] ?? 0),
            ['leadgen_id' => $leadId, 'form_id' => $this->scalar($value['form_id'] ?? null)],
        );
    }

    /** @param array<mixed> $messaging */
    private function message(string $platform, string $pageId, array $messaging): ?IncomingEvent
    {
        $message = $messaging['message'] ?? null;
        if (!is_array($message) || ($message['is_echo'] ?? false) === true) {
            return null;
        }
        $sender = is_array($messaging['sender'] ?? null) ? $this->scalar($messaging['sender']['id'] ?? null) : '';
        $mid = $this->scalar($message['mid'] ?? null);
        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        if ($sender === '' || $sender === $pageId || $mid === '' || $text === '') {
            return null;
        }
        // Meta sends the timestamp in milliseconds.
        $time = intdiv((int) ($messaging['timestamp'] ?? 0), 1000);

        return new IncomingEvent(
            IncomingEvent::KIND_MESSAGE,
            $platform,
            $this->key('msg', $mid),
            $this->key($platform === IncomingEvent::PLATFORM_INSTAGRAM ? 'ig' : 'fb', $sender),
            $time,
            ['sender_id' => $sender, 'mid' => $mid, 'text' => mb_substr($text, 0, self::MAX_TEXT), 'timestamp' => $time],
        );
    }

    private function key(string $prefix, string $id): string
    {
        return $prefix . ':' . (strlen($id) <= self::MAX_ID ? $id : hash('sha256', $id));
    }

    private function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /** @return list<array<mixed>> */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
