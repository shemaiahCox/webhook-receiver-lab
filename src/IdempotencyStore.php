<?php

declare(strict_types=1);

/**
 * Dedupes webhook deliveries and records failed poison messages.
 *
 * Idempotency row lifecycle: none → processing (reserved under SQLite EXCLUSIVE lock) →
 * completed (HTTP status + body replayed) or row deleted on abandon() after handler error.
 */
final class IdempotencyStore
{
    public function __construct(private PDO $pdo) {}

    public function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS idemp (
    key TEXT PRIMARY KEY,
    status TEXT NOT NULL,
    http_status INTEGER,
    response_body TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS dead_letters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    idempotency_key TEXT,
    payload TEXT NOT NULL,
    error TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
SQL);
    }

    /**
     * @return array{kind:'completed', status:int, body:string}|array{kind:'processing'}|null
     *         null means this request owns the key and should run the handler, then complete().
     */
    public function beginOrResume(string $key): ?array
    {
        // Serialize writers so two concurrent POSTs with the same key cannot double-process.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $sel = $this->pdo->prepare('SELECT status, http_status, response_body FROM idemp WHERE key = ?');
            $sel->execute([$key]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if ($row['status'] === 'completed') {
                    $this->pdo->rollBack();

                    return [
                        'kind' => 'completed',
                        'status' => (int) $row['http_status'],
                        'body' => (string) $row['response_body'],
                    ];
                }
                // Another delivery is mid-flight (or stuck); tell caller to retry later.
                $this->pdo->rollBack();

                return ['kind' => 'processing'];
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO idemp (key, status, http_status, response_body) VALUES (?, ?, NULL, NULL)',
            );
            $ins->execute([$key, 'processing']);
            $this->pdo->commit();

            return null;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // UNIQUE race: two workers tried to insert the same key.
            if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE')) {
                return ['kind' => 'processing'];
            }
            throw $e;
        }
    }

    public function complete(string $key, int $httpStatus, string $responseBody): void
    {
        $u = $this->pdo->prepare(
            'UPDATE idemp SET status = ?, http_status = ?, response_body = ? WHERE key = ?',
        );
        $u->execute(['completed', $httpStatus, $responseBody, $key]);
    }

    /** Drop the in-flight reservation so the partner can retry after a 500 / fix. */
    public function abandon(string $key): void
    {
        $this->pdo->prepare('DELETE FROM idemp WHERE key = ? AND status = ?')->execute([$key, 'processing']);
    }

    public function recordDeadLetter(?string $idempotencyKey, string $payload, string $error): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO dead_letters (idempotency_key, payload, error) VALUES (?, ?, ?)',
        );
        $st->execute([$idempotencyKey, $payload, $error]);
    }
}
