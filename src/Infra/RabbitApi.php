<?php

namespace App\Infra;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * RabbitMQ management API: COUNTERS ONLY.
 *
 * Never call /api/queues/.../get here: reading messages through the API marks them
 * as redelivered, bumps the delivery count and can push tasks into the DLQ.
 * Prompts and results are read from Postgres instead.
 */
final class RabbitApi
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $user,
        private readonly string $password,
    ) {
    }

    /**
     * @return array{queues: array<string, array<string, int>>, error: ?string}
     */
    public function queues(): array
    {
        try {
            $response = $this->http->request('GET', rtrim($this->baseUrl, '/').'/api/queues/%2F', [
                'auth_basic' => [$this->user, $this->password],
                'query' => ['columns' => 'name,messages,messages_ready,messages_unacknowledged,consumers'],
                'timeout' => 3,
            ]);
            $data = $response->toArray();
        } catch (\Throwable $e) {
            return ['queues' => [], 'error' => $e->getMessage()];
        }

        $queues = [];
        foreach ($data as $q) {
            $name = (string) ($q['name'] ?? '');
            if (!str_starts_with($name, 'gen.')) {
                continue;
            }
            $queues[$name] = [
                'messages' => (int) ($q['messages'] ?? 0),
                'ready' => (int) ($q['messages_ready'] ?? 0),
                'unacked' => (int) ($q['messages_unacknowledged'] ?? 0),
                'consumers' => (int) ($q['consumers'] ?? 0),
            ];
        }
        ksort($queues);

        return ['queues' => $queues, 'error' => null];
    }
}
