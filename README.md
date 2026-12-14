# panel — admin panel (Symfony 7.4 LTS)

Read-only web panel for the image bot: queue, worker, tasks with prompts and images, stats.
Runs in Docker from the `infra` repo, on port 8080 of `VPN_BIND_IP`.
Login: `admin`, password = `PANEL_PASSWORD` from `infra/.env` (empty password = nobody can log in).

## Pages

| Page | What it shows |
|------|---------------|
| Dashboard `/` | Queue counters (RabbitMQ API), worker status (heartbeat), last 24h totals, tasks per hour, latest images. Auto-refresh every 15 s. |
| Tasks `/tasks` | All tasks with thumbnails. Filters: prompt text, state, user, dates, error code, NSFW score. |
| Task `/tasks/{id}` | Full image, prompt, negative prompt, params, seed, timings, error, raw params JSON. |
| Stats `/stats` | Speed / failure rate / NSFW per steps-cfg-size (for comparing settings), errors, NSFW histogram, top users. |
| Rejected prompts `/rejections` | Prompts stopped by the bot's stop list, to tune it. |

## Design rules

- **Read-only.** The DB connection is opened as `READ ONLY`; the bot is the only writer.
- **RabbitMQ: counters only.** Uses `GET /api/queues/%2F`. Never `/get`: reading messages through
  the API marks them redelivered and can push tasks into the DLQ. Prompts come from Postgres.
- **Images** are proxied from the private S3 bucket (SigV4, no SDK). Thumbnails (320px JPEG) are
  cached in the `panel_thumbs` volume.

## Layout

```
src/Controller/   Dashboard, Task, Image, Stats, Rejection
src/Repository/   TaskRepository (all SQL), TaskFilter
src/Infra/        Database (PDO), RabbitApi, S3Client (SigV4), Thumbnails (GD)
templates/        Twig, plain CSS in base.html.twig (no CDN, works offline)
docker/           Apache + PHP config
```

## Deploy / update

```bash
cd /opt/tg && git clone https://<user>@github.com/<user>/panel.git panel   # folder name must be "panel"
cd /opt/tg/infra && nano .env        # set PANEL_PASSWORD and PANEL_APP_SECRET
BUILDX_BAKE_ENTITLEMENTS_FS=0 docker compose up -d --build panel
```

Open `http://<VPN_BIND_IP>:8080`. Update: `git pull` in `/opt/tg/panel`, then the same `up -d --build panel`.
