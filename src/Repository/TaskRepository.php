<?php

namespace App\Repository;

use App\Infra\Database;

/**
 * Read-only queries over the tables written by the bot.
 */
final class TaskRepository
{
    public const STATES = ['QUEUED', 'PROCESSING', 'DONE', 'FAILED', 'BLOCKED'];

    /** A worker is online if its last heartbeat is younger than this (same as the bot) */
    public const WORKER_OFFLINE_AFTER_SEC = 45;

    private const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(TaskFilter $f, int $page, int $perPage): array
    {
        $where = [];
        $params = [];

        if ($f->state !== null) {
            $where[] = 't.state = :state';
            $params['state'] = $f->state;
        }
        if ($f->q !== null) {
            $where[] = 't.prompt ILIKE :q';
            $params['q'] = '%'.addcslashes($f->q, '%_\\').'%';
        }
        if ($f->userId !== null) {
            $where[] = 't.user_id = :user_id';
            $params['user_id'] = $f->userId;
        }
        if ($f->from !== null) {
            $where[] = 't.created_at >= CAST(:from AS date)';
            $params['from'] = $f->from;
        }
        if ($f->to !== null) {
            $where[] = 't.created_at < CAST(:to AS date) + 1';
            $params['to'] = $f->to;
        }
        if ($f->errorCode !== null) {
            $where[] = 't.error_code = :error_code';
            $params['error_code'] = $f->errorCode;
        }
        if ($f->nsfwMin !== null) {
            $where[] = 't.nsfw_score >= :nsfw_min';
            $params['nsfw_min'] = $f->nsfwMin;
        }
        $whereSql = $where ? 'WHERE '.implode(' AND ', $where) : '';

        $total = (int) $this->db->value("SELECT count(*) FROM tasks t $whereSql", $params);

        $limit = max(1, $perPage);
        $offset = max(0, ($page - 1) * $limit);
        $items = $this->db->all(
            "SELECT t.*, u.username
               FROM tasks t
               LEFT JOIN users u ON u.id = t.user_id
               $whereSql
              ORDER BY t.created_at DESC
              LIMIT $limit OFFSET $offset",
            $params,
        );

        return ['items' => array_map([$this, 'hydrate'], $items), 'total' => $total];
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (!preg_match(self::UUID_RE, $id)) {
            return null;
        }
        $row = $this->db->one(
            'SELECT t.*, u.username, u.first_name, u.is_banned
               FROM tasks t LEFT JOIN users u ON u.id = t.user_id
              WHERE t.id = :id',
            ['id' => $id],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /** @return list<array<string, mixed>> */
    public function latestDone(int $limit): array
    {
        $limit = max(1, $limit);

        return array_map([$this, 'hydrate'], $this->db->all(
            "SELECT t.*, u.username FROM tasks t LEFT JOIN users u ON u.id = t.user_id
              WHERE t.state = 'DONE' ORDER BY t.finished_at DESC NULLS LAST LIMIT $limit",
        ));
    }

    /** Totals for the last $hours hours. @return array<string, mixed> */
    public function overview(int $hours = 24): array
    {
        return $this->db->one(
            "SELECT count(*)                                         AS total,
                    count(*) FILTER (WHERE state = 'DONE')           AS done,
                    count(*) FILTER (WHERE state = 'FAILED')         AS failed,
                    count(*) FILTER (WHERE state = 'BLOCKED')        AS blocked,
                    count(*) FILTER (WHERE state = 'QUEUED')         AS queued,
                    count(*) FILTER (WHERE state = 'PROCESSING')     AS processing,
                    count(*) FILTER (WHERE attempt > 1)              AS retried,
                    count(DISTINCT user_id)                          AS users,
                    round(avg(gen_time_sec)::numeric, 1)             AS avg_gen,
                    round((percentile_cont(0.95) WITHIN GROUP (ORDER BY gen_time_sec))::numeric, 1) AS p95_gen,
                    round(avg(extract(epoch FROM started_at - created_at))::numeric, 1)            AS avg_wait
               FROM tasks
              WHERE created_at > now() - make_interval(hours => :hours)",
            ['hours' => $hours],
        ) ?? [];
    }

    /** Tasks per hour for the last 24 hours. @return list<array{hour: string, created: int, done: int, failed: int}> */
    public function hourly(): array
    {
        return $this->db->all(
            "SELECT gs.h AS hour,
                    count(t.id)                                       AS created,
                    count(t.id) FILTER (WHERE t.state = 'DONE')       AS done,
                    count(t.id) FILTER (WHERE t.state IN ('FAILED', 'BLOCKED')) AS failed
               FROM generate_series(date_trunc('hour', now()) - interval '23 hours',
                                    date_trunc('hour', now()), interval '1 hour') AS gs(h)
               LEFT JOIN tasks t ON t.created_at >= gs.h AND t.created_at < gs.h + interval '1 hour'
              GROUP BY gs.h ORDER BY gs.h",
        );
    }

    /** @return list<array<string, mixed>> */
    public function workers(): array
    {
        $rows = $this->db->all(
            'SELECT worker_id, last_seen, paused, comfy_ok, current_task, info,
                    extract(epoch FROM now() - last_seen)::int AS age_sec
               FROM worker_status ORDER BY worker_id',
        );
        foreach ($rows as &$row) {
            $row['info'] = json_decode((string) $row['info'], true) ?: [];
            $row['online'] = $row['age_sec'] < self::WORKER_OFFLINE_AFTER_SEC;
            $row['ready'] = $row['online'] && !$row['paused'] && $row['comfy_ok'];
        }

        return $rows;
    }

    /**
     * Quality/speed by generation parameters: the basis for comparing settings (A/B).
     *
     * @return list<array<string, mixed>>
     */
    public function byParams(int $days): array
    {
        return $this->db->all(
            "SELECT coalesce(params->>'steps', 'workflow')                     AS steps,
                    coalesce(params->>'cfg', 'workflow')                       AS cfg,
                    coalesce(params->>'width', '?') || 'x' || coalesce(params->>'height', '?') AS size,
                    count(*)                                                   AS total,
                    count(*) FILTER (WHERE state = 'DONE')                     AS done,
                    count(*) FILTER (WHERE state = 'FAILED')                   AS failed,
                    count(*) FILTER (WHERE state = 'BLOCKED')                  AS blocked,
                    round(avg(gen_time_sec)::numeric, 1)                       AS avg_gen,
                    round(avg(nsfw_score)::numeric, 3)                         AS avg_nsfw,
                    round(avg(attempt)::numeric, 2)                            AS avg_attempt
               FROM tasks
              WHERE created_at > now() - make_interval(days => :days)
              GROUP BY 1, 2, 3
              ORDER BY total DESC",
            ['days' => $days],
        );
    }

    /** @return list<array{error_code: string, cnt: int}> */
    public function errorCodes(int $days): array
    {
        return $this->db->all(
            "SELECT coalesce(error_code, 'UNKNOWN') AS error_code, count(*) AS cnt
               FROM tasks
              WHERE state IN ('FAILED', 'BLOCKED') AND created_at > now() - make_interval(days => :days)
              GROUP BY 1 ORDER BY cnt DESC",
            ['days' => $days],
        );
    }

    /** NSFW score distribution in 10 buckets of 0.1. @return list<array{from: float, to: float, cnt: int}> */
    public function nsfwHistogram(int $days): array
    {
        $rows = $this->db->all(
            'SELECT least(floor(nsfw_score * 10), 9)::int AS bucket, count(*) AS cnt
               FROM tasks
              WHERE nsfw_score IS NOT NULL AND created_at > now() - make_interval(days => :days)
              GROUP BY 1',
            ['days' => $days],
        );
        $counts = array_column($rows, 'cnt', 'bucket');
        $result = [];
        for ($i = 0; $i < 10; ++$i) {
            $result[] = ['from' => $i / 10, 'to' => ($i + 1) / 10, 'cnt' => (int) ($counts[$i] ?? 0)];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function topUsers(int $days, int $limit = 20): array
    {
        $limit = max(1, $limit);

        return $this->db->all(
            "SELECT t.user_id, u.username, u.is_banned,
                    count(*)                                   AS total,
                    count(*) FILTER (WHERE t.state = 'DONE')    AS done,
                    count(*) FILTER (WHERE t.state = 'BLOCKED') AS blocked,
                    (SELECT count(*) FROM prompt_rejections r
                      WHERE r.user_id = t.user_id
                        AND r.created_at > now() - make_interval(days => :days_r)) AS rejected
               FROM tasks t LEFT JOIN users u ON u.id = t.user_id
              WHERE t.created_at > now() - make_interval(days => :days)
              GROUP BY t.user_id, u.username, u.is_banned
              ORDER BY total DESC
              LIMIT $limit",
            // native prepares: a named placeholder cannot be used twice
            ['days' => $days, 'days_r' => $days],
        );
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function rejections(int $page, int $perPage, ?string $q = null): array
    {
        $where = '';
        $params = [];
        if ($q !== null && trim($q) !== '') {
            $where = 'WHERE r.prompt ILIKE :q';
            $params['q'] = '%'.addcslashes(trim($q), '%_\\').'%';
        }
        $limit = max(1, $perPage);
        $offset = max(0, ($page - 1) * $limit);

        return [
            'items' => $this->db->all(
                "SELECT r.*, u.username FROM prompt_rejections r LEFT JOIN users u ON u.id = r.user_id
                 $where ORDER BY r.created_at DESC LIMIT $limit OFFSET $offset",
                $params,
            ),
            'total' => (int) $this->db->value("SELECT count(*) FROM prompt_rejections r $where", $params),
        ];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): array
    {
        $row['params'] = json_decode((string) ($row['params'] ?? '{}'), true) ?: [];

        return $row;
    }
}
