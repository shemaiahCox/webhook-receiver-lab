# webhook-receiver-lab

Small **PHP** service that practices production-shaped inbound webhooks: **HMAC verification**, **idempotency**, **structured JSON logs**, and **dead-letter** storage on handler failure.

- **GitHub:** https://github.com/shemaiahCox/webhook-receiver-lab  
- **SSH:** `git@github.com:shemaiahCox/webhook-receiver-lab.git`  
- **Playbook:** [career-playbook Project 1](../career-playbook/projects/01-integration-webhook-receiver.md)

## Requirements

- PHP 8.1+ with extensions: `pdo_sqlite`, `json`, `hash`

## Setup

```bash
cp .env.example .env
# edit .env — set WEBHOOK_SECRET
mkdir -p storage
php -S 0.0.0.0:8080 -t public public/router.php
```

## Send a signed request

Replace `BODY` and compute signature over **raw bytes** of the body:

```bash
export SECRET='change-me-to-a-long-random-string'
BODY='{"event":"test.ping","data":{"n":1}}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $2}')

curl -sS -X POST http://127.0.0.1:8080/webhook \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: demo-key-1" \
  -H "X-Signature: sha256=${SIG}" \
  -d "$BODY"
```

Repeat the same curl: you should get the **same** JSON response without double-processing.

If another request is **in flight** with the same idempotency key, the API returns **409** with a short JSON body.

## Headers

| Header | Purpose |
|--------|---------|
| `X-Signature` | `sha256=<hex>` HMAC-SHA256 of raw body with `WEBHOOK_SECRET` |
| `Idempotency-Key` | Deduplicates retries (required) |
| `X-Request-Id` | Optional; echoed in logs |

## Idempotency

Keys are stored in SQLite (`DATABASE_PATH`). Response status + JSON body are replayed for completed deliveries.

## Dead letters

When the domain handler throws, the payload and stack trace are stored in `dead_letters` and the HTTP response is **500**. The idempotency row is **removed** so the caller can **retry** the same key after a fix (successful responses stay replayable).

## Docker (optional)

```bash
docker run -it --rm -p 8080:8080 -v "$PWD":/app -w /app php:8.3-cli php -S 0.0.0.0:8080 -t public public/router.php
```

Mount `storage/` if you want the DB to persist.
