<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;

/**
 * Reads the Mailpit inbox through its REST API on the shared Docker network.
 * Mailpit marks a message read when it is fetched.
 */
final class Mailpit
{
    public const PAGE_SIZE = 50;

    public function __construct(private readonly string $baseUrl = 'http://mailpit_container:8025/api/v1')
    {
    }

    /**
     * @return array{total: int, unread: int, start: int, messages: list<array<string, mixed>>}
     */
    public function messages(string $query = '', int $start = 0): array
    {
        $params = ['start' => max(0, $start), 'limit' => self::PAGE_SIZE];
        $path = '/messages';
        if (trim($query) !== '') {
            $path = '/search';
            $params['query'] = trim($query);
        }
        $data = $this->request('GET', $path . '?' . http_build_query($params));
        $messages = [];
        foreach ((array) ($data['messages'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $messages[] = [
                'id' => (string) ($item['ID'] ?? ''),
                'read' => (bool) ($item['Read'] ?? false),
                'from' => self::address($item['From'] ?? null),
                'to' => array_map(self::address(...), (array) ($item['To'] ?? [])),
                'subject' => (string) ($item['Subject'] ?? ''),
                'snippet' => (string) ($item['Snippet'] ?? ''),
                'created' => (string) ($item['Created'] ?? ''),
                'size' => (int) ($item['Size'] ?? 0),
                'attachments' => (int) ($item['Attachments'] ?? 0),
            ];
        }

        return [
            'total' => (int) ($data['messages_count'] ?? $data['total'] ?? count($messages)),
            'unread' => (int) ($data['unread'] ?? 0),
            'start' => (int) ($data['start'] ?? $params['start']),
            'messages' => $messages,
        ];
    }

    /** @return array<string, mixed> */
    public function message(string $id): array
    {
        $item = $this->request('GET', '/message/' . self::id($id));

        return [
            'id' => (string) ($item['ID'] ?? $id),
            'from' => self::address($item['From'] ?? null),
            'to' => array_map(self::address(...), (array) ($item['To'] ?? [])),
            'cc' => array_map(self::address(...), (array) ($item['Cc'] ?? [])),
            'subject' => (string) ($item['Subject'] ?? ''),
            'date' => (string) ($item['Date'] ?? ''),
            'text' => (string) ($item['Text'] ?? ''),
            'html' => (string) ($item['HTML'] ?? ''),
            'size' => (int) ($item['Size'] ?? 0),
            'attachments' => array_values(array_map(
                static fn (array $a): array => [
                    'name' => (string) ($a['FileName'] ?? ''),
                    'type' => (string) ($a['ContentType'] ?? ''),
                    'size' => (int) ($a['Size'] ?? 0),
                ],
                array_filter((array) ($item['Attachments'] ?? []), 'is_array'),
            )),
        ];
    }

    /** @param list<string> $ids Empty deletes every message. */
    public function delete(array $ids): void
    {
        $this->request('DELETE', '/messages', ['IDs' => array_map(self::id(...), $ids)]);
    }

    public static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new HttpException('mail.invalid_id', 422);
        }

        return $id;
    }

    /** @return array{name: string, address: string} */
    private static function address(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return ['name' => (string) ($value['Name'] ?? ''), 'address' => (string) ($value['Address'] ?? '')];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $status === 0) {
            throw new HttpException('mail.unavailable', 503);
        }
        if ($status === 404) {
            throw new HttpException('mail.not_found', 404);
        }
        if ($status >= 400) {
            throw new HttpException('mail.failed', 502);
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
