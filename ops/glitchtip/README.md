# GlitchTip (self-hosted error tracker)

Free and open source. IPFlow already collects every server and browser error in `ops_incidents` and shows them on the
**Error Log** screen. GlitchTip adds search, grouping history and a Sentry-style dashboard on top. Each *new* problem is
forwarded by `App\Services\GlitchTipForwarder` (repeats are counted in IPFlow, not re-sent). No Sentry SDK is installed.

Only reachable on the droplet itself (`127.0.0.1:8100`) and over Tailscale (`http://100.76.230.54:8100`). Not public.
Capped at about 1.1 GB RAM in total (web 768 MB, database 384 MB).

## Install (one time, on the droplet: `ssh idpd-do`)
```bash
mkdir -p /opt/glitchtip && cd /opt/glitchtip
# copy compose.yml and .env.example here (scp from ops/glitchtip), then:
cp .env.example .env && chmod 600 .env
sed -i "s|^GLITCHTIP_DB_PASSWORD=.*|GLITCHTIP_DB_PASSWORD=$(openssl rand -hex 24)|; s|^GLITCHTIP_SECRET_KEY=.*|GLITCHTIP_SECRET_KEY=$(openssl rand -hex 32)|" .env
docker compose up -d
docker compose logs -f web          # wait until it is serving, then Ctrl+C
docker compose exec web ./manage.py createsuperuser   # your login (email + password)
```
Then open `http://100.76.230.54:8100` (Tailscale must be on), sign in, create an organization and a project
(platform: PHP), and copy the project's DSN. In the production `backend/.env` set:
```
GLITCHTIP_DSN=http://<public-key>@127.0.0.1:8100/<project-id>
```
and run `php artisan config:clear`. The key and project id are inside the DSN GlitchTip shows you; keep the host as
`127.0.0.1:8100` because the app talks to it on the same machine.

## Check it works
Open the project in GlitchTip, then in IPFlow trigger any new problem (for example open a page that throws, or post to
`/api/client-errors/public` with a new message). It appears in GlitchTip within seconds and on IPFlow's Error Log.

## Upgrade / backup / remove
- Upgrade: read https://glitchtip.com/blog/ first, back up, edit the image tag, `docker compose pull && docker compose up -d`.
- Backup: `docker compose exec postgres pg_dump -U glitchtip glitchtip | gzip > glitchtip-$(date +%F).sql.gz`
- Stop forwarding: blank `GLITCHTIP_DSN` and `php artisan config:clear` (IPFlow keeps working exactly as before).
- Remove: `docker compose down -v` deletes the stack and its data.
