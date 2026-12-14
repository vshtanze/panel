<?php

namespace App\Repository;

use Symfony\Component\HttpFoundation\Request;

/**
 * Filters for the task list, built from query parameters.
 */
final class TaskFilter
{
    public function __construct(
        public readonly ?string $state = null,
        public readonly ?string $q = null,
        public readonly ?int $userId = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $errorCode = null,
        public readonly ?float $nsfwMin = null,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $q = $request->query;
        $date = static fn (?string $v): ?string => $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $str = static fn (?string $v): ?string => $v !== null && trim($v) !== '' ? trim($v) : null;

        $state = $str($q->get('state'));
        $userId = $str($q->get('user_id'));
        $nsfw = $str($q->get('nsfw_min'));

        return new self(
            state: \in_array($state, TaskRepository::STATES, true) ? $state : null,
            q: $str($q->get('q')),
            userId: $userId !== null && ctype_digit($userId) ? (int) $userId : null,
            from: $date($q->get('from')),
            to: $date($q->get('to')),
            errorCode: $str($q->get('error_code')),
            nsfwMin: $nsfw !== null && is_numeric($nsfw) ? (float) $nsfw : null,
        );
    }

    /** @return array<string, scalar> non-empty filters, for building links */
    public function toQuery(): array
    {
        return array_filter([
            'state' => $this->state,
            'q' => $this->q,
            'user_id' => $this->userId,
            'from' => $this->from,
            'to' => $this->to,
            'error_code' => $this->errorCode,
            'nsfw_min' => $this->nsfwMin,
        ], static fn ($v) => $v !== null);
    }
}
